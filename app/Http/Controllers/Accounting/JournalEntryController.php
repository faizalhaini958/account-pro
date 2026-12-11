<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class JournalEntryController extends Controller
{
    public function index()
    {
        $this->authorize('accounting.view');

        $entries = JournalEntry::with('lines.account')
            ->orderBy('date', 'desc')
            ->orderBy('number', 'desc')
            ->paginate(15);

        $accounts = ChartOfAccount::where('is_active', true)
            ->orderBy('code')
            ->get();

        return Inertia::render('Accounting/Journals/Index', [
            'entries' => $entries,
            'accounts' => $accounts,
        ]);
    }

    public function create()
    {
        $this->authorize('accounting.create');

        $accounts = ChartOfAccount::where('is_active', true)
            ->orderBy('code')
            ->get();

        return Inertia::render('Accounting/Journals/Create', [
            'accounts' => $accounts,
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('accounting.create');

        $validated = $request->validate([
            'date' => 'required|date_format:Y-m-d',
            'description' => 'nullable|string',
            'reference_number' => 'nullable|string',
            'lines' => 'required|array|min:2',
            'lines.*.account_id' => ['required', Rule::exists('chart_of_accounts', 'id')->where('tenant_id', auth()->user()->current_tenant_id)->where('is_active', true)],
            'lines.*.description' => 'nullable|string',
            'lines.*.debit' => 'required|numeric|min:0',
            'lines.*.credit' => 'required|numeric|min:0',
        ]);

        $this->validateLines($validated['lines']);

        DB::transaction(function () use ($validated) {
            // Generate Number
            $entryNumber = $this->nextNumber();

            $entry = JournalEntry::create([
                // 'tenant_id' => 1, // Handled by trait
                'number' => $entryNumber, // Or from NumberingService
                'date' => $validated['date'],
                'description' => $validated['description'] ?? null,
                'reference_number' => $validated['reference_number'] ?? null,
                'status' => 'posted', // Manual entries are usually posted immediately
                'is_system_generated' => false,
                'posted_at' => now(),
            ]);

            foreach ($validated['lines'] as $line) {
                // Determine type and amount
                $type = $line['debit'] > 0 ? 'debit' : 'credit';
                $amount = $line['debit'] > 0 ? $line['debit'] : $line['credit'];

                $entry->lines()->create([
                    'account_id' => $line['account_id'],
                    'description' => $line['description'] ?? ($validated['description'] ?? null),
                    'type' => $type,
                    'amount' => $amount,
                ]);
            }
        });

        return redirect()->route('accounting.journals.index')
            ->with('success', 'Journal entry posted successfully.');
    }

    public function show(JournalEntry $journal)
    {
        $this->authorize('accounting.view');

        $journal->load('lines.account');
        return Inertia::render('Accounting/Journals/Show', [
            'entry' => $journal,
        ]);
    }

    public function update(Request $request, JournalEntry $journal)
    {
        $this->authorize('update', $journal);

        $validated = $request->validate([
            'date' => 'required|date_format:Y-m-d',
            'description' => 'nullable|string',
            'reference_number' => 'nullable|string',
            'lines' => 'required|array|min:2',
            'lines.*.account_id' => ['required', Rule::exists('chart_of_accounts', 'id')->where('tenant_id', auth()->user()->current_tenant_id)->where('is_active', true)],
            'lines.*.description' => 'nullable|string',
            'lines.*.debit' => 'required|numeric|min:0',
            'lines.*.credit' => 'required|numeric|min:0',
        ]);
        $this->validateLines($validated['lines']);

        DB::transaction(function () use ($journal, $validated) {
            $journal = JournalEntry::whereKey($journal->id)->lockForUpdate()->firstOrFail();
            $this->authorize('update', $journal);
            $journal->update(['status' => 'void']);

            $replacement = JournalEntry::create([
                'number' => $this->nextNumber(),
                'date' => $validated['date'],
                'description' => $validated['description'] ?? null,
                'reference_number' => $validated['reference_number'] ?? null,
                'status' => 'posted',
                'posted_at' => now(),
                'is_system_generated' => false,
            ]);
            foreach ($validated['lines'] as $line) {
                $replacement->lines()->create([
                    'account_id' => $line['account_id'],
                    'description' => $line['description'] ?? ($validated['description'] ?? null),
                    'type' => $line['debit'] > 0 ? 'debit' : 'credit',
                    'amount' => $line['debit'] > 0 ? $line['debit'] : $line['credit'],
                ]);
            }
            $journal->logCustomAudit('corrected', ['number' => $journal->number], ['replacement_number' => $replacement->number]);
        });

        return redirect()->route('accounting.journals.index')->with('success', 'Journal entry corrected; original retained as void.');
    }

    public function destroy(JournalEntry $journal)
    {
        $this->authorize('delete', $journal);
        DB::transaction(function () use ($journal) {
            $journal = JournalEntry::whereKey($journal->id)->lockForUpdate()->firstOrFail();
            $this->authorize('delete', $journal);
            $journal->update(['status' => 'void']);
        });

        return redirect()->route('accounting.journals.index')->with('success', 'Journal entry voided.');
    }

    private function validateLines(array $lines): void
    {
        $debit = 0;
        $credit = 0;
        foreach ($lines as $line) {
            $lineDebit = (int) round($line['debit'] * 100);
            $lineCredit = (int) round($line['credit'] * 100);
            if (($lineDebit > 0) === ($lineCredit > 0)) {
                throw ValidationException::withMessages(['lines' => 'Each line must have either a debit or a credit amount.']);
            }
            $debit += $lineDebit;
            $credit += $lineCredit;
        }
        if ($debit !== $credit) {
            throw ValidationException::withMessages(['lines' => 'Total debit must equal total credit.']);
        }
    }

    private function nextNumber(): string
    {
        $last = JournalEntry::withTrashed()->where('tenant_id', auth()->user()->current_tenant_id)
            ->where('number', 'like', 'JE-%')->orderByDesc('id')->value('number');
        $next = $last ? (int) substr($last, 3) + 1 : 1;
        return 'JE-' . str_pad($next, 5, '0', STR_PAD_LEFT);
    }
}
