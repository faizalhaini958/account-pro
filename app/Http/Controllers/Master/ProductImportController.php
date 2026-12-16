<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\InventoryService;
use App\Services\Posting\GLAccountResolver;
use App\Services\Posting\Rules\InventoryAdjustmentPostingRule;
use App\Services\PostingService;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Facades\Excel;

class ProductImportController extends Controller
{
    private const HEADINGS = ['name', 'sku', 'type', 'retail_price', 'purchase_cost', 'description', 'track_inventory', 'current_stock', 'is_active'];

    public function template(string $format)
    {
        abort_unless(in_array($format, ['csv', 'xlsx'], true), 404);

        return Excel::download(new class implements FromArray {
            public function array(): array
            {
                return [ProductImportController::headings(), ['Example item', 'SKU-001', 'product', 25, 10, 'Optional description', 1, 0, 1]];
            }
        }, 'inventory-template.'.$format);
    }

    public static function headings(): array
    {
        return self::HEADINGS;
    }

    public function store(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt,xls,xlsx', 'max:5120']]);

        try {
            $sheets = Excel::toArray(new class implements \Maatwebsite\Excel\Concerns\ToArray {
                public function array(array $array): void {}
            }, $request->file('file'));
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['file' => 'The file could not be read. Upload a CSV or Excel template.']);
        }

        $sheet = $sheets[0] ?? [];
        $header = array_map(fn ($value) => strtolower(trim((string) $value)), $sheet[0] ?? []);
        if ($header !== self::HEADINGS) {
            throw ValidationException::withMessages(['file' => 'The column headings do not match the template. Download a fresh template and keep the first row unchanged.']);
        }
        if (count($sheet) > 501) {
            throw ValidationException::withMessages(['file' => 'Import up to 500 items at a time.']);
        }

        $rows = [];
        $errors = [];
        $skus = [];
        foreach (array_slice($sheet, 1) as $index => $values) {
            if (count(array_filter($values, fn ($value) => $value !== null && trim((string) $value) !== '')) === 0) {
                continue;
            }
            $number = $index + 2;
            $row = array_combine(self::HEADINGS, array_pad(array_slice($values, 0, count(self::HEADINGS)), count(self::HEADINGS), null));
            foreach (['name', 'sku', 'type', 'description'] as $field) {
                $row[$field] = trim((string) ($row[$field] ?? ''));
            }
            $row['type'] = strtolower($row['type']);
            $row['sku'] = $row['sku'] ?: null;
            $row['description'] = $row['description'] ?: null;
            foreach (['track_inventory', 'is_active'] as $field) {
                $row[$field] = $row[$field] === null || $row[$field] === '' ? 1 : $row[$field];
            }
            $row['current_stock'] = $row['current_stock'] === null || $row['current_stock'] === '' ? 0 : $row['current_stock'];
            $validator = Validator::make($row, [
                'name' => 'required|string|max:255',
                'sku' => 'nullable|string|max:50',
                'type' => 'required|in:product,service',
                'retail_price' => 'required|numeric|min:0',
                'purchase_cost' => 'required|numeric|min:0',
                'description' => 'nullable|string',
                'track_inventory' => 'required|in:0,1',
                'current_stock' => 'required|numeric|min:0',
                'is_active' => 'required|in:0,1',
            ]);
            if ($validator->fails()) {
                $errors[] = 'Row '.$number.': '.$validator->errors()->first();
            }
            if (count($values) > count(self::HEADINGS) && count(array_filter(array_slice($values, count(self::HEADINGS)), fn ($v) => $v !== null && trim((string) $v) !== ''))) {
                $errors[] = 'Row '.$number.': unexpected extra columns.';
            }
            if ($row['sku']) {
                $key = strtolower($row['sku']);
                if (isset($skus[$key])) {
                    $errors[] = 'Row '.$number.': SKU duplicates row '.$skus[$key].'.';
                }
                $skus[$key] = $number;
            }
            if ($row['type'] === 'service' && (float) $row['current_stock'] > 0) {
                $errors[] = 'Row '.$number.': a service cannot have opening stock.';
            }
            if ((string) $row['track_inventory'] === '0' && (float) $row['current_stock'] > 0) {
                $errors[] = 'Row '.$number.': enable stock tracking to import opening stock.';
            }
            $rows[] = $row;
        }
        if (! $rows) {
            $errors[] = 'The file contains no inventory items.';
        }
        $existing = Product::whereIn('sku', array_filter(array_column($rows, 'sku')))->pluck('sku')->all();
        foreach ($existing as $sku) {
            $errors[] = 'SKU '.$sku.' already exists.';
        }
        if ($errors) {
            throw ValidationException::withMessages(['file' => implode(' ', array_slice($errors, 0, 10))]);
        }

        DB::transaction(function () use ($rows) {
            foreach ($rows as $row) {
                $product = Product::create([
                    'name' => $row['name'], 'sku' => $row['sku'], 'type' => $row['type'],
                    'retail_price' => $row['retail_price'], 'purchase_cost' => $row['purchase_cost'],
                    'description' => $row['description'],
                    'track_inventory' => $row['type'] === 'product' && (bool) $row['track_inventory'],
                    'current_stock' => 0, 'is_active' => (bool) $row['is_active'],
                ]);
                if ((float) $row['current_stock'] <= 0) {
                    continue;
                }
                $movement = app(InventoryService::class)->stockIn($product, (float) $row['current_stock'], (float) $row['purchase_cost'], 'Opening stock import', 'opening_balance', $product);
                if (round(abs((float) $movement->total_cost), 2) > 0) {
                    $resolver = app(GLAccountResolver::class);
                    $inventoryId = $product->inventory_account_id ?: $resolver->getAccountId('inventory');
                    $contraId = $resolver->getAccount('3900')?->id ?? throw new \App\Exceptions\MissingGlAccountException('opening_balance_equity');
                    app(PostingService::class)->post($movement->setRelation('product', $product), new InventoryAdjustmentPostingRule($inventoryId, $contraId));
                }
            }
        });

        return back()->with('success', count($rows).' inventory items imported.');
    }
}
