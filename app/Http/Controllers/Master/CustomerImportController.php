<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Facades\Excel;

class CustomerImportController extends Controller
{
    private const HEADINGS = [
        'name', 'code', 'email', 'phone', 'address', 'city', 'state',
        'postal_code', 'country', 'tax_identification_number',
        'credit_limit', 'credit_days', 'is_active',
    ];

    public function template(string $format)
    {
        abort_unless(in_array($format, ['csv', 'xlsx'], true), 404);

        return Excel::download(new class implements FromArray {
            public function array(): array
            {
                return [CustomerImportController::headings(), [
                    'Example Customer', 'CUST-001', 'customer@example.com', '0123456789',
                    '123 Example Road', 'Kuala Lumpur', 'Wilayah Persekutuan', '50000',
                    'Malaysia', '', 0, 30, 1,
                ]];
            }
        }, 'customer-template.'.$format);
    }

    public static function headings(): array
    {
        return self::HEADINGS;
    }

    public function store(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt,xls,xlsx', 'max:5120']]);

        try {
            $sheets = Excel::toArray(new class implements ToArray {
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
            throw ValidationException::withMessages(['file' => 'Import up to 500 customers at a time.']);
        }

        $rows = [];
        $errors = [];
        $codes = [];
        foreach (array_slice($sheet, 1) as $index => $values) {
            if (! count(array_filter($values, fn ($value) => $value !== null && trim((string) $value) !== ''))) {
                continue;
            }
            $number = $index + 2;
            $row = array_combine(self::HEADINGS, array_pad(array_slice($values, 0, count(self::HEADINGS)), count(self::HEADINGS), null));
            foreach (['name', 'code', 'email', 'phone', 'address', 'city', 'state', 'postal_code', 'country', 'tax_identification_number'] as $field) {
                $row[$field] = trim((string) ($row[$field] ?? ''));
            }
            foreach (['code', 'email', 'phone', 'address', 'city', 'state', 'postal_code', 'tax_identification_number'] as $field) {
                $row[$field] = $row[$field] ?: null;
            }
            $row['country'] = $row['country'] ?: 'Malaysia';
            $row['credit_limit'] = $row['credit_limit'] === null || $row['credit_limit'] === '' ? 0 : $row['credit_limit'];
            $row['credit_days'] = $row['credit_days'] === null || $row['credit_days'] === '' ? 30 : $row['credit_days'];
            $row['is_active'] = $row['is_active'] === null || $row['is_active'] === '' ? 1 : $row['is_active'];
            $validator = Validator::make($row, [
                'name' => 'required|string|max:255', 'code' => 'nullable|string|max:50',
                'email' => 'nullable|email|max:255', 'phone' => 'nullable|string|max:20',
                'address' => 'nullable|string', 'city' => 'nullable|string|max:100',
                'state' => 'nullable|string|max:100', 'postal_code' => 'nullable|string|max:20',
                'country' => 'required|string|max:100',
                'tax_identification_number' => 'nullable|string|max:50',
                'credit_limit' => 'required|integer|min:0', 'credit_days' => 'required|integer|min:0',
                'is_active' => 'required|in:0,1',
            ]);
            if ($validator->fails()) {
                $errors[] = 'Row '.$number.': '.$validator->errors()->first();
            }
            if (count($values) > count(self::HEADINGS) && count(array_filter(array_slice($values, count(self::HEADINGS)), fn ($value) => $value !== null && trim((string) $value) !== ''))) {
                $errors[] = 'Row '.$number.': unexpected extra columns.';
            }
            if ($row['code']) {
                $key = strtolower($row['code']);
                if (isset($codes[$key])) {
                    $errors[] = 'Row '.$number.': code duplicates row '.$codes[$key].'.';
                }
                $codes[$key] = $number;
            }
            $rows[] = $row;
        }
        if (! $rows) {
            $errors[] = 'The file contains no customers.';
        }
        foreach (Customer::whereIn('code', array_filter(array_column($rows, 'code')))->pluck('code') as $code) {
            $errors[] = 'Customer code '.$code.' already exists.';
        }
        if ($errors) {
            throw ValidationException::withMessages(['file' => implode(' ', array_slice($errors, 0, 10))]);
        }

        DB::transaction(function () use ($rows) {
            foreach ($rows as $row) {
                Customer::create($row);
            }
        });

        return back()->with('success', count($rows).' customers imported.');
    }
}
