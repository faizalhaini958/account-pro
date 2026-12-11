# Buku Kira (account-pro) — Remediation & Improvement Implementation Plan

| | |
|---|---|
| **Date** | 11 December 2026 |
| **Based on** | Codebase diagnosis of `main` @ `f841c98` (static review + test run against MySQL) |
| **Scope** | Laravel 12 backend, React/Inertia frontend, shared-hosting deployment |
| **Estimated effort** | ~5–6 developer-weeks for one developer (Phase 0–4) |

---

## How to use this document

- Work through the phases **in order**. Phase 1 stops active data corruption and leaks; later phases depend on it.
- Each task has an ID (e.g. `P1-03`). Use it in branch names (`fix/P1-03-tenant-secret-leak`) and commit messages so the work can be traced back here.
- Every task follows the same shape: **Problem → Changes → Data repair (if any) → Tests → Acceptance criteria → Rollback**.
- **Write the regression test first** (it should fail on current `main`), then fix, then confirm it passes.
- Tick the checkbox in the [master task list](#1-master-task-list) when a task is merged and deployed.

**Severity legend:** 🔴 Critical (wrong data / leak in production) · 🟠 High (feature broken or reports wrong) · 🟡 Medium · ⚪ Low

---

## Table of contents

1. [Master task list](#1-master-task-list)
2. [Ground rules](#2-ground-rules)
3. [Phase 0 — Preparation](#3-phase-0--preparation)
4. [Phase 1 — Stop the damage](#4-phase-1--stop-the-damage)
5. [Phase 2 — Ledger & document correctness](#5-phase-2--ledger--document-correctness)
6. [Phase 3 — Access control & operations](#6-phase-3--access-control--operations)
7. [Phase 4 — Frontend, quality & cleanup](#7-phase-4--frontend-quality--cleanup)
8. [Release & deployment plan](#8-release--deployment-plan)
9. [Decisions needed from the product owner](#9-decisions-needed-from-the-product-owner)
10. [Appendix A — Standard GL account map](#appendix-a--standard-gl-account-map)
11. [Appendix B — Regression test catalogue](#appendix-b--regression-test-catalogue)
12. [Appendix C — Verification commands](#appendix-c--verification-commands)

---

## 1. Master task list

| ✓ | ID | Title | Sev. | Effort | Depends on |
|---|---|---|---|---|---|
| ☐ | P0-01 | Backup production DB and build a staging copy | — | 0.5 d | — |
| ☐ | P0-02 | Make the test suite reliable (MySQL testing DB, optional SQLite support) | — | 0.5 d | — |
| ☐ | P0-03 | Add a feature-flag config file | — | 1 h | — |
| ☐ | P1-01 | Fix GL account resolution (wrong AR/SST accounts) | 🔴 | 1 d | P0-02 |
| ☐ | P1-02 | Repair already-misposted journal lines | 🔴 | 1 d | P1-01, P0-01 |
| ☐ | P1-03 | Stop leaking MyInvois secret to the browser | 🔴 | 2 h | — |
| ☐ | P1-04 | Put mock e-invoice submission behind a feature flag | 🔴 | 2 h | P0-03 |
| ☐ | P1-05 | Make document numbers unique per tenant (5 tables) | 🔴 | 2 h | — |
| ☐ | P1-06 | Fix purchase invoice / supplier payment route binding | 🔴 | 3 h | — |
| ☐ | P1-07 | Fix receipt deletion | 🟠 | 2 h | — |
| ☐ | P1-08 | Fix dates saved one day early (timezone) | 🔴 | 1 d | — |
| ☐ | P1-09 | Upgrade vulnerable dependencies | 🟠 | 0.5 d | P0-02 |
| ☐ | P2-01 | Single locked numbering service | 🟠 | 1 d | P1-05 |
| ☐ | P2-02 | Lock-and-recheck for post / void / convert | 🟡 | 0.5 d | — |
| ☐ | P2-03 | Correct report maths (signs, COGS, single query) | 🟠 | 1.5 d | P1-01 |
| ☐ | P2-04 | Exclude drafts from AR aging, sales and SST reports | 🟡 | 0.5 d | — |
| ☐ | P2-05 | Fix SST summary report | 🟠 | 0.5 d | P2-04 |
| ☐ | P2-06 | Central invoice balance calculation + credit-note posting | 🟠 | 1.5 d | P1-01 |
| ☐ | P2-07 | Receipt allocation guards | 🟠 | 0.5 d | P2-06 |
| ☐ | P2-08 | Quotation → invoice conversion fixes | 🟠 | 0.5 d | P2-01 |
| ☐ | P2-09 | Post purchase invoices to the GL | 🟠 | 1.5 d | P1-01, P1-06 |
| ☐ | P2-10 | Supplier payments: GL posting + allocation guards | 🟠 | 1 d | P2-09 |
| ☐ | P2-11 | Expenses: draft/post workflow + GL posting + backfill | 🟠 | 1.5 d | P1-01 |
| ☐ | P2-12 | Inventory integrity (voids, FIFO restore, product edits) | 🟡 | 1 d | P2-09 |
| ☐ | P2-13 | Chart of accounts protections | 🟠 | 0.5 d | — |
| ☐ | P2-14 | Opening balances flow through the GL | 🟡 | 0.5 d | P2-03 |
| ☐ | P2-15 | Fix broken minor accounting features | ⚪ | 1 d | P1-01 |
| ☐ | P3-01 | Enforce active tenant membership | 🟠 | 0.5 d | — |
| ☐ | P3-02 | Single permission-cache key | 🟠 | 2 h | — |
| ☐ | P3-03 | Write-level permissions on routes | 🟠 | 1 d | P3-02 |
| ☐ | P3-04 | Block role escalation in user management | 🟠 | 3 h | — |
| ☐ | P3-05 | Company edit/delete authorization | 🟠 | 2 h | — |
| ☐ | P3-06 | Secrets at rest & shared props trimming | 🟠 | 3 h | P1-03 |
| ☐ | P3-07 | Queue worker + scheduler on shared hosting | 🟠 | 3 h | — |
| ☐ | P3-08 | Fix scheduled commands + subscription expiry job | 🟠 | 0.5 d | P3-07 |
| ☐ | P3-09 | Unify payment transaction model | 🟡 | 0.5 d | — |
| ☐ | P3-10 | Registration hardening | 🟡 | 3 h | — |
| ☐ | P3-11 | Subscription expiry enforcement | 🟡 | 0.5 d | P3-08 |
| ☐ | P3-12 | E-invoice job robustness (for real integration) | 🟡 | 0.5 d | P1-04 |
| ☐ | P3-13 | CHIP webhook signature verification | ⚪ | 3 h | — |
| ☐ | P3-14 | Tenant scope fail-closed outside HTTP | ⚪ | 3 h | — |
| ☐ | P4-01 | Frontend fixes (Statement page, receipts, forms) | 🟡 | 1 d | — |
| ☐ | P4-02 | Missing translation keys + key checker script | 🟡 | 0.5 d | — |
| ☐ | P4-03 | Remove dead routes / controller methods | ⚪ | 3 h | — |
| ☐ | P4-04 | Repository hygiene | ⚪ | 2 h | — |
| ☐ | P4-05 | Code style (Pint) in a single commit | ⚪ | 1 h | — |
| ☐ | P4-06 | Merge the two report controllers | ⚪ | 0.5 d | P2-03 |
| ☐ | P4-07 | Test coverage expansion | — | ongoing | all |

---

## 2. Ground rules

1. **Branching.** One branch per task (or per tightly related pair). Merge to `main` only with green tests.
2. **Tests run on MySQL.** The suite uses the `accountpro_testing` database (`.env.testing`, `phpunit.xml`). Start MySQL (XAMPP) before `php artisan test`.
3. **Money.** All new arithmetic on amounts uses integer cents or `bcadd`/`bcsub` with scale 2. Never compare floats with `==`.
4. **Transactions & locks.** Any action that changes a document's status **and** writes GL, stock or allocations must:
   - run inside `DB::transaction()`;
   - re-load the document with `lockForUpdate()` inside the transaction;
   - re-check the status after locking.
5. **Ledger is the source of truth.** Financial reports (P&L, balance sheet, TB, GL) read only posted journal lines. Document tables are used only for operational reports (aging, sales listing).
6. **Never edit posted journal lines in normal flows.** Corrections are reversals. The only exception is the one-off repair command in P1-02, which is audited and dry-run by default.
7. **Data repair commands** must:
   - default to dry run (`--apply` to write);
   - print a summary per tenant;
   - write an undo file to `storage/app/repairs/<command>-<timestamp>.json`;
   - log to `audit_logs`.
8. **Shared hosting.** Every phase ships as a deployment package (see [§8](#8-release--deployment-plan)). Migrations must be safe to run with `php artisan migrate --force` on production data.

---

## 3. Phase 0 — Preparation

### P0-01 — Backup production DB and build a staging copy

**Why:** P1-02, P2-11 and others modify existing financial data. You need a restore point and a place to rehearse.

**Steps**
1. From cPanel → phpMyAdmin (or `mysqldump`) export `uitmappx_accpro` with structure + data. Store it off-server.
2. Import into a local database `accountpro_staging`.
3. Create `.env.staging` locally pointing at it (`APP_ENV=staging`, `MAIL_MAILER=log`, `QUEUE_CONNECTION=sync`).
4. Rehearse every migration and repair command of each phase on staging before production.

**Acceptance:** a dated dump file exists; staging app boots and logs in with a production user.

---

### P0-02 — Make the test suite reliable

**Problem:** `php artisan test` fails 76/109 if MySQL isn't running, and cannot run on SQLite because `2026_01_18_145028_update_chart_of_accounts_subtype_enum.php` uses MySQL-only `ALTER TABLE … MODIFY COLUMN`.

**Changes**
1. In that migration, guard the raw statement:
   ```php
   if (DB::getDriverName() !== 'mysql') {
       return; // SQLite stores enums as TEXT + CHECK; nothing to widen
   }
   ```
   (Do the same in `down()`.) Check any other `DB::statement` in migrations the same way.
2. Add a `README` section "Running tests": start XAMPP MySQL, create `accountpro_testing`, run `composer test`.
3. Optional: add `tests/README.md` listing which tests need MySQL-specific behaviour (strict mode, enum checks).

**Acceptance:** `php artisan test` passes on MySQL; `DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test` gets past migrations (remaining SQLite-only failures documented, not blocking).

---

### P0-03 — Feature-flag config

Create `config/features.php`:

```php
<?php

return [
    // Real LHDN MyInvois submission. Keep false until a real API client exists (P1-04 / P3-12).
    'einvoice_submission' => (bool) env('FEATURE_EINVOICE_SUBMISSION', false),
];
```

Add `FEATURE_EINVOICE_SUBMISSION=false` to `.env.example`, `.env.production` and the deployment `.env.template`.

---

## 4. Phase 1 — Stop the damage

Target: **one release** within ~1 week. Everything here either corrupts books, leaks secrets, or blocks users today.

---

### P1-01 — Fix GL account resolution 🔴

**Problem**
- Posting rules fall back to hard-coded codes that belong to the *old seeder* chart (`ChartOfAccountSeeder`, where `1200` = Accounts Receivable, `2102` = SST Payable).
- New tenants get their chart from `TenantObserver`, where **`1200` = Fixed Assets**, **`2102` = Credit Card Payable**, AR = `1110`, SST = `2110`, AP = `2101`, Inventory = `1120`.
- No tenant gets `settings.gl` seeded, so the fallbacks are what actually runs.
- The settings UI saves `gl_settings.tax_account`, but rules read `tax_payable` — so even a configured SST account is ignored.

| Call site | Key | Fallback | Correct for observer chart |
|---|---|---|---|
| `Posting/Rules/SalesInvoicePostingRule.php:25` | `ar_account` | `1200` ❌ Fixed Assets | `1110` |
| `Posting/Rules/SalesInvoicePostingRule.php:52` | `tax_payable` | `2102` ❌ Credit Card Payable | `2110` |
| `Posting/Rules/ReceiptPostingRule.php:38` | `ar_account` | `1200` ❌ | `1110` |
| `Sales/ReceiptController.php:236` | hard-coded | `1200` ❌ | resolver |
| `Posting/Rules/PurchaseInvoicePostingRule.php:25` | `inventory` | `1400` ❌ doesn't exist | `1120` |
| `Posting/Rules/PurchaseInvoicePostingRule.php:39` | `tax_input` | `1302` ❌ doesn't exist | see decision D2 |
| `Posting/Rules/PurchaseInvoicePostingRule.php:53`, `PaymentPostingRule.php:25` | `ap_account` | `2100` ❌ header account | `2101` |
| `CashTransactionPostingRule.php:40` | `tax_payable` | `2110` ✅ | `2110` |

**Changes**

1. **Rewrite `app/Services/Posting/GLAccountResolver.php`** — no silent code fallbacks:
   ```php
   final class GLAccountResolver
   {
       /** Role key => subtype used when the tenant has no explicit setting. */
       private const SUBTYPE_FALLBACK = [
           'ar_account'    => 'receivable',
           'ap_account'    => 'payable',
           'sales_account' => 'sales',
           'tax_payable'   => 'tax_payable',
           'inventory'     => 'inventory',
           'cogs_account'  => 'cogs',
       ];

       public function getAccountId(string $role): int
       {
           $tenant = TenantContext::getTenant()
               ?? throw new \RuntimeException('GL resolution requires a tenant context.');

           $code = data_get($tenant->settings, "gl.{$role}");

           $query = ChartOfAccount::query()->where('is_active', true);
           $account = $code
               ? $query->where('code', $code)->first()
               : $query->where('subtype', self::SUBTYPE_FALLBACK[$role] ?? '__none__')
                       ->orderBy('code')->first();

           return $account?->id
               ?? throw new MissingGlAccountException($role, $tenant->id);
       }
   }
   ```
   - Create `app/Exceptions/MissingGlAccountException.php` with a user-facing Malay/English message: *"Akaun GL untuk {role} belum ditetapkan. Sila tetapkan di Tetapan Syarikat → Akaun GL."*
   - Render it in `bootstrap/app.php` `withExceptions()` as a redirect-back with `error` flash, so posting fails loudly instead of posting to a wrong account.
   - Check `is_active` exists on `chart_of_accounts`; if not, drop that `where`.
2. **Update every caller** to the new signature (remove the second argument): the four rule classes, `CashTransactionPostingRule`, and replace the hard-coded lookup at `ReceiptController.php:236`.
3. **Seed settings for new tenants.** At the end of `TenantObserver::seedDefaultChartOfAccounts()` write:
   ```php
   $tenant->forceFill(['settings' => array_replace_recursive($tenant->settings ?? [], [
       'gl' => [
           'ar_account' => '1110', 'ap_account' => '2101', 'sales_account' => '4100',
           'tax_payable' => '2110', 'inventory' => '1120', 'cogs_account' => '5100',
       ],
   ])])->saveQuietly();
   ```
4. **Backfill existing tenants** with a migration `2026_12_xx_backfill_tenant_gl_settings.php` (data migration, idempotent):
   - For each tenant, detect the chart variant:
     - *Observer chart:* account `1110` exists with subtype `receivable` → use the map above.
     - *Seeder chart:* account `1200` named "Accounts Receivable" → `ar_account=1200`, `tax_payable=2102`, `ap_account` = first `payable`/"Accounts Payable" account, etc.
     - Otherwise: leave unset and log the tenant ID (owner must configure manually; posting will show the clear error).
   - Only fill keys that are **missing**; never overwrite a value the user set.
   - Rename `gl.tax_account` → `gl.tax_payable` if present.
5. **Fix the settings key in the UI.** `resources/js/Pages/System/Companies/Edit.tsx:46-91, 560+`: rename `tax_account` → `tax_payable`. Add selectors for `ap_account`, `inventory`, `cogs_account`. In `TenantController` / `SettingsController` validate:
   ```php
   'gl_settings'               => ['nullable', 'array'],
   'gl_settings.ar_account'    => ['nullable', Rule::exists('chart_of_accounts', 'code')->where('tenant_id', $tenant->id)],
   // … same for each key
   ```

**Tests** (`tests/Feature/Accounting/GlAccountResolutionTest.php`)
- New tenant (observer chart) → posting an invoice debits `1110` and credits SST to `2110`.
- Tenant on seeder chart with backfilled settings → posts to `1200`/`2102`.
- Tenant with no matching account → `MissingGlAccountException`, no journal entry created, invoice remains `draft`.
- Saving `gl_settings.tax_payable` in the company form changes the account used by the next posting.

**Acceptance:** no `getAccountId(…, '<code>')` fallbacks remain (`grep -rn "getAccountId('.*', '" app` returns nothing); all tests pass.

**Rollback:** revert code; the backfill migration only adds keys, so its `down()` can be a no-op.

---

### P1-02 — Repair already-misposted journal lines 🔴

**Problem:** every observer-chart tenant that posted invoices/receipts before P1-01 has AR sitting in *Fixed Assets (1200)* and SST in *Credit Card Payable (2102)*.

**Approach — in-place reclassification** (recommended; see decision D1). The lines were produced by a mapping bug in system-generated entries, so moving them keeps every entry in its original period and keeps reports correct historically. Posting adjusting entries instead would put all the correction into the current period.

**Changes** — new command `app/Console/Commands/RepairGlMapping.php`, signature `accounting:repair-gl-mapping {--tenant=} {--apply}`:

1. Only process tenants whose chart is the observer variant (`1200` has subtype `fixed_asset`).
2. Select candidate lines:
   ```php
   JournalLine::query()
       ->whereHas('journalEntry', fn ($q) => $q
           ->withoutGlobalScopes()
           ->where('tenant_id', $tenant->id)
           ->where('is_system_generated', true)
           ->whereIn('reference_type', [Invoice::class, Receipt::class]))
       ->whereIn('account_id', [$acc1200->id, $acc2102->id])
   ```
   Also include `REV-` reversal entries of those references (voided invoices), so void pairs stay symmetrical.
3. Mapping: `1200 → 1110` (AR), `2102 → 2110` (SST).
4. Dry run: print per tenant: number of lines, total debit/credit moved per account, before/after balance of 1110, 1200, 2102, 2110.
5. `--apply`:
   - one DB transaction per tenant;
   - write undo file `{line_id, old_account_id, new_account_id}`;
   - `AuditTrailService` entry per tenant ("GL mapping repair").
6. Guard: refuse to run if any candidate line belongs to a *manual* entry (the `is_system_generated` filter should prevent it; assert anyway).

**Tests** (`tests/Feature/Accounting/RepairGlMappingTest.php`): seed an observer tenant, create entries on 1200/2102 for an invoice, a receipt and a manual JE on 1200. Dry run changes nothing; `--apply` moves only the invoice/receipt lines; trial balance still balances; manual JE untouched.

**Runbook (production)**
1. Deploy P1-01 first (stops new bad postings).
2. `php artisan accounting:repair-gl-mapping` on staging → review output with the owner/accountant.
3. Run on production with `--apply`; keep the undo file.
4. Spot-check balance sheet of 2–3 tenants.

---

### P1-03 — Stop leaking the MyInvois secret to the browser 🔴

**Problem:** `HandleInertiaRequests.php:38` shares the full `currentTenant` model on every page. `Tenant` has no `$hidden`, so `myinvois_client_secret` and `einvoice_config` reach every member's browser (`data-page` attribute).

**Changes**
1. `app/Models/Tenant.php`:
   ```php
   protected $hidden = ['myinvois_client_secret', 'einvoice_config', 'settings'];
   ```
   and add `'myinvois_client_secret' => 'encrypted'` to `$casts`.
2. Migration to encrypt existing plaintext values (read raw via `DB::table`, write `Crypt::encryptString`, skip values that already decrypt). Widen the column to `TEXT` first if it's a short `VARCHAR`.
3. `HandleInertiaRequests::share()` — whitelist:
   ```php
   'current_tenant' => $user?->currentTenant?->only([
       'id', 'name', 'registration_no', 'logo_url', 'currency', 'sst_registered',
   ]),
   ```
   (Adjust the list to what `grep -rn "current_tenant\." resources/js` actually reads.)
4. Pages that need settings (Company edit, E-invoice settings) receive them from their own controller, with the secret replaced by `'********'` or a `has_secret: bool`.
5. **Rotate the credential**: ask each tenant that configured MyInvois to regenerate the client secret in the LHDN portal, since it has been exposed to all their members.

**Tests:** as a Viewer, `GET /dashboard` → `assertInertia(fn ($p) => $p->missing('auth.current_tenant.myinvois_client_secret'))`; secret round-trips through the encrypted cast.

---

### P1-04 — Put mock e-invoice submission behind a flag 🔴

**Problem:** `MyInvoisGatewayService::submitDocument()` (lines 35–59) fakes a UUID and `checkStatus()` (66–90) marks documents *validated* after 5 minutes. Users think invoices are filed with LHDN.

**Changes**
1. In `EInvoiceController` submit/batch-submit/cancel actions and in `SubmitEInvoiceJob::handle()`:
   ```php
   abort_unless(config('features.einvoice_submission'), 403,
       __('Penghantaran e-Invois ke LHDN belum diaktifkan.'));
   ```
2. In the E-invoice pages, when the flag is off: hide submit/cancel buttons and show a banner "E-Invois (LHDN) akan datang — dokumen belum dihantar".
3. Add a data migration/command to relabel existing mock documents: status `validated`/`submitted` with a mock UUID → `prepared` (keep a JSON copy of old values). Decide with the owner (D3) whether to do this or leave history.
4. Rename the class to `MockMyInvoisGateway` and bind an interface `MyInvoisGateway` in `AppServiceProvider`, so the real client can replace it later (P3-12).

**Tests:** with the flag off, `POST einvoice/submit` → 403 and no status change.

---

### P1-05 — Per-tenant unique document numbers 🔴

**Problem:** `2026_01_19_061716_scope_document_number_uniqueness_to_tenant.php` fixed only invoices, quotations, receipts, delivery_orders, credit_notes. These still have a **global** `UNIQUE(number)`:

`expenses`, `purchase_invoices`, `supplier_payments`, `cash_transactions`, `payment_vouchers`

A second company's first `EXP-00001` / `BILL-…` / `PV-…` / `CS-YYYYMMDD-0001` fails with a duplicate-key 500.

**Changes** — new migration `2026_12_xx_scope_remaining_document_numbers_to_tenant.php`:
```php
private array $tables = ['expenses', 'purchase_invoices', 'supplier_payments', 'cash_transactions', 'payment_vouchers'];

public function up(): void
{
    foreach ($this->tables as $t) {
        if (! Schema::hasTable($t)) continue;
        Schema::table($t, function (Blueprint $table) use ($t) {
            $table->dropUnique("{$t}_number_unique");
            $table->unique(['tenant_id', 'number'], "{$t}_tenant_id_number_unique");
        });
    }
}
```
`down()` reverses (will fail if duplicates exist by then — document that).

**Tests:** two tenants each create an expense, purchase invoice, supplier payment and cash sale on the same day → all succeed with identical numbers.

---

### P1-06 — Fix purchase invoice / supplier payment route binding 🔴

**Problem:** `Route::resource()` names the parameters `{invoice}` and `{payment}`, but methods type-hint `PurchaseInvoice $purchaseInvoice` / `SupplierPayment $supplierPayment`. Laravel can't match names, so it injects an **empty new model**: edit shows a blank form, update/delete fail with "Only draft…", payment delete reports success but does nothing. The route `purchase/suppliers/{supplier}/outstanding-invoices` points at `PurchaseInvoiceController@getOutstanding`, which doesn't exist (500 when allocating a payment).

**Changes**
1. `routes/web.php` purchase group:
   ```php
   Route::resource('invoices', PurchaseInvoiceController::class)
       ->parameters(['invoices' => 'purchaseInvoice']);
   Route::resource('payments', SupplierPaymentController::class)
       ->parameters(['payments' => 'supplierPayment']);
   ```
   Then `grep -rn "purchase.invoices\.\|purchase.payments\." resources/js` and update any `route('…', { invoice: id })` to `{ purchaseInvoice: id }` (positional `route('…', id)` needs no change).
2. Add `PurchaseInvoiceController::getOutstanding(Supplier $supplier): JsonResponse`, returning that supplier's `posted`/`partial` invoices with `outstanding_amount > 0` (`id, number, date, due_date, total, outstanding_amount`).
3. Add an architecture test that catches this class of bug for every resource route:
   ```php
   // tests/Unit/RouteParameterBindingTest.php
   // For each route with a controller action, reflect the method; for every
   // parameter whose type is an Eloquent Model, assert a route parameter with
   // the same name exists.
   ```

**Tests:** edit page shows the saved invoice; update/delete of a draft works; payment delete actually deletes and reverses allocations; outstanding endpoint returns JSON.

---

### P1-07 — Fix receipt deletion 🟠

**Problem:** `ReceiptController.php:206-208` queries `source_type`, `source_id`, `posted`, which don't exist on `journal_entries` (columns are `reference_type`, `reference_id`, `status`). Every delete throws; the evidence file was already deleted at lines 201–203 and is lost.

**Changes**
1. Use the same query as `SalesInvoiceController.php:333`:
   ```php
   $journalEntry = JournalEntry::where('reference_type', Receipt::class)
       ->where('reference_id', $receipt->id)
       ->where('status', 'posted')
       ->where('is_system_generated', true)
       ->first();
   ```
2. Restore each allocated invoice's `paid_amount`/`outstanding_amount`/`status` (via the central method from P2-06 once it exists).
3. Move the file deletion **after** the transaction commits:
   ```php
   $path = $receipt->evidence_path;
   DB::transaction(fn () => …);
   if ($path) DB::afterCommit(fn () => Storage::disk('local')->delete($path));
   ```
4. **D4 decided: void only.** Receipts get `status`, `voided_at`, `voided_by`, `void_reason`. Voiding reverses the GL entry and restores invoice balances but keeps the receipt, its allocations and its evidence file. The delete route is removed. **P2-06 note:** any balance computed from `receipt_allocations` must ignore allocations of voided receipts.

**Tests** (`Feature/Sales/ReceiptVoidTest.php`): void → reversal entry exists, invoice outstanding restored, receipt and evidence kept; second void rejected; reason required; DELETE returns 405; on forced failure nothing changes.

---

### P1-08 — Fix dates saved one day early 🔴

**Problem:** many forms keep `date`/`due_date` as JS `Date` objects. Inertia serialises them as UTC ISO strings (`2026-12-10T16:30:00.000Z`), and Laravel stores the UTC date — the previous day for anyone in Malaysia (UTC+8), and any document created before 08:00 lands on the previous day/month.

Affected:
- `Sales/Invoices/Index.tsx:67-68`, `Sales/Receipts/Index.tsx:55`, `Sales/CreditNotes/Index.tsx:61`
- `Sales/Quotations/Index.tsx:69`, `Sales/Quotations/Edit.tsx:183`, `Sales/DeliveryOrders/Index.tsx:45`
- `Purchase/Invoices/Index.tsx:50-51`, `Purchase/Invoices/Edit.tsx:91`
- `Purchase/Expenses/Index.tsx:37`, `Purchase/Expenses/Edit.tsx:61`, `Purchase/Payments/Index.tsx:55`
- `Sales/Invoices/Payment.tsx:33` (uses `toISOString().split('T')[0]` — also UTC)

Already correct: `Sales/Invoices/Edit.tsx:93`, `Sales/CashTransactions/Index.tsx:157`.

**Changes**
1. Create `resources/js/lib/date.ts`:
   ```ts
   import { format } from 'date-fns';

   /** Local calendar date as YYYY-MM-DD (never UTC). */
   export const toYmd = (d: Date | string | null | undefined): string | null =>
       d ? (typeof d === 'string' ? d.slice(0, 10) : format(d, 'yyyy-MM-dd')) : null;

   export const todayYmd = () => format(new Date(), 'yyyy-MM-dd');
   ```
2. In each affected form, keep the `Date` for the date-picker but transform on submit:
   ```ts
   transform((data) => ({ ...data, date: toYmd(data.date), due_date: toYmd(data.due_date) }));
   ```
   and replace `toISOString().split('T')[0]` with `todayYmd()`.
3. **Backend guard** so regressions fail loudly: change `'date' => 'required|date'` to `'required|date_format:Y-m-d'` (and `due_date`, `payment_date`, etc.) in every store/update validator — invoices, receipts, quotations, DOs, credit notes, purchase invoices, payments, expenses, cash transactions, journals.
4. **Existing data — report only** (we cannot reliably know which dates were shifted). Command `documents:report-date-shift` that lists documents where `date = DATE(CONVERT_TZ(created_at,'+00:00','+08:00')) - 1 day` and `created_at` local time ≥ 08:00 is *not* the explanation. Share the list with tenants so they can correct manually if it matters (e.g. month-end).

**Tests:** feature test posting `date: '2026-12-11'` stores `2026-12-11`; posting `'2026-12-10T16:30:00.000Z'` is rejected with a validation error. Manual check in the browser with the OS clock set to 07:30 MYT.

---

### P1-09 — Upgrade vulnerable dependencies 🟠

**Status:** `composer audit` → 3 critical, 28 high (incl. `laravel/framework` 12.46.0, `symfony/*`, `league/commonmark`, `phpoffice/phpspreadsheet` 1.30.2). `npm audit --omit=dev` → `zod` (high), `i18next` (moderate).

**Steps**
1. `composer update laravel/framework "symfony/*" league/commonmark phpoffice/phpspreadsheet maatwebsite/excel --with-dependencies`
2. `npm audit fix` (then `npm update zod i18next` if needed); `npx tsc --noEmit && npm run build`.
3. Run the full test suite and click through: login, create/post invoice, receipt, PDF download, Excel export.
4. Commit `composer.lock` and `package-lock.json` in one commit.

**Note:** the phpspreadsheet SSRF/RCE requires importing user-supplied files; the app only exports, so it's not exploitable today — upgrade anyway.

**Acceptance:** `composer audit` and `npm audit --omit=dev` report no critical/high.

---

## 5. Phase 2 — Ledger & document correctness

Target: 2–3 releases over ~2 weeks. After this phase, the balance sheet balances, every financial document posts to the GL, and document balances can't drift.

---

### P2-01 — Single locked numbering service 🟠

**Problem:** numbers come from several unlocked schemes:
- `CreditNote::count()+1` (`CreditNoteController:75`), `DeliveryOrder::count()+1` (`DeliveryOrderController:60`), `Invoice::count()+1` (`QuotationController:291`) — ignore soft-deleted rows, so a delete makes every later create collide.
- `CashTransactionController:103` counts per day.
- `NumberingService` and `PostingService::generateEntryNumber` check `exists()` without a lock.

**Changes**
1. Make `NumberingService::next(string $docType): string` the only way to get a number:
   ```php
   public function next(string $type): string
   {
       return DB::transaction(function () use ($type) {
           $row = DocumentNumbering::where('document_type', $type)->lockForUpdate()->first()
               ?? DocumentNumbering::create([...defaults for $type...]);
           $row->increment('next_number');
           return $row->format($row->next_number - 1); // prefix + zero-pad
       });
   }
   ```
   `document_numbering` already has `UNIQUE(tenant_id, document_type)`.
2. Seed a row per document type per tenant: `invoice, quotation, receipt, delivery_order, credit_note, purchase_invoice, supplier_payment, expense, cash_sale, cash_expense, journal`. Initialise `next_number` from `MAX(number)` incl. soft-deleted rows (data migration).
3. Replace every `count()+1` and ad-hoc generator with `$numbering->next(...)`, including `PostingService::generateEntryNumber()`.
4. Call `next()` **inside** the same transaction that inserts the document, so a failed insert rolls back the counter (no gaps on failure).

**Tests:** create CN-0001, CN-0002, soft-delete CN-0001, create → CN-0003. Two tenants get independent sequences. A test that runs `next()` twice inside nested transactions returns distinct numbers.

---

### P2-02 — Lock-and-recheck for post / void / convert 🟡

**Problem:** `SalesInvoiceController::post` checks `status !== 'draft'` and stock **outside** the transaction without a lock → double-click posts twice (two JEs, double stock-out) and concurrent posts can oversell. Same pattern in purchase invoice post/void and quotation convert. `CashTransactionController::post` already does it right — copy that.

**Pattern to apply** (sales invoice post/void, purchase invoice post/void, quotation convert, credit note post, receipt/payment create):
```php
DB::transaction(function () use ($invoice) {
    $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
    if ($invoice->status !== 'draft') {
        throw ValidationException::withMessages(['status' => __('Invois telah dipos.')]);
    }
    // lock products in id order to avoid deadlocks, then re-check stock
    $products = Product::whereIn('id', $invoice->items->pluck('product_id')->filter())
        ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    // … stock check, post GL, stock out, update status
});
```
Also disable the submit button while `processing` on the frontend (most forms already do).

**Tests:** calling the post action twice in sequence → second call returns validation error, exactly one JE.

---

### P2-03 — Correct report maths 🟠

**Problem** (`app/Services/ReportService.php`)
- `abs()` on balances (lines ~38, 68, 127, 144, 161): drawings, accumulated depreciation (1210, credit balance in an asset group) and overdrawn banks get the wrong sign → balance sheet doesn't balance.
- Accounts with `type = 'cogs'` are excluded from P&L (lines 26–27) and from `getRetainedEarnings` (279–280).
- P&L adds "direct" expenses from the `expenses` table (lines 49–59) but retained earnings doesn't → P&L profit ≠ balance-sheet profit.
- `getAccountBalance()` runs one query per account (~75 per report).

**Changes**
1. One grouped query for all balances in a range:
   ```php
   private function balances(?string $from, string $to): Collection
   {
       return JournalLine::query()
           ->join('journal_entries as je', 'je.id', '=', 'journal_lines.journal_entry_id')
           ->where('je.tenant_id', TenantContext::id())
           ->where('je.status', 'posted')
           ->whereNull('je.deleted_at')
           ->when($from, fn ($q) => $q->where('je.date', '>=', $from))
           ->where('je.date', '<=', $to)
           ->groupBy('journal_lines.account_id')
           ->selectRaw("journal_lines.account_id,
               SUM(CASE WHEN journal_lines.type='debit'  THEN amount ELSE 0 END) AS dr,
               SUM(CASE WHEN journal_lines.type='credit' THEN amount ELSE 0 END) AS cr")
           ->get()->keyBy('account_id');
   }
   ```
2. Sign by normal balance — no `abs()`:
   ```php
   $natural = in_array($account->type, ['asset', 'expense', 'cogs'])
       ? $dr - $cr      // debit-normal
       : $cr - $dr;     // credit-normal (liability, equity, income)
   ```
   Contra accounts (1210 Accumulated Depreciation, 3300 Drawings) then show as negatives inside their section, which is correct presentation.
3. P&L sections: Revenue (`income`), **Cost of Sales (`cogs`)** → Gross Profit, Operating Expenses (`expense`) → Net Profit. Include `cogs` in `getRetainedEarnings`.
4. Remove the "direct expenses" block **only after** P2-11 has backfilled expenses into the GL (otherwise P&L loses them). Until then, keep it but add the same amount to retained earnings so both agree.
5. Balance sheet: Assets = Liabilities + Equity + Current-year profit; add an assertion row "Difference" that shows non-zero in red if it ever fails.
6. Pass dates as `Y-m-d` strings (avoid `00:00:00` boundary issues on SQLite).
7. Fix `diffInDays()` fractional days in aging (`(int) floor(...)` or `->startOfDay()` on both sides).

**Tests** (extend `ReportServiceTest`):
- Drawings JE (Dr 3300 500 / Cr Bank 500) → balance sheet balances, equity reduced by 500.
- Depreciation (Dr 6xxx / Cr 1210) → total assets reduced.
- Freight JE to 5200 appears under Cost of Sales and in retained earnings.
- P&L net profit == balance sheet current-year profit for the same period.
- Query count for balance sheet ≤ 5 (`DB::enableQueryLog()`).

---

### P2-04 — Exclude drafts from AR aging, sales and SST reports 🟡

**Problem:** drafts are created with `outstanding_amount = total`, and several reports filter only `status != 'void'`:
- `ReportService.php:304` (AR aging)
- `Reporting/ReportController.php:27,34` (sales report)
- `SSTService::getSSTPayable` (lines 72–79), `SSTReportService` (see P2-05)

**Change:** add a scope on `Invoice` and use it everywhere:
```php
#[Scope]
protected function issued(Builder $q): void
{
    $q->whereIn('status', ['posted', 'partial', 'paid']);
}
```
Optionally, set `outstanding_amount = 0` for drafts and set it to `total` on post (cleaner; do it in P2-06).

**Tests:** a draft invoice does not appear in AR aging, sales report, or SST payable.

---

### P2-05 — Fix SST summary report 🟠

**Problem:** `SSTReportService.php:42-62` groups invoices by `tax_percent`, which exists only on item tables → page always crashes. It would also include drafts and ignore SST on cash sales.

**Changes**
1. Aggregate output tax from `invoice_items` joined to `invoices` (`issued()` scope), grouped by `tax_percent`.
2. Add cash sales (`cash_transactions` where `type = 'sale'`, `status = 'posted'`) grouped by rate.
3. Subtract credit notes (posted) by rate.
4. Cross-check total against the GL balance movement of the `tax_payable` account for the period; show both and a difference row.
5. Restore the page component `Reports/SSTSummary` (missing — see P4-01) and link it from the Reports index.

**Tests:** invoices at 6 % and 8 %, one draft, one cash sale, one credit note → totals per rate correct; GL cross-check difference = 0.

---

### P2-06 — Central invoice balance calculation + credit-note posting 🟠

**Problem**
- Credit notes reduce `invoices.outstanding_amount` only (`CreditNoteController.php:255-272`): no GL entry, no status/customer check.
- Receipts later recompute `outstanding = total - paid` (`ReceiptController:113-114`), erasing the credit.
- Several code paths compute outstanding differently.

**Changes**
1. Migration: add `credited_amount DECIMAL(15,2) NOT NULL DEFAULT 0` to `invoices`.
2. One method on `Invoice`:
   ```php
   public function recalculateBalance(): void
   {
       $paid = $this->allocations()->sum('amount');
       $credited = $this->creditNotes()->where('status', 'posted')->sum('total');
       $this->paid_amount = $paid;
       $this->credited_amount = $credited;
       $this->outstanding_amount = max(0, round($this->total - $paid - $credited, 2));
       if (in_array($this->status, ['posted', 'partial', 'paid'])) {
           $this->status = match (true) {
               $this->outstanding_amount <= 0 => 'paid',
               $paid + $credited > 0          => 'partial',
               default                        => 'posted',
           };
       }
       $this->save();
   }
   ```
   Call it from receipt create/delete, credit note post/void, invoice post (sets outstanding = total) and void.
3. Data migration: recompute `paid_amount`, `credited_amount`, `outstanding_amount`, `status` for every non-draft, non-void invoice (dry-run report first; compare old vs new and print differences).
4. New `CreditNotePostingRule`:
   - Dr Sales (or Sales Returns, if decision D5 adds one) = subtotal
   - Dr SST Payable = tax
   - Cr AR = total
   Void → reversal via `PostingService::reverse`.
5. Credit note post validation: invoice must be issued (`posted`/`partial`/`paid`), same customer, `total ≤ invoice.outstanding_amount`. Lock the invoice row.
6. Validation fix (frontend P4-01 too): `items.*.product_id` → `nullable` (matches invoices).

**Tests:** invoice 1000 → CN 200 → outstanding 800 → receipt 800 → status `paid`, outstanding 0; GL AR balance = 0; CN for another customer's invoice rejected; CN larger than outstanding rejected.

---

### P2-07 — Receipt allocation guards 🟠

**Problem:** `ReceiptController.php:100-127` accepts any allocation: over the invoice balance, Σ allocations > receipt amount, draft/void invoices (flips a draft to `partial` so it can never be posted), another customer's invoices.

**Changes** inside the existing transaction:
```php
$invoices = Invoice::whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
foreach ($allocations as $a) {
    $inv = $invoices[$a['invoice_id']] ?? abort(422);
    if (! in_array($inv->status, ['posted', 'partial'])) fail('Invois belum dipos atau telah dibatalkan.');
    if ($inv->customer_id !== $receipt->customer_id)   fail('Invois bukan milik pelanggan ini.');
    if (bccomp($a['amount'], $inv->outstanding_amount, 2) === 1) fail('Melebihi baki tertunggak.');
}
if (bccomp($sumAllocations, $receipt->amount, 2) === 1) fail('Jumlah agihan melebihi jumlah resit.');
```
Then `recalculateBalance()` for each invoice. Validation: `Rule::exists('invoices','id')->where('tenant_id', $tenantId)`.

**Tests:** each guard has a failing-case test; a valid partial allocation sets status `partial`.

---

### P2-08 — Quotation → invoice conversion fixes 🟠

**Problem** (`QuotationController.php:291-307`): `outstanding_amount` never set (DB default 0 → invoice invisible to receipts and AR aging); `Invoice::count()+1` numbering; no lock (double submit → two invoices); `update()` (line 172) has no status check.

**Changes**
1. Lock the quotation; require status `accepted` (or `draft`/`sent` per D6) and `converted_invoice_id IS NULL`.
2. Number via `NumberingService::next('invoice')`.
3. Create the invoice as `draft` with `outstanding_amount = total` (or 0 and set on post, per P2-04 option).
4. Store `converted_invoice_id` on the quotation and set status `converted`.
5. `update()`/`destroy()`: only `draft`/`sent`.
6. Data repair: find invoices with `quotation_id` (or matching conversion), status ≠ draft/void, `outstanding_amount = 0` and no allocations → run `recalculateBalance()`.

**Tests:** converting twice → second fails; converted invoice appears in outstanding list after posting; editing a converted quotation → 403/validation error.

---

### P2-09 — Post purchase invoices to the GL 🟠

**Problem:** `PurchaseInvoiceController::markAsPosted` has `// TODO: Trigger GL Posting` (~line 241). `PurchaseInvoicePostingRule` is never called and uses columns that don't exist (`invoice_number`, `total_amount`) and non-existent accounts (`1400`, `1302`). Status is saved *before* the transaction starts (line ~236).

**Changes**
1. Fix `PurchaseInvoicePostingRule` to use real columns (`number`, `subtotal`, `tax_amount`, `total`) and resolver roles:
   - Per line: Dr `inventory` (tracked products) **or** Dr the line's expense account (services/non-stock; add `expense_account_id` to `purchase_invoice_items` or derive from product category).
   - Tax: see decision **D2** — default for Malaysian SST: **no input-tax claim**, so SST is added to the cost of each line. If D2 = "track separately", add account `1140 SST Input (non-claimable)` to the default chart.
   - Cr `ap_account` = total.
2. `markAsPosted`: single transaction, lock-and-recheck (P2-02), post GL, stock-in via `InventoryService` (FIFO layer at unit cost incl. non-claimable SST), then status.
3. `markAsVoid`: only from `posted` with no payments; reverse GL via `PostingService::reverse`; stock-out the same layers via `InventoryService` (see P2-12).
4. Backfill command `accounting:backfill-purchase-postings {--apply}`: for every posted/partial/paid purchase invoice without a JE, post one dated on the invoice date (dry run lists totals per tenant first).

**Tests:** post a purchase invoice with one stock item and one service → JE balanced, AP credited, inventory and expense debited; void → reversal and stock back to previous; AP in GL equals AP aging total.

---

### P2-10 — Supplier payments: GL posting + allocation guards 🟠

**Problem:** `SupplierPaymentController:110` TODO — no GL; `PaymentPostingRule` reads `bankAccount->chart_of_account_id` (doesn't exist); allocations (lines 88–106) have no lock, can exceed the payment, can mark a draft invoice `paid`, never set `partial`.

**Changes**
1. Fix `PaymentPostingRule`: Dr `ap_account` / Cr the bank account's linked GL account (use the same relation `ReceiptPostingRule` uses for bank accounts — "receipt debits the bank account's linked GL account" test exists).
2. Apply the P2-07 guards (locked invoices, issued status, same supplier, amount ≤ outstanding, Σ ≤ payment).
3. Add `PurchaseInvoice::recalculateBalance()` mirroring P2-06.
4. Delete → reverse JE + restore allocations (works once P1-06 is fixed).
5. Backfill command for existing payments (same pattern as P2-09).

**Tests:** payment allocated across two bills → partial/paid statuses correct; GL AP equals sum of outstanding bills.

---

### P2-11 — Expenses: draft/post workflow + GL posting + backfill 🟠

**Problem:** expenses are created as `posted` with no JE and stay editable/deletable (`ExpenseController:96-101,165,183`). The P&L adds them directly from the table, so they are missing from the balance sheet.

**Changes**
1. `ExpensePostingRule`: Dr expense category's account (gross incl. non-claimable SST) / Cr bank or cash account (paid) or AP (on credit). The cash-expense rule in `CashTransactionPostingRule` already does this — reuse.
2. Store/update: create as `posted` and post the JE in the same transaction (keep UX one-step), or add a draft step (decision D7). Update of a posted expense = reverse + repost; delete = void with reversal.
3. Backfill `accounting:backfill-expense-postings {--apply}` for posted expenses without a JE.
4. After backfill on production, remove the "direct expenses" block in `ReportService` (P2-03 step 4) in the **same release** — otherwise P&L double counts.

**Tests:** expense creates a balanced JE; editing re-posts; deleting reverses; P&L counts the expense exactly once.

---

### P2-12 — Inventory integrity 🟡

**Problems**
- Purchase invoice void calls `decrement('current_stock')` directly and can run twice (draft or repeated void) — `PurchaseInvoiceController.php:268-298`.
- Sales invoice void (`SalesInvoiceController:349-355`) records `sale_return`, which `InventoryService` doesn't treat as a cost layer (lines 100, 140) → valuation understated.
- `ProductController:109` writes `current_stock` straight from the request (resets to 0 if the field is missing) with no stock movement.

**Changes**
1. All stock changes go through `InventoryService` (`stockIn`, `stockOut`, `reverseMovement(StockMovement $m)`).
2. `reverseMovement` for a sales stock-out recreates layers at the **original consumed cost** (store consumed layer IDs/costs on the out-movement, e.g. JSON `cost_breakdown`).
3. Purchase void: reverse the exact in-movement; refuse if those units were already consumed (or allow and post negative stock per D8).
4. Product update: remove `current_stock` from the update payload; add an explicit "Stock adjustment" action (`InventoryService::adjust()`) with reason and GL entry (Dr/Cr inventory vs `Inventory Adjustment` expense).
5. Add a nightly integrity check command `inventory:verify` that compares `products.current_stock` with the sum of movements and reports drift.

**Tests:** sell 5 @ FIFO cost 10, void → valuation back to original; void purchase twice → second refused; editing product name doesn't change stock.

---

### P2-13 — Chart of accounts protections 🟠

**Problem:** `ChartOfAccountController.php:143-146` — the "has transactions" check is commented out, so deleting an account with lines silently drops them from all reports (reports iterate non-trashed accounts). `type` validated only as `required|string` (lines 106–121) — can move history between statements or break enums.

**Changes**
1. `destroy`: refuse if `JournalLine::where('account_id', $id)->exists()` or account is `is_system` or used in `settings.gl`. Offer "deactivate" instead (`is_active = false` → hidden from pickers, still in reports).
2. `update`: `type` → `Rule::in([...enum values...])`, `subtype` → `Rule::in(...)`; if the account has lines, `code` and `type` are read-only (ignore or reject changes).
3. Note: `journal_lines.account_id` has `cascadeOnDelete()` — a hard delete would destroy ledger lines. Add a migration to change it to `restrictOnDelete()`.

**Tests:** delete account with lines → error; change type of used account → error; deactivated account hidden from select but present in TB.

---

### P2-14 — Opening balances flow through the GL 🟡

**Problem:** `chart_of_accounts.opening_balance` and `bank_accounts.opening_balance` are never read by reports, GL, cashbook or bank balance. (An Opening Balance Equity account `3900` exists — `ChartOfAccountController:256`.)

**Changes**
1. Single source of truth: opening balances are **one posted journal entry** per tenant ("Opening Balances", reference_type `OpeningBalance`, dated the day before the tenant's start date), balanced against `3900`.
2. When a user sets/changes an opening balance on an account or bank account, rebuild that JE (reverse + repost) inside a transaction.
3. Data migration: for tenants with non-zero `opening_balance` fields and no opening JE, create it.
4. Reports then need no special handling (they read the GL).

**Tests:** setting bank opening balance 1,000 → bank balance, cashbook, TB and balance sheet all show 1,000; equity 3900 = −1,000 credit.

---

### P2-15 — Fix broken minor accounting features ⚪

| Item | Location | Fix |
|---|---|---|
| Depreciation posting writes non-existent columns (`entry_number`, `reference`, `chart_of_account_id`, `debit`, `credit`) | `Assets/DepreciationController.php:184-210` | Build lines array and call `PostingService::post()` (Dr depreciation expense / Cr 1210) |
| Trial balance Excel export uses missing relation `journalLines` and columns `debit`/`credit` | `app/Exports/TrialBalanceExport.php:36` | Reuse `ReportService::trialBalance()` output |
| `APAgingService` dead and reads `invoice_number` | `app/Services/APAgingService.php` | Delete, or fix and wire to `Reports/APAging` (P4-01) |
| Bank account delete/reconcile/statement have no authorization | `Accounting/BankAccountController.php:127-180` | Covered by P3-03 (`accounting.delete`, `accounting.edit`) |
| Entry numbering race / soft-deleted skip | `PostingService::generateEntryNumber` | Covered by P2-01 |
| Float tolerance in `validateDoubleEntry` | `PostingService.php:~130` | Compare integer cents like `JournalEntryController::validateLines` |

---

## 6. Phase 3 — Access control & operations

Target: 1–2 releases over ~1 week.

---

### P3-01 — Enforce active tenant membership 🟠

**Problem:** `TenantUserController.php:196` only detaches; `current_tenant_id` stays. `CheckTenant.php:23-27` trusts `current_tenant_id` without checking membership. Pivot `is_active` is never checked.

**Changes**
1. `CheckTenant`:
   ```php
   $membership = $user->tenants()
       ->wherePivot('is_active', true)
       ->whereKey($user->current_tenant_id)
       ->exists();

   if (! $membership) {
       $next = $user->tenants()->wherePivot('is_active', true)->first();
       $user->forceFill(['current_tenant_id' => $next?->id])->save();
       if (! $next) {
           return redirect()->route('companies.index')->with('error', __('Anda tiada akses ke mana-mana syarikat.'));
       }
   }
   ```
   Cache the membership check per request (and short TTL if needed for performance).
2. `User::tenants()` default relation: add `->wherePivot('is_active', true)` in an `activeTenants()` relation, and use it in switcher lists and shared props.
3. On detach/deactivate (`TenantUserController::destroy/update`): clear the user's permission cache (P3-02) and, if it was their current tenant, null `current_tenant_id`. Optionally invalidate their sessions for that tenant (`sessions` table → delete rows for `user_id`).

**Tests:** removed user → next request redirected, no tenant data; deactivated user → same; super admin unaffected.

---

### P3-02 — Single permission-cache key 🟠

**Problem:** `Role.php:54` forgets `user_permissions_{uid}_{tid}`; the real key is `user:{id}:tenant:{tid}:permissions` (`User.php:71`). `TenantUserController::update` (line 168) never clears it. Revoked permissions survive up to 30 min.

**Changes**
1. `User::permissionCacheKey(?int $tenantId = null): string` (public static helper `User::permissionCacheKeyFor($userId, $tenantId)`).
2. `User::forgetPermissionCache(?int $tenantId = null)`.
3. Use it in `Role` (on permission sync), `RoleObserver`, `PermissionObserver`, `UserRoleObserver`, `TenantUserController::update/destroy`.
4. `getPermissions()` must also respect pivot `is_active` (P3-01).

**Tests:** grant then revoke a permission → next request denied immediately.

---

### P3-03 — Write-level permissions on routes 🟠

**Problem:** route groups only check `*.view` (`routes/web.php` lines 71, 93, 97, 125, 139, 173, 194, 256–258). Products, customers, product categories have no `can()` checks → Viewer can create/edit/delete master data. E-invoice submit/cancel only need `sales.view` (seeded `einvoice.submit`/`einvoice.cancel` unused). Bank account destroy needs only `accounting.view`.

Seeded permissions already exist: `{sales,purchases,accounting,inventory,assets,reports,settings,users}.{view,create,edit,delete,approve}`, plus `einvoice.*`, `reports.export`, `audit-log.*`.

**Changes**
1. Add a small route macro or helper so resources get per-action permissions automatically:
   ```php
   // AppServiceProvider::boot()
   PendingResourceRegistration::macro('permissions', function (string $module) {
       return $this->middlewareFor(['index', 'show'], "permission:{$module}.view")
                   ->middlewareFor(['create', 'store'], "permission:{$module}.create")
                   ->middlewareFor(['edit', 'update'], "permission:{$module}.edit")
                   ->middlewareFor(['destroy'], "permission:{$module}.delete");
   });
   ```
   (`middlewareFor` is available on resource registrations in Laravel 12; if not in the installed version, use `->middleware()` in controller constructors via `HasMiddleware`.)
2. Apply to: customers (`sales`), products & categories (`inventory`), suppliers/expense categories (`purchases`), bank accounts & CoA (`accounting`), assets (`assets`).
3. Non-resource actions: `post`/`void` → `{module}.approve` (or `.edit` — decision D9); e-invoice submit → `einvoice.submit`, cancel → `einvoice.cancel`; exports → `reports.export`.
4. **Side effect to handle:** the "New Product" option inside the invoice/quotation form (commit `2d5761c`) needs `inventory.create`. Sales Clerk currently has only `inventory.view`. Either grant Sales Clerk `inventory.create` in `RoleSeeder` + a data migration for existing role assignments, or allow quick-create when the user has `sales.create` (decision D10).
5. Frontend: hide buttons the user can't use (`auth.permissions` is already shared) — create a `useCan('inventory.create')` hook.

**Tests:** a data-provider test that, for a Viewer, every non-GET route in the tenant area returns 403 (iterate `Route::getRoutes()` and skip an explicit allow-list).

---

### P3-04 — Block role escalation in user management 🟠

**Problem:** `TenantUserController::store` blocks `admin` (line 89) but allows `owner`; `update` (146–171) has no role restriction and no self-edit guard → any `users.edit` holder can make themselves Owner/Admin or demote the Owner.

**Changes**
1. Define role rank: `owner 100 > admin 90 > accountant 50 > sales_clerk = purchase_clerk 30 > viewer 10` (column `level` on `roles`, or a constant map).
2. Rules in store/update:
   - cannot assign a role with rank ≥ own rank (Owner may assign Admin; only Owner may transfer ownership via a dedicated action);
   - cannot change own role or deactivate self;
   - cannot modify a user whose rank ≥ own rank;
   - a tenant must always keep ≥ 1 active Owner.
3. Put this in a `TenantUserPolicy` and call `$this->authorize()`.

**Tests:** matrix of actor role × target role × requested role.

---

### P3-05 — Company edit/delete authorization 🟠

**Problem:** `routes/web.php:66-68`, `TenantController.php:108-113, 210-228` only check membership → a Viewer can change SST/GL settings or soft-delete a company.

**Changes:** `TenantPolicy` — `update` requires `settings.edit` in that tenant; `delete` requires Owner role; route middleware or `authorize()` in controller. Destroy also requires typing the company name to confirm (frontend).

**Tests:** Viewer → 403 on update/delete; Owner → allowed.

---

### P3-06 — Secrets at rest & shared props trimming 🟠

1. **CHIP `api_key` plaintext** — `PaymentGateway.php:49,68` and `PaymentGatewayController.php:45` treat `secret_key, api_secret, private_key, password, webhook_secret` as sensitive, but not `api_key`. Add `api_key` to the list in all three places; migration to encrypt existing values; mask in the admin form.
2. **`auth.user` shares too much** (`HandleInertiaRequests.php:37`): send `only(['id','name','email','avatar_url','current_tenant_id','email_verified_at'])`; add `$hidden = ['admin_notes','ban_reason','last_login_ip', …]` on `User`.
3. **Flash `warning`** is set by `PaymentRedirectController` but not shared — add `'warning' => fn () => $request->session()->get('warning')` and render it.
4. **Mass assignment (defence in depth):** remove `is_super_admin` and `status` from `User::$fillable`; set them with `forceFill` in admin code only.

---

### P3-07 — Queue worker + scheduler on shared hosting 🟠

**Problem:** `QUEUE_CONNECTION=database`; every notification and `PaymentReminderMail` is `ShouldQueue`; the latest deployment README (`deployment-package/shared-hosting-2026-12-09/README.md`) has no cron/queue step → no email is sent, no scheduled task runs.

**Changes**
1. Run the worker from the scheduler so only **one** cron entry is needed. In `routes/console.php`:
   ```php
   Schedule::command('queue:work --stop-when-empty --tries=3 --max-time=55')
       ->everyMinute()
       ->withoutOverlapping(5);
   ```
2. cPanel → Cron Jobs (every minute):
   ```
   * * * * * cd /home/<user>/bukukira-app && /usr/local/bin/ea-php83 artisan schedule:run >> /dev/null 2>&1
   ```
   (Use the host's PHP 8.2+ CLI path; `php -v` from cron often points at an older PHP.)
3. Add the same text to `DEPLOYMENT_GUIDE.md`, `DEPLOYMENT_QUICK_REF.md`, and the package README template generated by `deploy-prepare.sh`.
4. Add `Schedule::command('queue:prune-failed --hours=168')->daily();` and an admin page or log alert for failed jobs (`failed_jobs` table).
5. Health check: add a scheduled "heartbeat" that writes `cache('scheduler:last_run', now())`; show it on the admin dashboard with a warning if > 5 min old.

**Acceptance:** after deploy, the admin dashboard shows a fresh heartbeat; a test notification arrives by email.

---

### P3-08 — Fix scheduled commands + subscription expiry job 🟠

| Command | Problem | Fix |
|---|---|---|
| `invoices:payment-reminders` (`SendPaymentReminders.php:42`) | filters `status = 'unpaid'`; enum is draft/posted/partial/paid/void → matches nothing | `whereIn('status', ['posted','partial'])->where('outstanding_amount','>',0)->whereDate('due_date','<',today())`; iterate tenants explicitly and set `TenantContext` per tenant; respect a per-tenant "send reminders" setting; record `last_reminder_sent_at` to avoid daily spam |
| `subscriptions:trial-reminders` (`SendTrialEndingReminders.php:41`) | filters `status = 'trialing'`; registration creates trials as `active` (`RegisteredUserController.php:86`) | filter on `trial_ends_at` between now and +3 days; record sent flag |
| *(missing)* subscription expiry | nothing ever sets `status = 'expired'`, so `SubscriptionExpiredNotification` (via `SubscriptionObserver`) never fires | new `subscriptions:expire` daily: set `status='expired'` where `ends_at < now()` and status active/trial; downgrade to free plan if that's the business rule (D11) |

Register all three in `routes/console.php` with `->onOneServer()->withoutOverlapping()`.

**Tests:** for each command, seed matching and non-matching records → `Notification::fake()` / `Mail::fake()` assertions.

---

### P3-09 — Unify payment transaction model 🟡

**Problem:** checkout writes `App\Models\Transaction` (`CheckoutController.php:98`), but the observer (`AppServiceProvider.php:62` → `PaymentTransactionObserver`) and admin revenue (`AdminDashboardController.php:45`) use `PaymentTransaction` → payment emails never sent, revenue shows 0.

**Changes:** pick one (recommend `PaymentTransaction` if its table has gateway fields; otherwise `Transaction`). Migrate rows from the other table, update `CheckoutController`, `PaymentCallbackController`, `PaymentRedirectController`, `SubscriptionPaymentService`, `VerifyChipPayment`, admin `TransactionController`. Drop the unused model and table in a later release.

**Tests:** successful callback → one transaction row, `PaymentSuccessfulNotification` sent, admin revenue increases.

---

### P3-10 — Registration hardening 🟡

1. `RegisteredUserController.php:52`: `Rule::exists('subscription_plans','code')->where('is_active', true)`.
2. Line 66 auto-verifies email — remove; require verification (`MustVerifyEmail` + `verified` middleware on the app routes).
3. `TenantUserController::store` attaches an existing account by email without consent → change to an **invitation** (signed URL, accept screen). Minimum: only attach if the existing user has a verified email, and notify them.
4. Throttle: `Route::post('register', …)->middleware('throttle:5,1')`; also `forgot-password`.

---

### P3-11 — Subscription expiry enforcement 🟡

**Problem:** no middleware checks expiry; after trial ends, users keep full access except invoice creation and adding companies/users (`SubscriptionLimitService`).

**Changes (per D11):** add `EnsureSubscriptionActive` middleware on tenant routes. When expired: allow all GET (read-only, export) and billing/checkout routes; block POST/PUT/DELETE with a redirect to the billing page and a clear message. Super admins bypass.

**Tests:** expired user can view invoices, cannot create one, can reach checkout.

---

### P3-12 — E-invoice job robustness 🟡 *(needed before enabling real MyInvois)*

`SubmitEInvoiceJob`:
- `public int $tries = 5; public array $backoff = [60, 300, 900, 3600];`
- set tenant context from the document: `TenantContext::set($this->document->tenant)` at start of `handle()` (queue has no auth user);
- only mark `rejected` on an **LHDN validation response**; rethrow network/5xx errors so the queue retries;
- `failed()` logs and notifies the tenant owner.

`CheckEInvoiceStatusJob` is an empty stub — implement polling of document status or remove it.

Real client: implement `HttpMyInvoisGateway` (OAuth client-credentials token cached until expiry, document submission, get-document, cancel within 72 h) behind the interface from P1-04; enable via `FEATURE_EINVOICE_SUBMISSION=true` per environment after sandbox testing.

---

### P3-13 — CHIP webhook signature verification ⚪

`ChipGateway.php:198-223` only checks the header exists (skipped when no secret). Implement `openssl_verify($payload, base64_decode($signature), $publicKey, OPENSSL_ALGO_SHA256)` with CHIP's public key; reject on failure. The re-fetch + amount check in `SubscriptionPaymentService` stays as a second layer.

---

### P3-14 — Tenant scope fail-closed outside HTTP ⚪

**Problem:** with no context and no auth user (console, queue), `TenantScoped` applies **no filter**, and `creating` leaves `tenant_id` null.

**Changes**
1. In the scope: if no tenant context and not explicitly bypassed → `whereRaw('1 = 0')` (fail closed).
2. Provide `TenantContext::run(Tenant $t, callable $fn)` and `TenantContext::bypass(callable $fn)` for commands that must work across tenants (`RestoreVoidedReversalEntries`, repair commands).
3. In `creating`, throw if `tenant_id` would be null.
4. Run the full test suite; fix commands/jobs that relied on the open behaviour.

---

## 7. Phase 4 — Frontend, quality & cleanup

### P4-01 — Frontend fixes 🟡

| # | Problem | Location | Fix |
|---|---|---|---|
| 1 | "Statement" menu item renders a page that doesn't exist | `BankAccountController.php:172` → `Accounting/BankAccounts/Statement`; link in `Accounting/BankAccounts/Index.tsx:129` | Create `Statement.tsx` (props `bankAccount`, `summary`, `filters`): date filter, running balance table, print button |
| 2 | Report pages missing | `ReportController.php:243,266,318,356` → `Reports/APAging`, `InventoryValuation`, `SSTSummary`, `AuditTrail` | Create pages (APAging after P2-10, SSTSummary after P2-05) and link from Reports index, or remove the routes |
| 3 | Receipt shows "Receipt " with no number | `Sales/Receipts/Show.tsx:19,20,40` uses `reference_number` | Use `receipt.number`; show reference as secondary |
| 4 | Receipt always shows creator "System" | `Receipts/Show.tsx:79`; no `creator` relation | Add `Receipt::creator()` (`belongsTo(User::class,'created_by')`), eager-load in `ReceiptController@show` |
| 5 | Cash transaction validation errors never shown; double submit possible | `Sales/CashTransactions/Index.tsx:174` uses `router.post` | Use useForm `post` with `transform()` and `forceFormData: true` |
| 6 | Credit note save fails silently when a line has no product | `CreditNoteController.php:64,168`; `CreditNotes/Index.tsx:65` | `items.*.product_id` → `nullable` (P2-06) and render `errors['items.N.field']` under each line |
| 7 | Warning flash not shown | layout toast | Render `flash.warning` (P3-06) |

### P4-02 — Missing translation keys + checker 🟡

**Problem:** ~100 `t()` keys missing in both languages in the Assets module (`Assets/Show.tsx` 25, `Create.tsx` 21, `Edit.tsx` 17, `Categories/Index.tsx` 14, `Index.tsx` 13, `Locations/Index.tsx` 12, `Maintenance/Index.tsx`), plus `common.success`, `common.error`, `common.active`, `common.backToList`, `common.viewDetails`, `products.typeProduct`, `products.typeService`, `payments.paidFrom`, `payments.invoiceNo`, `quotations.notesPlaceholder`, `settings.companyLogo`, and `nav.companies` (English only). Users see raw keys. ~80 more have inline English fallbacks but no Malay.

**Changes**
1. `scripts/check-i18n.mjs`: extract `t('…')` keys from `resources/js/**/*.tsx`, compare with `en` and `ms` objects in `resources/js/i18n.ts`, print missing per language; exit 1 if any are missing without fallback.
2. Add `"i18n:check": "node scripts/check-i18n.mjs"` to `package.json` and run it in the build/deploy script.
3. Fill all missing keys (Malay primary, since `fallbackLng: 'ms'`).
4. Consider splitting `i18n.ts` into `resources/js/locales/{ms,en}/*.json` per module as it grows.

### P4-03 — Remove dead routes / controller methods ⚪

- 19 `create()` methods render `*/Create` pages that don't exist (creation happens in dialogs on Index pages): Sales Invoices, Receipts, Quotations, CreditNotes, DeliveryOrders; Purchase Invoices, Expenses, Payments, Suppliers, ExpenseCategories; Customers, Products, Categories, Users; Journals, CoA, BankAccounts; Asset Categories (+ `Assets/Categories/Edit`).
- Routes pointing to missing methods (`show` on credit notes, DOs, purchase invoices, expenses, suppliers, customers, products, categories; `edit`/`update` on supplier payments and receipts; `create`/`edit` on cash transactions).
- Fix: `Route::resource(...)->only([...])` / `->except([...])` to match what exists. Delete unused `Landing.tsx`/`Welcome.tsx` if confirmed unused.
- Extend the P1-06 architecture test: every route action method exists.

### P4-04 — Repository hygiene ⚪

1. Stop tracking build artefacts and junk (keeps them on disk):
   ```bash
   git rm --cached vendor.zip public/build.zip docs/user-manual.zip fresh price billing_cycle
   git rm -r --cached deployment-package
   ```
   Add to `.gitignore`: `*.zip`, `/deployment-package/`, `/deployment-package-archive/`.
   Store packages as GitHub Release assets or on the server instead.
2. Delete `clear-cache.php` (unauthenticated cache wipe if ever uploaded) — use `php artisan optimize:clear` via cron/SSH or a super-admin-only route.
3. Optional (rewrites history, coordinate first): `git filter-repo --strip-blobs-bigger-than 5M` to shrink `.git` (currently 104 MB).
4. Move loose root docs (`Code Citations.md`, `SIGNATURE_FEATURE_COMPLETE.md`, `LANDING_PAGE_IMPLEMENTATION.md`) into `docs/`.

### P4-05 — Code style ⚪

658 files fail `pint --test`. Run `./vendor/bin/pint` once in a **dedicated commit** ("style: apply Pint") with no logic changes, add its hash to `.git-blame-ignore-revs`, then enforce `pint --test` before each deploy.

### P4-06 — Merge the two report controllers ⚪

`/reporting/*` → `Reporting\ReportController` (operational: sales, stock); `/reports/*` → `ReportController` (financial). Rename to `OperationalReportController` and `FinancialReportController`, move both under `Http/Controllers/Reports/`, and ensure both use the shared `issued()` scope (P2-04) so figures agree.

### P4-07 — Test coverage expansion

Current: 109 tests for 321 routes. Target: every task in this plan adds its regression tests (see [Appendix B](#appendix-b--regression-test-catalogue)), plus:
- a route smoke test: every GET route in the tenant area returns 200 for an Owner (catches missing pages/methods);
- a permission matrix test (P3-03);
- a "books balance" invariant test run after each accounting feature test: `Σ debits == Σ credits` per tenant and balance sheet difference = 0.

Run `php artisan test --coverage` (requires Xdebug/PCOV) and aim for ≥ 70 % on `app/Services` and `app/Http/Controllers/{Sales,Purchase,Accounting}`.

---

## 8. Release & deployment plan

| Release | Contents | Data steps on production | Notes |
|---|---|---|---|
| **R1 (Phase 1)** | P0-02, P0-03, P1-01 … P1-09 | `migrate --force` (GL settings backfill, system-entry flag, secret encryption, unique indexes, receipt void fields) → `accounting:repair-gl-mapping` dry run → review → `--apply` (D1) → `einvoice:reset-mock-submissions` dry run → `--apply` (D3) → `documents:report-date-shift --csv=…` | Announce to tenants: SST/AR figures corrected; MyInvois secret rotation; e-invoice submission paused and mock-filed e-invoices reset to *prepared* (D3, contact list from the command); receipts can now only be voided (D4) |
| **R2 (Phase 2a)** | P2-01 … P2-08, P2-13 | numbering init migration; invoice balance recompute (dry run → apply) | |
| **R3 (Phase 2b)** | P2-09 … P2-12, P2-14, P2-15, P2-03 step 4 | purchase / payment / expense backfill (dry run → apply); opening-balance JEs | P&L "direct expenses" removal ships **with** the expense backfill |
| **R4 (Phase 3)** | P3-01 … P3-14 | `migrate --force` (encrypt CHIP key, reminder columns, payment model) → `subscriptions:expire --dry-run` and review **before** adding the cron job (the first scheduled run expires every lapsed subscription and emails the owners) → add the one-minute cron (P3-07) | Verify heartbeat on admin dashboard. Announce: email verification now required for new sign-ups (`FEATURE_REQUIRE_EMAIL_VERIFICATION`), payment reminders are opt-in per company (Settings → Accounting), lapsed subscriptions become read-only (D11) |
| **R5 (Phase 4)** | P4-01 … P4-06 | none | Pint commit lands right after R5 to avoid conflicts |

**Production moved to RunCloud (11 Dec 2026):** a push to `main` deploys through the RunCloud git webhook and `scripts/runcloud-deploy.sh` (composer, npm build, `migrate --force`, optimize). Data is loaded by importing a prepared dump of the local database. The R1–R5 data commands were rehearsed on a clone of that database on 11 Dec 2026 and found nothing to change. See `DEPLOYMENT_RUNCLOUD.md`; the shared-hosting checklist below is kept for reference.

**Per-release checklist (shared hosting)**
1. Rehearse on staging (P0-01) with a fresh production dump.
2. `composer install --no-dev -o`, `npm run build`, `./deploy-prepare.sh` → package.
3. Put site in maintenance: `php artisan down --secret=<token>`.
4. Back up DB.
5. Upload package; `php artisan migrate --force`; run data commands (dry run → review → `--apply`).
6. `php artisan optimize:clear && php artisan optimize`.
7. `php artisan up`; smoke test: login, post invoice, receipt, balance sheet, PDF.
8. Keep the undo files from repair commands for 90 days.

---

## 9. Decisions needed from the product owner

| ID | Question | Recommendation / **Decision** |
|---|---|---|
| D1 | Repair misposted AR/SST lines in place, or post adjusting entries? | **Decided 11 Dec 2026: in place**, with undo file + audit log (`accounting:repair-gl-mapping`, `--undo=<file>` to roll back) |
| D2 | SST on purchases: add to cost, or track in a separate (non-claimable) account? | **Decided 11 Dec 2026 (applied in Phase 2): add to cost.** Purchase SST is in the line cost and stock unit cost; SST reports show purchase SST for information only and never deduct it |
| D3 | Reset existing mock "validated" e-invoices to `prepared`? | **Decided 11 Dec 2026: yes**, and tell affected tenants (`einvoice:reset-mock-submissions` lists company name + email) |
| D4 | Posted receipts: allow delete, or void only? | **Decided 11 Dec 2026: void only** (matches invoices; keeps audit trail). Delete route removed; `POST sales/receipts/{receipt}/void` with a required reason, permission `sales.approve` |
| D5 | Credit notes debit Sales, or a separate "Sales Returns" account? | **Decided 11 Dec 2026 (applied in Phase 2):** `4900 Sales Returns & Allowances` added to every tenant and mapped as `gl.sales_returns_account` (falls back to the sales account if unmapped) |
| D6 | From which quotation statuses can you convert? | **Decided 11 Dec 2026 (applied in Phase 2):** `sent` and `accepted`, once |
| D7 | Expenses: keep one-step create-and-post, or add a draft step? | **Decided 11 Dec 2026 (applied in Phase 2):** one-step; edits reverse and repost; delete = void |
| D8 | Allow negative stock? | **Decided 11 Dec 2026 (applied in Phase 2):** no; purchase void refused once its stock was sold; stock adjustments cannot go below zero |
| D9 | Who can post/void documents: `.edit` or `.approve`? | **Decided 11 Dec 2026 (applied in Phase 3):** `.approve` (Accountant/Owner/Admin) on every post/void route; depreciation posting `assets.approve` |
| D10 | Sales Clerk quick-create of products from an invoice? | **Decided 11 Dec 2026 (applied in Phase 3):** allowed with `sales.create` for **non-stock** items only (no tracking, no opening stock, no GL entry); stock items need `inventory.create` |
| D11 | What happens when a subscription expires? | **Decided 11 Dec 2026 (applied in Phase 3):** `subscriptions:expire` marks it expired; if everything the user owns fits the Free plan they move to Free, otherwise their companies are read-only (reads, exports, billing open) until renewal. Owners with no subscription history are never locked |
| D12 | How is an asset disposal posted? | **Recommendation applied 11 Dec 2026, confirm:** Dr accumulated depreciation, Dr the bank/cash account that received the proceeds, Cr the asset's cost account; the difference goes to **4310 Gain on Disposal of Fixed Assets** or **6340 Loss on Disposal of Fixed Assets** (added to every chart; falls back to 4300 / 6900 where those codes are taken). Dated on the disposal date; needs `assets.approve` (as D9). Draft depreciation up to the disposal date must be posted first. **Purchase (applied 11 Dec 2026, confirm):** creating an asset posts Dr asset cost / Cr the paying account (bank, cash, credit card, hire purchase; not AP) or Cr 3900 for assets owned before the app; "already recorded" (purchase invoice / expense) posts nothing. Edits reverse and repost (like D7); cost and accounts are fixed once depreciation is posted or the asset is disposed of; delete reverses the entry |

---

## Appendix A — Standard GL account map

Default `settings.gl` for tenants on the **TenantObserver** chart:

| Role key | Code | Account | Used by |
|---|---|---|---|
| `ar_account` | 1110 | Accounts Receivable | Sales invoice, receipt, credit note |
| `ap_account` | 2101 | Accounts Payable | Purchase invoice, supplier payment |
| `sales_account` | 4100 | Sales Revenue | Sales invoice, cash sale |
| `service_revenue_account` *(optional)* | 4200 | Service Revenue | Service lines |
| `sales_returns_account` *(D5)* | 4900 | Sales Returns & Allowances | Credit note |
| `tax_payable` | 2110 | Sales Tax Payable (SST) | Sales invoice, cash sale, credit note |
| `inventory` | 1120 | Inventory | Purchase invoice, COGS |
| `cogs_account` | 5100 | Cost of Goods Sold | Sales invoice (stock items) |
| `opening_balance_equity` | 3900 | Opening Balance Equity | Opening balances |
| `accumulated_depreciation` | 1210 | Accumulated Depreciation | Depreciation run |

Tenants on the legacy **ChartOfAccountSeeder** chart: `ar_account = 1200`, `tax_payable = 2102`; other roles detected by name during backfill (P1-01 step 4).

---

## Appendix B — Regression test catalogue

| Task | Test file (new unless noted) | Key assertions |
|---|---|---|
| P1-01 | `Feature/Accounting/GlAccountResolutionTest.php` | AR → 1110, SST → 2110; missing account → exception, no JE |
| P1-02 | `Feature/Accounting/RepairGlMappingTest.php` | dry run no-op; apply moves only system lines; TB balanced |
| P1-03 | `Feature/SharedPropsSecretTest.php` | secret absent from Inertia props; encrypted at rest |
| P1-04 | `Feature/EInvoiceFeatureFlagTest.php` | submit 403 when flag off |
| P1-05 | `Feature/DocumentNumberPerTenantTest.php` | same numbers in two tenants |
| P1-06 | `Feature/Purchase/PurchaseInvoiceCrudTest.php`, `Unit/RouteParameterBindingTest.php` | edit/update/delete work; all model params match route params |
| P1-07 | `Feature/Sales/ReceiptVoidTest.php` | reversal, invoice restored, receipt + evidence kept, no delete route |
| P1-08 | `Feature/DateFormatValidationTest.php` | `Y-m-d` accepted, ISO rejected |
| P2-01 | `Unit/Services/NumberingServiceTest.php` | sequence survives soft delete; per tenant |
| P2-02 | `Feature/Sales/InvoiceDoublePostTest.php` | second post rejected; one JE |
| P2-03 | `Unit/Services/ReportServiceTest.php` (extend) | drawings, depreciation, COGS; P&L = BS profit; query count |
| P2-04/05 | `Unit/Services/SSTReportServiceTest.php` | drafts excluded; per-rate totals; GL cross-check |
| P2-06/07 | `Feature/Sales/InvoiceBalanceTest.php` | CN + receipt → paid; guards |
| P2-08 | `Feature/Sales/QuotationConversionTest.php` | single conversion; outstanding set |
| P2-09/10 | `Feature/Purchase/PurchasePostingTest.php` | JE lines; AP GL = AP aging |
| P2-11 | `Feature/Purchase/ExpensePostingTest.php` | JE; edit reposts; counted once in P&L |
| P2-12 | `Unit/Services/InventoryServiceTest.php` (extend) | FIFO restore on void; no direct stock edits |
| P2-13 | `Feature/Accounting/ChartOfAccountProtectionTest.php` | delete/type change blocked when used |
| P2-14 | `Feature/Accounting/OpeningBalanceTest.php` | opening JE drives all reports |
| P3-01/02 | `Feature/TenantMembershipTest.php` | removed/deactivated user locked out immediately |
| P3-03 | `Feature/PermissionMatrixTest.php` | Viewer gets 403 on every write route |
| P3-04/05 | `Feature/TenantUserEscalationTest.php`, `Feature/CompanyPolicyTest.php` | escalation blocked |
| P3-08 | `Feature/ScheduledCommandsTest.php` | reminders and expiry select the right records |
| P3-09 | `Feature/SubscriptionPaymentTest.php` (extend) | one model; notification sent |
| P4-07 | `Feature/RouteSmokeTest.php`, `Feature/BooksBalanceInvariantTest.php` | all GET pages 200; books balance |

---

## Appendix C — Verification commands

```bash
# Tests (start XAMPP MySQL first)
php artisan test
php artisan test --filter=GlAccountResolution

# Static checks
./vendor/bin/pint --test
npx tsc --noEmit
npm run build
npm run i18n:check            # after P4-02

# Security
composer audit
npm audit --omit=dev

# Routes
php artisan route:list --except-vendor
php artisan route:list --path=purchase

# No hard-coded GL fallbacks remain (after P1-01)
grep -rn "getAccountId('[a-z_]*', '" app

# No count()+1 numbering remains (after P2-01)
grep -rnE "::count\(\) \+ 1|count\(\)\+1" app

# Data repair (always dry run first)
php artisan accounting:repair-gl-mapping
php artisan accounting:repair-gl-mapping --tenant=5 --apply

# Scheduler & queue (after P3-07)
php artisan schedule:list
php artisan queue:failed
```
