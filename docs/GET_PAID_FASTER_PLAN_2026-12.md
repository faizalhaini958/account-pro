# Buku Kira — Getting Paid Faster: Implementation Plan

| | |
|---|---|
| **Date** | 13 December 2026 |
| **Based on** | `feat/E1-06-sst02-worksheet` @ `bc2d4a5` (code read 13 Dec 2026) plus the external sources in [Appendix B](#appendix-b--sources) |
| **Scope** | Real payment details on documents, DuitNow QR on PDFs, public invoice links, WhatsApp sharing and reminders, Statement of Account, Letter of Demand, and "Pay now" through each company's own CHIP account |
| **Estimated effort** | ~20 developer-days for one developer (Phases G0–G4) |
| **Follows** | Same conventions as [IMPLEMENTATION_PLAN_2026-12.md](IMPLEMENTATION_PLAN_2026-12.md) and [EINVOICE_SST_PLAN_2026-12.md](EINVOICE_SST_PLAN_2026-12.md): task IDs, ground rules §2 of the first plan, dry-run repair commands, MySQL tests |

---

## How to use this document

- Task IDs use the prefix `G` (e.g. `G4-04`). Use them in branch names (`feat/G4-04-chip-webhook-receipt`) and commit messages.
- Each task has the shape **Problem → Changes → Tests → Acceptance**. Write the failing test first.
- Settle the [decisions](#9-decisions-needed-from-the-product-owner) marked **blocking** before starting the phase that needs them.
- Items marked **⚠ unconfirmed** must be checked against the primary source before release.
- **Order matters less than in the earlier plans.** Phases G1, G2 and G3 are independent once G0 is in. G4 (Pay now) is the largest piece and can run in parallel or last.

---

## Table of contents

1. [What the code does today](#1-what-the-code-does-today)
2. [Target design](#2-target-design)
3. [Master task list](#3-master-task-list)
4. [Phase G0 — Foundations](#4-phase-g0--foundations)
5. [Phase G1 — DuitNow QR on documents](#5-phase-g1--duitnow-qr-on-documents)
6. [Phase G2 — WhatsApp sharing and reminders](#6-phase-g2--whatsapp-sharing-and-reminders)
7. [Phase G3 — Statement of Account and Letter of Demand](#7-phase-g3--statement-of-account-and-letter-of-demand)
8. [Phase G4 — "Pay now" through the company's own CHIP account](#8-phase-g4--pay-now-through-the-companys-own-chip-account)
9. [Decisions needed from the product owner](#9-decisions-needed-from-the-product-owner)
10. [Security and privacy checklist](#10-security-and-privacy-checklist)
11. [Out of scope / later](#11-out-of-scope--later)
12. [Risks](#12-risks)
- [Appendix A — Test catalogue](#appendix-a--test-catalogue)
- [Appendix B — Sources](#appendix-b--sources)

---

## 1. What the code does today

| Area | Today | Problem |
|---|---|---|
| **Payment details on the invoice PDF** | [invoice.blade.php](../resources/views/pdf/invoice.blade.php) L100–109 prints "Bank: Maybank / Account: 1234567890" under the company name. | **🔴 Every invoice ever downloaded shows a fake bank account.** A customer who pays from the PDF pays into an account that isn't the company's. Fix first (G0-01). |
| Bank accounts | `bank_accounts` has name, bank_name, account_number, account_type, is_active and `account_id` (GL). | No way to mark which account is printed on documents. No DuitNow fields anywhere. |
| PDF QR slot | [QRCodeService.php](../app/Services/QRCodeService.php) builds a base64 PNG (`simplesoftwareio/simple-qrcode`). The invoice prints it at L94–98 when `include_qr_code`. It encodes the LHDN validation link once the e-invoice is valid, otherwise a JSON blob. | The JSON blob is useless to a customer. E2-07 will move this QR to the LHDN link only. A payment QR needs its own place on the page. |
| CHIP | [ChipGateway.php](../app/Services/Payment/ChipGateway.php) reads credentials from **one global** `payment_gateways` row (no `tenant_id`; secrets encrypted inside `config` JSON). Used only by subscription checkout. Webhook `/checkout/callback/{gateway}` verifies RSA-SHA256 `X-Signature` against the stored public key, **but skips the check when no key is stored** (L151), then re-fetches the purchase. | Nothing per tenant. The client class is tied to the global row. The skip-when-empty rule is acceptable for the platform's own row but not for tenant money. |
| Receipts | All create logic lives in [ReceiptController.php](../app/Http/Controllers/Sales/ReceiptController.php) `store` L50–135: number, lock invoices, check outstanding, allocations, `recalculateBalance()`, `PostingService::post(..., ReceiptPostingRule)`. | A webhook can't reuse it without copying it. Extract a service (G0-02). |
| Invoice balance | `Invoice::computeBalance()` / `recalculateBalance()` (P2-06) is the single source. Status becomes `partial` / `paid`. | Good base. Balance is "now" only; there is no as-of-date balance for statements and aging. |
| Public access | No public document routes. `TenantScoped` fails closed (`1 = 0`) for guests, so route-model binding 404s. Signed URLs exist only for email verification. | Needed for WhatsApp links, Pay now and statements (G0-04). |
| Sending | `SendsInvoiceEmails` + `InvoiceMail` exist but are **not wired to any route**, and set `status = 'sent'` / `sent_at`, neither of which exists. Invoice Show page has only "Download PDF" (the `Send` icon is imported but unused). | No "send" action and no record of what was sent to whom. |
| Customer contact | `email`, `phone`, `mobile`, `phone_e164` (E0-03). [Phone.php](../app/Support/Phone.php) `toE164()` normalises Malaysian numbers. | Good. `phone_e164` is the source for wa.me. No preferred language. |
| Reminders | [SendPaymentReminders.php](../app/Console/Commands/SendPaymentReminders.php): daily 10:00, opt-in per tenant (`settings.reminders.payment_reminders`), email only, fixed milestones 7/14/30 days overdue, de-duplicated by `invoices.reminder_level`. [PaymentReminderMail](../app/Mail/PaymentReminderMail.php) has an English hard-coded subject and Blade body; skips customers with no email. | No WhatsApp, no "before due" reminder, no per-tenant wording or language, no log, no link to the invoice. The admin-editable `email_templates` row `payment-reminder` is never used by this mail. |
| AR aging | [ReportService.php](../app/Services/ReportService.php) L199–262: issued invoices with balance > 0, buckets from `now()`, flat list. [ARAgingExport.php](../app/Exports/ARAgingExport.php) is broken: calls `Customer::invoices()` (doesn't exist), reads `amount_paid` (column is `paid_amount`), only `status = posted`, inverted bucket sign. | No as-of date, no per-customer grouping. Statement and Letter of Demand both need per-customer, as-of-date figures. |
| Statement of Account | **Does not exist.** (The "Statement page" in P4-01 is the bank-account statement.) `Customer` has no `invoices()`, `receipts()` or `creditNotes()` relations. Credit notes link to at most one invoice via `credit_notes.invoice_id`. | Build from scratch (G3-01, G3-02). |
| Letter of Demand | Does not exist. | G3-03. |
| Language | React uses i18next ([i18n.ts](../resources/js/i18n.ts), `en` + `ms`, choice stored per browser). Backend has **no `lang/` directory** and no tenant or customer language setting. PDFs and emails are English. | Documents sent to customers must follow the company's (or customer's) language, not the clerk's browser (G0-03). |
| Scheduler / queue | `routes/console.php` runs the daily jobs and `queue:work --stop-when-empty` every minute (P3-07); heartbeat on the admin dashboard. | Good. Reminder and missed-webhook sweeps can ride on it. |

---

## 2. Target design

### 2.1 Components

```
app/Services/Sales/
  ReceiptRecorder.php            // G0-02: one entry point to create + allocate + post a receipt
  CustomerLedger.php             // G3-01: as-of-date balances, statement lines, aging per customer
app/Services/Sharing/
  DocumentShareService.php       // G0-04: create / resolve / revoke public links
app/Services/Payments/
  DuitNowQr.php                  // G1-01: decode, validate (EMVCo + CRC), re-render
  Chip/ChipClient.php            // G4-02: HTTP client for one set of CHIP credentials
  Chip/TenantChipGateway.php     // G4-03: payment requests for a tenant's invoices
  Chip/PurchasePaidHandler.php   // G4-04: webhook → ReceiptRecorder
app/Services/Messaging/
  WhatsAppLink.php               // G2-01: wa.me URL from E.164 + rendered text
  MessageTemplates.php           // G2-02: per-tenant BM/EN templates with placeholders
app/Http/Controllers/Public/
  SharedDocumentController.php   // /d/{token} page, PDF, Pay now
  ChipWebhookController.php      // /webhooks/chip/{connection}
app/Http/Controllers/Sales/
  CustomerStatementController.php
  DemandLetterController.php
```

### 2.2 New tables

| Table | Purpose | Key columns |
|---|---|---|
| `document_shares` | Public, expiring, revocable links | tenant_id, `shareable_type`/`shareable_id` (Invoice, CustomerStatement snapshot, DemandLetter), `token_hash` (SHA-256, unique), expires_at, revoked_at, created_by, view_count, first_viewed_at, last_viewed_at |
| `document_deliveries` | What was sent, to whom, how | tenant_id, `deliverable_type`/`_id`, channel (`email`, `whatsapp`, `link`, `print`), purpose (`invoice`, `reminder`, `statement`, `demand`), recipient, share_id, sent_by (nullable = system), sent_at, status (`queued`, `sent`, `opened_wa`, `failed`), meta JSON |
| `reminder_tasks` | WhatsApp reminders waiting for a human tap (G2-03) | tenant_id, invoice_id, milestone, due_on, status (`open`, `sent`, `skipped`), delivery_id |
| `message_templates` | Per-tenant wording | tenant_id (null = system default), key (`invoice_share`, `reminder_before_due`, `reminder_overdue`, `statement`, `demand_cover`), locale, channel, subject, body, is_active |
| `demand_letters` | Issued Letters of Demand | tenant_id, number, customer_id, issued_on, deadline_on, amount, invoices snapshot JSON, locale, status (`issued`, `settled`, `withdrawn`), pdf_path, issued_by |
| `tenant_payment_accounts` | A company's own CHIP connection | uuid (used in webhook URL), tenant_id, provider (`chip`), brand_id, api_key (`encrypted`), public_key (PEM, fetched), is_sandbox, clearing_bank_account_id, status (`active`, `disabled`, `error`), last_checked_at, last_error |
| `payment_requests` | One CHIP purchase for one invoice | tenant_id, invoice_id, payment_account_id, provider_purchase_id (unique), amount_cents, currency, status (`created`, `paid`, `failed`, `expired`, `cancelled`, `needs_review`), checkout_url, expires_at, paid_at, payment_method, receipt_id, last_payload JSON |

### 2.3 The public page ties it together

```
WhatsApp / email / printed link
            │
            ▼
   /d/{token}  (no login; tenant resolved from document_shares row)
   ├─ invoice summary: company, number, dates, amount due, status (Paid badge once paid)
   ├─ Download PDF
   ├─ DuitNow QR + bank details             (G1, always if configured)
   └─ [Pay now] → payment_request → CHIP checkout (FPX / DuitNow / card)   (G4, if connected)
                                     │
                       CHIP success_callback (signed)
                                     ▼
                 Receipt created + allocated + posted, invoice → paid
```

Every channel (WhatsApp button, reminder email, statement, demand letter) points at the same page, so G1 and G4 improve all of them at once.

---

## 3. Master task list

| ✓ | ID | Title | Effort | Depends on |
|---|---|---|---|---|
| ☑ | G0-01 | 🔴 Real bank details on documents (remove the hard-coded Maybank account) | 0.5 d | — |
| ☑ | G0-02 | Extract `ReceiptRecorder` from `ReceiptController` | 0.5 d | — |
| ☑ | G0-03 | Document language: tenant default + customer override, backend `lang/` | 1 d | — |
| ☑ | G0-04 | Public document links (`document_shares`) and the `/d/{token}` page | 1.5 d | DG-5, DG-6 |
| ☑ | G0-05 | Delivery log + "Send" menu on the invoice page (email wired up) | 1 d | G0-04 |
| ☐ | G1-01 | DuitNow QR setup: upload, decode, validate | 1 d | DG-7 |
| ☐ | G1-02 | DuitNow QR on invoice / statement / demand PDFs and the public page | 0.5 d | G1-01, G0-01, coordinate with E2-07 |
| ☑ | G2-01 | "Send via WhatsApp" button (wa.me + share link) | 0.5 d | G0-04, G0-05 |
| ☑ | G2-02 | Reminder settings, templates (BM/EN) and email reminders v2 | 1.5 d | G0-03, G0-05 |
| ☑ | G2-03 | WhatsApp reminder queue ("Reminders due today") | 1 d | G2-01, G2-02, DG-9 |
| ☑ | G3-01 | `CustomerLedger`: as-of balances, statement lines, per-customer aging; fix AR aging + export | 1.5 d | — |
| ☑ | G3-02 | Statement of Account: page, PDF, share, bulk monthly send | 1 d | G3-01, G0-04, G0-05 |
| ☑ | G3-03 | Letter of Demand (Surat Tuntutan) | 1.5 d | G3-01, G0-03, DG-10 |
| ☑ | G4-01 | Connect a company's own CHIP account | 1 d | DG-1 |
| ☑ | G4-02 | `ChipClient` shared by subscriptions and tenants | 0.5 d | — |
| ☑ | G4-03 | Payment requests and the Pay now button | 1 d | G4-01, G4-02, G0-04, DG-2 |
| ☑ | G4-04 | Webhook → receipt, idempotent, signature mandatory | 1.5 d | G4-03, G0-02, DG-4 |
| ☑ | G4-05 | Missed-webhook sweeper, expiry, notifications | 0.5 d | G4-04 |
| ☑ | G4-06 | Pay-now link/QR on PDFs, payment history on the invoice page | 0.5 d | G4-03, G1-02, DG-8 |
| ☐ | G4-07 | Sandbox run, pilot tenants, user manual (BM/EN) | 1 d | all G4 |

**Suggested releases:**

| Release | Tasks | Why |
|---|---|---|
| **Hotfix** | G0-01 | Wrong bank account on every invoice PDF. Ship on its own, today. |
| **R-G1 "Share & scan"** (~1 week) | G0-02 … G0-05, G1, G2-01 | Customers can open the invoice from WhatsApp and pay by DuitNow QR. No third party involved. |
| **R-G2 "Chase"** (~1 week) | G2-02, G2-03, G3 | Reminders that actually reach people, statements and demand letters. |
| **R-G3 "Pay now"** (~1 week) | G4 | Online payment with automatic receipts. Needs a CHIP sandbox merchant account to test. |

**Interaction with the e-invoice plan.** E2-07 (validation QR on the PDF) and G1-02 both edit the invoice PDF's lower block. Do whichever comes second as a rebase, and keep the two QR codes visually separate and labelled (§5, G1-02). Posted-invoice voiding rules from E2-08 also apply to share links (G0-04 revokes them on void).

---

## 4. Phase G0 — Foundations

### G0-01 — 🔴 Real bank details on documents

**Problem.** `invoice.blade.php` L104–107 prints a placeholder bank account on every invoice. A search of `resources/views` and `app` on 13 Dec 2026 found it only in the invoice view; quotations print no bank details at all.

**Changes.**
- Migration: `bank_accounts.show_on_documents` (bool, default false) and `bank_accounts.account_holder_name` (nullable; defaults to the tenant name when printed).
- Settings → Bank accounts: a "Print on invoices" toggle. Allow several (some SMEs show two banks); order by name.
- New partial `pdf/partials/payment-details.blade.php` used by invoice, quotation and (later) statement and demand letter. It prints each flagged account: bank, holder, number. **If none is flagged, print nothing** — never a placeholder.
- One-off: on deploy, if a tenant has exactly one active bank-type account, flag it. Otherwise leave it and show a dashboard prompt "Choose which bank account to print on invoices".
- `grep -rn "1234567890\|Maybank" resources/views` must return nothing afterwards.

**Tests.** PDF HTML (render the view, don't parse the PDF) contains the flagged account and not the placeholder; with none flagged, no "Payment Details" block.

**Acceptance.** No tenant's PDF shows the placeholder. Tell tenants in the release note that older downloaded PDFs showed a wrong account (see DG-0).

### G0-02 — Extract `ReceiptRecorder`

**Problem.** The webhook (G4-04) must create a receipt exactly as the UI does. Today the logic is inside `ReceiptController::store`.

**Changes.**
- `ReceiptRecorder::record(ReceiptData $data): Receipt` with `customer_id`, `bank_account_id`, `date`, `payment_method`, `reference`, `amount`, `allocations[]`, `notes`, `source` (`manual`, `chip`). Moves the existing transaction, locking, outstanding checks, allocation, `recalculateBalance()` and `PostingService::post()` without changing behaviour.
- Works with no signed-in user: `created_by` null, and the receipt stores `source = 'chip'` (new nullable column `receipts.source`, default `manual`) so the UI can show "Recorded automatically from CHIP".
- Controller becomes validation + `ReceiptRecorder` call.
- *(Moved to G4-04: display labels for the `fpx`, `duitnow_qr`, `card`, `ewallet` payment methods CHIP receipts will carry. G0-02 stays a pure refactor.)*

**As built.** `App\Services\Sales\ReceiptData` (DTO, `fromValidated()`) and `ReceiptRecorder::record()`; logic moved unchanged. The recorder also refuses, inside the transaction, a customer or bank account outside the current tenant and an inactive/unlinked bank account, and throws `LogicException` without a tenant context. The controller keeps its bank-account check for the field error message. Migration `2026_12_15_000005` adds `receipts.source` (`manual` default). Tests: `ReceiptRecorderTest` (5).

**Tests.** Existing receipt tests stay green unchanged. New: recording inside `TenantContext::run()` with no auth user posts the same journal lines as the controller path.

### G0-03 — Document language

**Problem.** Customer-facing text (PDF labels, emails, WhatsApp text, demand letters) must be in the company's chosen language. Today the backend has no translations and no setting.

**Changes.**
- `tenant->settings['document_locale']` (`ms` default, `en`), editable on Settings → Profile. `customers.preferred_locale` (nullable; null = tenant default).
- `lang/ms/documents.php` and `lang/en/documents.php` for PDF labels and customer messages. Start with the strings G1–G3 need plus the invoice PDF; other PDFs can follow.
- Helper `DocumentLocale::for(Customer $c): string` and `App::setLocale()` around PDF rendering and mail building (queued mails use `->locale()`).
- Extend the key checker script from P4-02 to check `lang/ms` and `lang/en` have the same keys.

**Tests.** Invoice PDF for a BM customer shows "Invois" / "Jumlah Perlu Dibayar"; for an EN override shows "Invoice" / "Amount Due".

**As built.** Stacked on G2-03: G2-02 already added `customers.preferred_locale`, the tenant setting `document_locale` (on Settings → Reminders, with a per-customer language on the customer page) and `App\Support\DocumentLocale::for()`, and emails/reminders use them. G0-03 adds the documents.
- `lang/ms|en/documents.php`: invoice PDF labels, payment-details labels, PDF footer ("Dijana pada / Generated on"). The invoice PDF date uses the language's month names ("02 Disember 2026"). New rows under the total: Paid (receipts + credit notes), **Amount Due**, Due Date.
- `InvoicePdf::make/html($invoice, ?$locale)`: renders in the given language or `DocumentLocale::for(customer)`, then restores the app locale. Signed-in download accepts `?lang=ms|en`; the email attachment follows the email's language; the public link page and its PDF open in the customer's language (`?lang` still switches).
- `LangParityTest`: every file in `lang/ms` and `lang/en` has the same keys and `:placeholders` (React keeps `scripts/check-i18n.mjs`).
- Not moved: the company language stays on Settings → Reminders (the Settings page is rewritten on the E1/E2 branch; move it to Profile after that merge). Other PDFs (quotation, receipt, credit note, delivery order) are still English. Statements (G3-02) and demand letters (G3-03) should default to `DocumentLocale::for()` instead of the per-send / company setting once G2 and G3 are merged.
- **Merge notes:** `pdf/partials/payment-details.blade.php` and `InvoicePdf` are also rewritten by G4-06; keep G4-06's structure (bank QR, Pay online line, `viewData()`, LHDN-QR rule) with these `__('documents.*')` labels and the locale switch.
- Tests: `DocumentLanguageTest` (6), `LangParityTest` (1).

### G0-04 — Public document links

**Problem.** WhatsApp, reminders, statements and Pay now all need a link a customer can open without logging in.

**Changes.**
- `document_shares` table (§2.2). Token: 32 random bytes, base64url (43 chars). Store only its SHA-256 hash. URL `/d/{token}`.
- `DocumentShareService::create($shareable, ?Carbon $expiresAt)`, `resolve($token)` (constant-time lookup by hash, checks expiry, revocation and that the shareable is not void), `revoke()`.
- `SharedDocumentController`:
  - `show` — Inertia page with a minimal public layout (no app chrome): company name/logo, document number, dates, amount due, status, Download PDF, payment block (bank details, DuitNow QR from G1, Pay now from G4).
  - `pdf` — same PDF as the internal download, rendered in the document's locale.
  - Resolves the tenant from the share row and runs inside `TenantContext::run()`; never trusts a tenant id from the URL.
- Increment `view_count`, set `first_viewed_at` (shown on the invoice page as "Customer opened the link on …").
- Revoke all shares when an invoice is voided. Paid invoices stay viewable with a "Paid" badge.
- Headers: `X-Robots-Tag: noindex, nofollow`, `Referrer-Policy: no-referrer`, `Cache-Control: private, no-store`. Route throttle `throttle:60,1` per IP.
- Default lifetime from DG-5; each send creates a new share (so revoking one doesn't break others).

**Tests.** Valid token shows the page; expired, revoked, voided and unknown tokens return the same 404 page; a token from tenant A never shows tenant B's data; view counters update; noindex header present; page HTML contains no internal ids except the document number.

**As built.** `DocumentShareService` (create / resolve / revoke / recordView), `DocumentShare` model, migration `2026_12_15_000006`. Public `SharedDocumentController` (`/d/{token}`, `/d/{token}/pdf`, `PublicDocumentHeaders` middleware, `throttle:60,1`), page `Public/SharedInvoice.tsx`. Signed-in: `InvoiceShareController` (`POST sales/invoices/{invoice}/shares`, `DELETE …/shares/{share}`, `sales.create`) and a "Customer link" card on the invoice page (create + copy once, list with views/expiry, revoke).
- The invoice PDF is built by `App\Services\Sales\InvoicePdf` for both downloads. **When E1/E2 merges**, `SalesInvoiceController::pdf()` conflicts: keep the delegating version and move E2-03's `$invoice->validEInvoice` line into `InvoicePdf::make()`.
- Void is enforced at resolve time (a void invoice's links 404) rather than by revoking rows.
- Page text comes from `lang/ms|en/share.php` (`?lang=en` switch, default `ms`) so it doesn't touch `i18n.ts`; G0-03 will default it to the customer's language.
- Lifetime is read from `settings.sharing.link_days` (default 30, clamped 7–90); **no settings screen yet** (SettingsController/Settings page are rewritten on the E1/E2 branch; add it after that merge).
- `expires_at` is `dateTime`: a NOT NULL `timestamp` gets `ON UPDATE CURRENT_TIMESTAMP` on MariaDB/MySQL without `explicit_defaults_for_timestamp` and expired links on their first view. **The same bug exists today on `user_subscriptions.starts_at`.**
- Tests: `DocumentShareTest` (12).

### G0-05 — Delivery log and the "Send" menu

**Problem.** There is no send action and no record of sending.

**Changes.**
- `document_deliveries` table (§2.2) and an `InvoiceDeliveries` panel on [Invoices/Show.tsx](../resources/js/Pages/Sales/Invoices/Show.tsx) (timeline: sent by email to …, WhatsApp link opened by clerk, customer viewed link, paid online).
- "Send" dropdown next to Download PDF (posted / partial invoices only): **Email**, **WhatsApp** (G2-01), **Copy link**.
- Wire up email: rewrite `SendsInvoiceEmails` into `InvoiceMailer` that uses `message_templates` (`invoice_share`), includes the share link and attaches the PDF. Drop the non-existent `status = 'sent'` / `sent_at` writes; "sent" is derived from deliveries.
- Permission: `sales.create` to send (same people who can create invoices).

**Tests.** Sending email queues `InvoiceMail` with the PDF and a link, writes a delivery row; draft invoices can't be sent; void invoices can't be sent.

**As built.** Migration `2026_12_15_000008` (`document_deliveries`), `DocumentDelivery` model. `InvoiceSendController::email` (`POST sales/invoices/{invoice}/send/email`, `sales.create`, `throttle:20,1`): validates to/cc/subject/body/attach_pdf/locale, creates a share + a `queued` delivery, queues `InvoiceMail` after commit. `InvoiceMail` (rewritten): from the platform address as "{Company} (via Buku Kira)", Reply-To the company email, delivery id in an `X-BukuKira-Delivery` header, PDF built at send time through `InvoicePdf` (queue runs as the company, P3-14). `App\Listeners\MarkDocumentDeliverySent` (auto-discovered, `MessageSent`) marks `sent`; `InvoiceMail::failed()` marks `failed` with the error. Creating a customer link logs a `link` delivery. Invoice page: **Send** dropdown (Email dialog with BM/EN defaults, Copy customer link) and a "Sent to customer" card (channel, recipient, status, sender, link views). Rewrote the broken `emails/invoices/invoice-sent` view; removed the unused `SendsInvoiceEmails` trait.
- Email wording comes from `lang/ms|en/mail.php`, editable per send in the dialog; per-tenant `message_templates` arrive with G2-02.
- Send is offered for posted, partial and paid invoices (same rule as links); WhatsApp joins the menu in G2-01.
- Tests: `InvoiceSendTest` (9), including a real send through the array mailer.

---

## 5. Phase G1 — DuitNow QR on documents

**Background.** A merchant's bank issues a **static** DuitNow QR (EMVCo merchant-presented format). A static QR carries the merchant's account only; **the payer types the amount** [S2, S3]. PayNet requires the DuitNow QR logo, ruby frame and "MALAYSIA NATIONAL QR" tagline on any displayed DuitNow QR, and defines a "Print – Bill/Invoice" usage [S2, S4]. Payments by static QR are not linked to an invoice automatically: the clerk records the receipt as today (or G4 does it when the customer uses Pay now instead).

### G1-01 — DuitNow QR setup

**Changes.**
- Settings → Payments → DuitNow QR: upload the image the bank gave (PNG/JPG/PDF first page), or paste the QR text if the bank provides it.
- Server decodes it (add a pure-PHP decoder, e.g. `khanamiryan/qrcode-detector-decoder`; ⚠ check licence and maintenance before adding) and validates:
  - EMVCo TLV structure, payload format indicator `00 02 01`;
  - point of initiation `01 02 11` (static) — reject dynamic codes (they expire / carry a fixed amount);
  - CRC (tag `63`) matches;
  - a merchant account template that belongs to DuitNow (⚠ confirm the GUID/AID value against the PayNet merchant-presented specification [S3] before release);
  - merchant name (tag `59`) shown to the user to confirm: "This QR pays **KEDAI ABC ENTERPRISE**. Is that right?".
- Store `tenant->settings['duitnow_qr'] = ['payload' => …, 'merchant_name' => …, 'uploaded_at' => …]`. Keep the payload, not the image, so the QR can be re-rendered sharply at any size. Keep the original upload on the private disk for support.
- Owner / admin only.

**Tests.** Valid sample payload accepted; wrong CRC, dynamic QR, non-EMVCo text, non-QR image rejected with clear messages.

### G1-02 — DuitNow QR on documents and the public page

**Changes.**
- Partial `pdf/partials/duitnow-qr.blade.php` inside the payment-details block from G0-01: QR (≥ 30 mm printed), DuitNow branding per PayNet guidelines (add the official logo asset only after checking the brand-use terms [S4]), and the text "Scan with any banking or e-wallet app. Enter **RM 1,234.50** and reference **INV-20261213-0001**." (BM/EN).
- Shown on invoices with an outstanding balance, statements (with the statement total) and demand letters. Hidden on paid invoices, credit notes and quotations (quotations: tenant setting, default off).
- The existing QR slot: once E2-07 lands it is the **LHDN validation QR**, placed near the e-invoice block and labelled "e-Invoice validation (LHDN)". The DuitNow QR sits in Payment Details labelled "Pay by DuitNow QR". Two unlabelled QRs side by side would confuse customers.
- Until E2-07 lands, stop printing the JSON-blob QR (it helps no one): print the existing QR only when a valid e-invoice exists.
- Public page (G0-04) shows the same QR with a "Save image" button for phone users who can't scan their own screen.

**Tests.** QR present with DuitNow configured and balance > 0; absent when paid; the rendered QR decodes back to the stored payload (round-trip test using the decoder from G1-01).

---

## 6. Phase G2 — WhatsApp sharing and reminders

**Approach.** Use **click-to-chat links** (`https://wa.me/<number>?text=<text>`): free, no Meta account, works from the clerk's phone or WhatsApp Web, and the message comes from the company's own number, which customers trust. The WhatsApp Business Cloud API (fully automatic sending) is a later option (§11, DG-9) because it needs Meta business verification, pre-approved templates and per-message fees.

### G2-01 — "Send via WhatsApp" button

**Changes.**
- `WhatsAppLink::forCustomer(Customer $c, string $text): string`. Number = `phone_e164` (or `Phone::toE164(mobile ?? phone)`), digits only without `+`. No usable number → `https://wa.me/?text=…` so the clerk picks the contact in WhatsApp; the UI says "No mobile number saved — you'll choose the contact in WhatsApp" and offers to save one.
- Button in the Send menu (G0-05) and on the invoice list row menu. Flow: POST creates the share + delivery (`channel = whatsapp`, `status = opened_wa`) and returns the URL; the browser opens it in a new tab. (Opening needs a user click; don't redirect server-side.)
- Message from template `invoice_share` in the customer's locale, e.g. BM default:

  > Salam {customer_name}, ini invois {invoice_number} daripada {company_name} berjumlah {amount_due}, perlu dibayar sebelum {due_date}. Lihat & bayar: {link}  
  > Terima kasih.

  Keep it under ~700 characters; WhatsApp previews the link.
- Same button on statements (G3-02) and demand letters (G3-03).

**Tests.** URL format and encoding (BM text with `&`, newlines, emoji-safe); number normalisation for `012-345 6789`, `+60 12 345 6789`, `60123456789`; no-number fallback; delivery row written.

**As built.** `App\Services\Messaging\WhatsAppLink` (`numberFor`, `forCustomer`, `to`); `rawurlencode`, `\r\n` → `\n`. `InvoiceSendController::whatsappDraft` (`GET sales/invoices/{invoice}/send/whatsapp`: number, messages BM/EN, `can_save_phone`) and `::whatsapp` (`POST …/send/whatsapp`, `sales.create`, `throttle:30,1`): creates a share + a delivery (`channel = whatsapp`, `status = opened_wa`, `recipient` = E.164 or null, `meta.locale`) and returns the wa.me URL as JSON. Shared `WhatsAppSendDialog.tsx` used from the Send menu and the invoice list row menu ("Send via WhatsApp", posted/partial/paid only); the "Sent to customer" card shows WhatsApp rows.
- **Number:** `mobile` first, then `phone`. Not `phone_e164`: E0-03 derives it from `phone`, which is often a landline. `App\Support\Phone` and its test are copied **byte-for-byte** from the E0-02 branch so the E-branch merge is a clean add/add.
- The dialog lets the user edit the number (empty = choose in WhatsApp) and, if the customer has no mobile and the user has `sales.edit`, tick "Save as the customer's mobile number" (saved as typed). An unreadable number is a validation error.
- Message from `lang/ms|en/whatsapp.php` (`invoice`, and `invoice_paid` so paid invoices don't say "RM 0.00 due"), editable in the dialog, max 1,000 characters. *(G2-02 moved these into `message_templates` keys `invoice_share` / `invoice_paid`.)* `{link}` is replaced by the fresh link; if the user deletes it, the link is appended. Per-tenant wording moves to `message_templates` in G2-02.
- Pop-ups: the tab is opened synchronously in the click and pointed at the URL when the POST returns; if the browser blocked it, the dialog shows an "Open WhatsApp" link instead.
- Statements (G3-02) and demand letters (G3-03) reuse `WhatsAppLink` and the dialog pattern when they're built.
- Tests: `InvoiceWhatsAppTest` (16), `WhatsAppLinkTest` (6), `PhoneTest` (from E0-02).

### G2-02 — Reminder settings, templates and email reminders v2

**Changes.**
- Settings → Reminders (replaces the single toggle; migrate the existing value):
  - enabled (bool);
  - schedule: list of offsets in days relative to due date, default from DG-12 (e.g. `-3, 0, 7, 14, 30`);
  - channel per customer: `email`, `whatsapp`, `both`, `none` — new `customers.reminder_channel` (default `email` if email present, else `whatsapp` if mobile present);
  - per-customer "Don't remind" flag (for disputes / VIPs) = `none`.
- `message_templates` with system defaults (BM + EN) for `reminder_before_due`, `reminder_due`, `reminder_overdue`; tenants can edit wording on Settings → Templates. Placeholders: `{customer_name} {company_name} {invoice_number} {invoice_date} {due_date} {days_overdue} {amount_due} {link}`. Unknown placeholders rejected on save.
- `SendPaymentReminders` v2:
  - reads the tenant schedule instead of `MILESTONES`;
  - de-duplication: keep `reminder_level`, but store the **offset** reached (index into the schedule) and use `document_deliveries` as the log; a missed day still sends only the latest milestone;
  - email channel: `PaymentReminderMail` built from the template in the customer's locale, with a fresh share link and (optional, tenant setting) the PDF;
  - whatsapp channel: creates a `reminder_tasks` row (G2-03) instead of sending;
  - skips invoices with `reminder_channel = none`, void/paid, or a demand letter issued in the last N days (G3-03 takes over).
- Retire the unused `email_templates` row `payment-reminder` (or point it at the new defaults) so there aren't two sources of wording.

**Tests.** Schedule offsets produce the right milestone per day; before-due reminder fires at −3 and not again; catch-up after missed days sends one; locale respected; customers with `none` skipped; delivery rows written; dry-run lists without sending.

**As built.** Migration `2026_12_15_000009`: `message_templates`, `reminder_tasks`, `customers.reminder_channel` + `preferred_locale`, `invoices.reminder_offset`. `App\Services\Messaging\ReminderPolicy` (settings, schedule, milestone, template key, channel per customer) and `MessageTemplates` (get / default / render / placeholder check / values for an invoice). `SendPaymentReminders` rewritten; `PaymentReminderMail` and its view deleted — reminder emails are `InvoiceMail` (company name, Reply-To, link button, optional PDF, delivery header) with `purpose = reminder`, `sent_by = null`.
- **Schedule:** `settings.reminders.schedule`, default DG-12 (−3, 0, 7, 14, 30), −30…365, max 8 steps. **Companies that had reminders on keep [7, 14, 30]** (set by the migration): their settings screen promised exactly that, and before-due emails to their customers would be a surprise. They can switch on the new default from the Reminders page.
- **De-duplication:** `invoices.reminder_offset` (signed; the plan's "index into the schedule" would break when the schedule is edited). Copied from `reminder_level`, which is no longer written.
- **Channel:** `customers.reminder_channel` null = automatic (email if an address, else WhatsApp if a readable number, else none), worked out on each run rather than fixed at migration, so adding an email later just works. "Email" with no address and "none" don't advance the offset.
- **WhatsApp:** creates a `reminder_tasks` row (one per invoice × offset; a newer offset marks an older open task `skipped`, reason `superseded`). No link is made until a person sends it (G2-03). Paid-plan gating (DG-11) belongs to G2-03.
- **Timing rules added:** no reminder on the invoice's own date (it may not have been sent yet), and none within 24 h of a person sending the invoice (email / WhatsApp / link); the next run picks it up.
- **Templates:** defaults in `lang/ms|en/templates.php`, not system rows in the table (`tenant_id` is NOT NULL; versioned with the code). Keys `invoice_share`, `invoice_paid`, `reminder_before_due`, `reminder_due`, `reminder_overdue` × `email` / `whatsapp` × `ms` / `en`. The G0-05 email dialog and the G2-01 WhatsApp dialog now read them too. `{days_overdue}` is 0 before the due date. Statement and demand templates come with G3.
- **Language (part of G0-03):** `App\Support\DocumentLocale::for($customer)` = `customers.preferred_locale` → `settings.document_locale` → `ms`. The company setting is on the Reminders page for now; G0-03 moves it to Settings → Profile and adds translated PDFs. The send dialogs open in this language.
- **UI** on separate pages and a separate form because the E1/E2 branch rewrites `SettingsController`, Settings/Index and the customer form: **Settings → Reminders** (`master/settings/reminders`: switch, schedule editor, PDF, language, customers per channel, unsent WhatsApp count), **Settings → Message templates** (`master/settings/message-templates`: per message/channel/language, placeholder buttons, live preview, "Use default"), and a **WhatsApp & reminders** card on the customer edit page (`PUT master/customers/{customer}/messaging`, `sales.edit`: mobile number, channel, language — the main customer form has no mobile field). The Settings page's reminder card now links to both pages.
- The platform `email_templates` row `payment-reminder` is deleted by the migration and removed from the seeder and admin preview.
- **Not yet:** pausing reminders while a Letter of Demand is open (G3-03).
- Tests: `PaymentRemindersV2Test` (16), `ReminderSettingsAndTemplatesTest` (13); the three P3-08 reminder tests in `ScheduledCommandsTest` moved there. Migration backfill checked by hand on MySQL (legacy tenant → [7, 14, 30], `reminder_level` 14 → `reminder_offset` 14, platform row removed, rollback clean).

### G2-03 — WhatsApp reminder queue

**Changes.**
- Dashboard card + page **"Reminders to send today (n)"**: one row per open `reminder_task` with customer, invoice, amount, days overdue and a **Send on WhatsApp** button (opens the prefilled wa.me link, marks the task `sent`, writes the delivery). "Skip" with an optional reason.
- "Send all" opens them one after another (browsers block multiple pop-ups; show a step-through dialog "3 of 8 — Open WhatsApp").
- Tasks older than 7 days that were never actioned expire to `skipped` so the list doesn't grow forever.
- Optional daily email to the owner at 9:00: "You have 8 WhatsApp reminders to send" (setting).

**Tests.** Daily run creates tasks only for whatsapp-channel customers; sending marks task and writes delivery; expiry job.

**As built.** `ReminderTaskController` (`sales/reminders`: index `sales.view`; `POST {task}/send` and `{task}/skip`, `sales.create`), page `Sales/Reminders/Index.tsx`, sidebar item under Sales, dashboard banner ("WhatsApp reminders to send: n", only when n > 0 and the user can send).
- **Send:** under a row lock, refuses a task already handled (409); a paid / void / zero-balance invoice marks the task `skipped` (`settled`) and returns 409. Otherwise a fresh customer link, the template for the task's offset (`reminder_before_due` / `_due` / `_overdue`, WhatsApp, customer's language), a delivery (`whatsapp`, `reminder`, `opened_wa`, `sent_by` = user, `meta.task_id`), task → `sent`, and the wa.me URL back. No message editing here; the user can still edit in WhatsApp.
- **Send all:** a step-through dialog ("3 of 8"), one click per WhatsApp tab; Skip and Stop in the dialog. Pop-up blocked → an "Open WhatsApp" link.
- **Expiry** runs at the start of `invoices:payment-reminders`, across all companies (also those that switched reminders off): open tasks for settled invoices → `skipped`/`settled`; open tasks with `due_on` more than 7 days ago → `skipped`/`expired`. The page also hides tasks for settled invoices straight away.
- **Owner email:** sent **at the end of the 10:00 reminder run**, not at 9:00 as planned: tasks are created at 10:00, so a 9:00 email would always be a day behind. One `WhatsAppRemindersWaitingNotification` (bilingual) per company with open tasks, to the owner (`SubscriptionLimitService::getTenantOwner`). Setting `reminders.whatsapp_digest`, default on, on Settings → Reminders.
- **Plan gating (DG-11):** `SubscriptionLimitService::onPaidPlan()` — the owner's active plan has a price > 0. Like `isReadOnly()`, companies with no owner, a super-admin owner, or an owner without any subscription history are not restricted. On other plans no tasks are created ("whatsapp" customers get nothing, "both" gets email), the page shows an upgrade note, send/skip return 403 and the dashboard shows nothing; Settings → Reminders explains this. There was no feature-flag mechanism (plan `features` are marketing text); this is the first paid-only check.
- Tests: `ReminderTasksTest` (14).

---

## 7. Phase G3 — Statement of Account and Letter of Demand

### G3-01 — `CustomerLedger` and AR aging fixes

**Problem.** Statements and demand letters need a customer's balance **as at a date**, and the transactions between two dates. The stored `outstanding_amount` is "now" only. AR aging has no as-of date or customer grouping, and the Excel export is broken.

**Changes.**
- Add `Customer::invoices()`, `receipts()`, `creditNotes()` relations.
- `CustomerLedger` (document-based, like AR aging; the GL has no customer sub-ledger):
  - `balanceAsOf(Customer, Carbon $date)`: Σ issued invoices dated ≤ date − Σ non-void receipt amounts dated ≤ date − Σ posted credit notes dated ≤ date. (Uses receipt totals, not allocations, so unallocated money still reduces the balance.)
  - `invoiceOutstandingAsOf(Invoice, Carbon $date)`: invoice total − allocations from receipts dated ≤ date − linked credit notes dated ≤ date. A receipt **voided after** the date still counted as void (accept: statements regenerate from current data; document this).
  - `statementLines(Customer, $from, $to)`: opening balance, then invoices (debit), receipts (credit), credit notes (credit) in date order with running balance, then closing balance.
  - `aging(Customer|null, Carbon $asOf)`: buckets current / 1–30 / 31–60 / 61–90 / > 90 by due date, per invoice and per customer.
  - All maths in integer cents / bcmath (ground rule 3).
- `ReportService` AR aging uses `CustomerLedger::aging()`; add an **as-of date** filter and **group by customer** (expandable rows) on [ARAging.tsx](../resources/js/Pages/Reports/ARAging.tsx); add `t()` keys.
- Rewrite `ARAgingExport` on top of `CustomerLedger` (fixes the missing relation, `amount_paid`, partial invoices and bucket sign).

**Tests.** Ledger scenarios: partial payment before/after the as-of date, credit note, void receipt, unallocated receipt, invoice dated after as-of excluded. **Invariant:** Σ customer balances as of today = Σ `outstanding_amount` of issued invoices − unallocated receipt amounts (flag any difference). Export downloads and totals match the screen.

**As built.** `App\Services\Sales\CustomerLedger` (`balanceAsOf`, `invoiceOutstandingAsOf`, `statementLines`, `aging`, `cents`/`money`), `Customer::invoices()/receipts()/creditNotes()`. Built on `main`, independent of the G2 branches.
- **Money:** sums come from SQL as decimal strings and are converted with `bcmul(…, '100')` to integer cents; floats only in the output.
- **Aging** works per invoice (outstanding as at the date, bucket by days past due; an invoice with no due date is due on its own date) and per customer. Credits not tied to an aged invoice (unallocated receipts, credit notes without an invoice, over-credits) are a per-customer **`unapplied`** column (≤ 0), so each customer total = `balanceAsOf()` and the report total = Σ balances. Customers with only a credit balance are listed too. A handful of grouped queries, not one per invoice.
- **Statement lines:** opening (balance the day before `from`), then invoices, credit notes, receipts in date order (same day: invoice, credit note, receipt), running balance, closing = `balanceAsOf(to)`.
- **Known limits (documented in the class):** status is current status (a receipt or invoice voided after the date is void on the date too); customer opening balances entered only in the GL are not included (as before).
- **The invariant** needs one more term than the plan said: Σ balances = Σ `outstanding_amount` − unallocated receipt money − **posted credit notes without an invoice** (`computeBalance()` only counts linked credit notes). The test checks it.
- **Report:** `ReportService::arAging(?$asOf, ?$customer)` → `CustomerLedger::aging()`. `reports/ar-aging?as_of=…&customer_id=…`; page `Reports/ARAging.tsx` rewritten: date and customer filters, bucket cards, one row per customer (expand for its invoices, linked), totals row, unapplied column only when non-zero, PDF / CSV / Excel with the current filters; `arAging.*` keys in `i18n.ts`. PDF regrouped by customer with the as-of date. CSV: one row per invoice plus an "Unapplied credits" row per customer.
- **`ARAgingExport`** rewritten on `CustomerLedger` (per customer, unapplied column, totals row with the date). Fixes the missing relation, `amount_paid`, partly paid invoices and the reversed bucket sign.
- Tests: `CustomerLedgerTest` (13), existing `ReportServiceTest::test_ar_aging_report` passes unchanged.

### G3-02 — Statement of Account

**Changes.**
- Route `sales/customers/{customer}/statement?from=&to=` (default: start of the earliest unpaid invoice's month, or last 3 months, to today). Permission `sales.view` / `reports.view`.
- Page: summary (opening, invoiced, received, credited, closing), transaction table with running balance, aging strip at the bottom (current / 30 / 60 / 90 / > 90), "Open invoices only" toggle (open-item format; some customers prefer it).
- PDF `pdf/customer-statement.blade.php` in the customer's locale: company letterhead, "Penyata Akaun / Statement of Account", customer address (from `address_line_*`), period, table, aging, payment details + DuitNow QR (G1-02) + Pay now link if connected (pays the oldest invoices first — see DG-2), and "Please inform us within 14 days if there is any discrepancy".
- Share: public link to a **snapshot** (store the generated lines JSON on a `customer_statements` row so the link shows what was sent, not a moving figure). Send by email / WhatsApp from the page.
- Bulk: Reports → Statements → "Send statements for November 2026" to all customers with closing balance > 0 and an email (preview list, untick customers, then queue). Optional monthly schedule (1st of the month, tenant setting, off by default).

**Tests.** Statement totals equal `CustomerLedger`; opening balance = balance as of `from − 1`; PDF renders in BM and EN; snapshot link unchanged after a later receipt; bulk send skips zero-balance and no-email customers.

**As built.** Built on `feat/G3-01-customer-ledger` (needs `CustomerLedger`); independent of the open G2 branches.
- **Figures:** `CustomerStatementBuilder::build()` (on `CustomerLedger`) returns one array used by the page, the PDF and the snapshot: summary (opening, invoiced, received, credited, closing), activity lines with running balance, open items as at `to`, aging as at `to`. Open items + unapplied = closing. Default period: 1st of the month of the oldest invoice unpaid today, else the last three calendar months, to today. At most 5 years.
- **Snapshot:** migration `2026_12_15_000010` (`customer_statements`: customer, period, format `activity|open_items`, locale, closing_balance, `data` JSON, created_by). Created on every email or link, never changed. `DocumentShareService::isShareable()` accepts a `CustomerStatement`.
- **Page** `sales/customers/{customer}/statement?from=&to=&format=&locale=` (`sales.view`), `Sales/Statements/Show.tsx`: period filter, "Open invoices only" switch, BM/EN, summary cards, transactions (linked to the documents), aging strip, **Send** menu (Email dialog, Copy customer link), "Sent to customer" card (reuses `DeliveryLogCard`). Linked from the customer row menu and each AR aging customer row (as-of date carried over).
- **PDF** `pdf/customer-statement.blade.php` via `CustomerStatementPdf` (renders in the statement's language, restores the app locale): letterhead, "Penyata Akaun / Statement of Account", customer address (`address_line_*`, else `billing_address`, then postcode/city/state), period, table, aging, payment details (flagged bank accounts), 14-day discrepancy notice. Labels in `lang/ms|en/statement.php`.
- **Send:** `StatementSender` (email / link) → snapshot + fresh share + `document_deliveries` row (`purpose = statement`, deliverable = the snapshot). `CustomerStatementMail` mirrors `InvoiceMail` (same delivery header, so `MarkDocumentDeliverySent` marks it sent; `failed()` marks failed); PDF attached from the snapshot. Email field is `recipient` (`to` is the period end in the query string). `sales.create`, `throttle:20,1`.
- **Public link:** `/d/{token}` for a statement renders `Public/SharedStatement.tsx` from the snapshot (no customer address/email, no internal ids), `?lang=` switch, PDF from the snapshot. Shows "figures as at …".
- **Bulk:** Reports → Statements of Account → `sales/statements?month=YYYY-MM` (`Sales/Statements/Index.tsx`): customers with balance > 0 at month end, no-email ones greyed out and skipped, untick, BM/EN, attach PDF, send (`sales.create`, `throttle:5,1`, max 500). Period = the calendar month. Recent sends listed.
- **Monthly schedule:** `statements:send-monthly` (1st, 08:00, `--month`, `--tenant`, `--dry-run`), only for tenants with `settings.statements.monthly_auto` (off by default; toggle + language on the bulk page, `settings.edit`). Once per month and tenant (batch `auto-statements-YYYY-MM`). Language from `settings.statements.locale` until G0-03 gives a document locale.
- **Not yet:** WhatsApp button (add when G2-01 merges, same as invoices), DuitNow QR (G1-02), Pay now (G4). The PDF footer ("Generated on …") comes from the shared layout and is English.
- Tests: `CustomerStatementTest` (11).

### G3-03 — Letter of Demand (Surat Tuntutan)

**Background (⚠ to be confirmed by a Malaysian lawyer before release, DG-10).** A letter of demand is not required before suing, but it shows the debtor was given notice and helps on costs [S6, S7]. A company may issue it itself. A typical letter states the debt and the invoices, gives a deadline (commonly 7–14 days), says how to pay and states that legal action may follow. The Small Claims Procedure in the Magistrates' Court covers claims up to RM5,000, but sources disagree on whether companies may use it, so the app must not say they can [S6, S7]. Interest is claimed only if the tenant's terms provide for it.

**Changes.**
- From the customer statement or AR aging row: **"Issue Letter of Demand"** (permission `sales.approve`, D9). Pre-checks: balance > 0; at least one invoice past due by ≥ N days (default 30); warn if a reminder or demand letter went out in the last 7 days; refuse for customers flagged "dispute".
- Form: overdue invoices (pre-ticked, editable), amount (sum, read-only), deadline (default 14 days), payment instructions (from G0-01 / G1 / G4), optional interest clause (shown only if the tenant fills in its contractual rate and basis), signatory (existing tenant signature), language (customer locale default).
- Numbering: add `demand_letter` → `LOD-{Y}-{n}` to [NumberingService](../app/Services/NumberingService.php).
- Saves a `demand_letters` row with the invoice snapshot and the rendered PDF on the private disk (the letter is evidence; it must never change after issue).
- Template (BM primary, EN): letterhead; date; "Rujukan: LOD-2026-0001"; "**Pos Berdaftar / Emel**"; customer name and address; subject "**TUNTUTAN BAYARAN HUTANG SEBANYAK RM…**"; table of invoices (number, date, due date, outstanding); demand to pay within N days of the letter; payment details; notice that the company may start legal proceedings without further notice and claim costs; signatory. **No "without prejudice" wording.** Footer disclaimer for the tenant on screen only (not on the letter): "Buku Kira provides a template, not legal advice."
- Delivery: email (PDF attached + link), WhatsApp link, or "Print for registered post (A.R. card)". All logged in `document_deliveries`.
- Status: when the customer's balance on those invoices reaches 0, mark `settled` automatically; owner can mark `withdrawn`. Reminders for those invoices pause while a letter is `issued` (G2-02).
- AR aging and customer page show "LOD issued 13 Dec, deadline 27 Dec".

**Tests.** Pre-check refusals; number sequence per tenant; PDF frozen (regenerating after a receipt doesn't change the stored file); settled on full payment; BM/EN; interest clause absent unless configured.

**As built.** Stacked on G3-02 (statement page is the entry point). ⚠ **DG-10 still open: the BM/EN wording in `lang/ms|en/demand.php` must be reviewed by a lawyer before release.**
- **Tables:** migration `2026_12_15_000011`: `demand_letters` (number unique per tenant, customer, issued_on, deadline_on, amount, `invoices` JSON snapshot, `details` JSON with customer + company letterhead + payment accounts + deadline days + interest + signatory, locale, status `issued|settled|withdrawn`, pdf_path, issued_by, settled/withdrawn fields) and `customers.in_dispute` + `dispute_note`.
- **Numbering:** `demand_letter` → `LOD-{Y}-{n}` in `NumberingService`.
- **`DemandLetterService`:** `check()` refuses when the customer is in dispute, owes nothing, or has no invoice ≥ `settings.demand.min_days_overdue` (default 30) days overdue; warns on a reminder/letter in the last 7 days or an open letter. `issue()` re-checks inside a transaction with the customer row locked, accepts only that customer's overdue invoices, snapshots everything, numbers it, renders the PDF once and stores it on the private `local` disk (`demand-letters/{tenant}/{number}.pdf`). Every later view, download, email and link serves that file. `settleCovered()` marks a letter settled when all its invoices are paid or voided (called from an `Invoice::saved` hook, the letter page and the public page). `withdraw()` needs a reason.
- **Template** `pdf/demand-letter.blade.php`: letterhead (name, SSM/BRN, address), Rujukan, Tarikh, "Pos Berdaftar / E-mel", customer name and address, "TUNTUTAN BAYARAN HUTANG SEBANYAK RM…", invoice table, demand to pay within N days (7–30, default 14) with the date, interest sentence only when a rate **and** basis are entered, payment details, legal-proceedings-and-costs notice, "if already paid" line, signatory (optional company signature image). No "without prejudice", no small-claims wording, no report footer. Disclaimer "Buku Kira provides a template, not legal advice" on screen only.
- **Screens:** "Issue Letter of Demand" and "Mark in dispute" on the customer statement; issue form `Sales/DemandLetters/Create.tsx` (refusals block, warnings shown, overdue invoices pre-ticked, not-yet-due ones disabled); letter page `Show.tsx` (View PDF, Send → Email / Copy customer link / Print for registered post, delivery log, Withdraw); list `Index.tsx` (status filter) in the Sales menu. AR aging customer rows and the statement page show the open letter ("LOD issued …, deadline …").
- **Delivery:** all logged in `document_deliveries` (`purpose = demand`; channels email, link, print). `DemandLetterMail` attaches the stored PDF and uses the shared delivery header. Public `/d/{token}` → `Public/SharedDemandLetter.tsx` (summary from the snapshot, stored PDF); withdrawing a letter makes its links 404.
- **Reminders:** `invoices:payment-reminders` skips invoices under an open letter; they resume after withdrawal. **When G2-02 merges,** move that rule into its v2 command (G2-02 already lists it).
- **Permissions / gating:** issue, send, print and withdraw need `sales.approve` (D9); dispute flag `sales.edit`; viewing `sales.view`. The feature sits behind the site module `demand_letters` (Admin → Modules), which is **off by default** (DG-10: a module can now declare `'default' => false` in `Modules::ALL`; the others stay on). While off, the menu item, the "Issue Letter of Demand" button and all routes are gone. DG-11 (paid plans only) also rides on this switch: plan `features` are display strings with no enforcement, so per-plan gating still needs building.
- **Not yet:** WhatsApp (G2-01), DuitNow QR (G1-02), Pay now (G4), customer-language default (G0-03).
- Tests: `DemandLetterTest` (9); `RouteSmokeTest` and `ModuleSettingsTest` updated for the new routes and module.

---

## 8. Phase G4 — "Pay now" through the company's own CHIP account

**Model (DG-1).** Each company signs up with CHIP as its own merchant and pastes its **Brand ID** and **API secret key** into Buku Kira. Money goes from the customer straight to the company's CHIP account; Buku Kira never holds funds. Buku Kira creates purchases with the company's key and verifies callbacks with the company's public key.

CHIP facts used here [S1]: purchases are created with `POST /purchases/` (Bearer API key, `brand_id`, client, products, `reference`, `success_callback`, `success_redirect`); the success callback is signed with RSA PKCS#1 v1.5 over SHA-256 of the raw body, base64 in `X-Signature`; the public key for callbacks comes from `GET /public_key/` for that account. ⚠ Confirm the exact header name and payment-method field names for Collect in the API reference before G4-04.

### G4-01 — Connect a company's own CHIP account

**Changes.**
- `tenant_payment_accounts` table (§2.2). `api_key` uses the `encrypted` cast and is `$hidden`; it never goes to the browser (show "•••• last 4").
- Settings → Payments → Online payments (owner only): Brand ID, API secret key, Sandbox toggle, **clearing account** (a bank account, default: auto-create "CHIP Clearing" bank account mapped to a new GL asset account `1150 CHIP Clearing`; see DG-3).
- "Test connection": calls `GET /public_key/` with the key (stores the PEM) and the payment-methods endpoint for the brand (shows "FPX, DuitNow QR, Visa/Mastercard enabled"). Saves `status = active` only if both succeed.
- Disconnect = `status = disabled`; existing open payment requests are cancelled on the public page.
- Plan gating per DG-11 (module middleware `module:online_payments`) and global flag `features.online_payments` (default false).

**Tests.** Key stored encrypted, never in Inertia props (assert on the shared props JSON); test-connection success/failure with `Http::fake`; non-owner gets 403.

**As built.** Built on `main`, independent of the G2/G3 branches.
- **Flags:** `features.online_payments` (`FEATURE_ONLINE_PAYMENTS`, default **false**; the page 404s and the menu item is hidden while off) and site module `online_payments` (Admin → Modules). DG-11 per-plan gating: plan `features` are not enforced anywhere yet, so the module is the switch, as for demand letters.
- **Table** `tenant_payment_accounts` (migration `2026_12_15_000012`): `uuid` (for the G4-04 webhook URL), tenant, provider `chip` (unique per tenant), brand_id, `api_key` (`encrypted` cast, `$hidden`), `api_key_last4`, `public_key` PEM (hidden), is_sandbox, clearing_bank_account_id, payment_methods JSON, status `active|disabled|error`, last_checked_at, last_error, connected_by. Model `TenantPaymentAccount::activeChipFor($tenantId)` is what G4-03 will ask.
- **Client:** `App\Services\Payments\Chip\ChipClient` with only `getPublicKey()` and `paymentMethods()` so far (15 s timeout, one retry on connection errors, no secrets in logs, friendly `ChipException` messages). **G4-02** adds purchases and signature checks and moves the subscription `ChipGateway` onto it. ⚠ Response shapes of `/public_key/` and `/payment_methods/` still to confirm in the sandbox (G4-07).
- **`ChipConnectionService`:** `connect()` tests the key (public key + methods) **before** saving anything, so a typo never replaces a working connection; `test()` refreshes key and methods or marks `error`; `disconnect()` sets `disabled` (G4-03 will also cancel open payment requests there); "Test and reconnect" re-enables. Clearing account (DG-3, gross): an existing bank account, or an auto-created "CHIP Clearing" bank account (`account_type = chip_clearing`, not printed on documents) on a new GL asset account `1150` under 1100 (next free `115x` if 1150 is taken).
- **Screen** Settings → Online payments (`master/settings/online-payments`, `Settings/OnlinePayments.tsx`, sidebar item for owners while the flag is on): Brand ID, write-only secret key (blank keeps the saved one; only "ending wxyz" is ever shown), sandbox switch, clearing account, status, enabled methods, Test / Disconnect. Routes need `settings.view` / `settings.edit`; the controller also requires the **owner** role (it decides where customers' money goes).
- **Not in G4-01:** the webhook URL is not shown to the user: G4-03 sends it with each purchase.
- Tests: `ChipConnectionTest` (8); `RouteSmokeTest` turns the flag on; `ModuleSettingsTest` includes the new module.

### G4-02 — `ChipClient` shared by subscriptions and tenants

**Changes.**
- `ChipClient(brandId, apiKey, sandbox)` with `createPurchase()`, `getPurchase()`, `getPublicKey()`, `paymentMethods()`, `verifySignature(rawBody, header, pem)`. Timeouts, one retry on connect errors, logging without secrets.
- `ChipGateway` (subscriptions) builds a `ChipClient` from the global row; behaviour unchanged.
- Move `normalisePublicKey()` and signature verification into the client so both paths share one tested implementation.

**Tests.** Existing `ChipWebhookSignatureTest` stays green; client unit tests with `Http::fake`.

**As built.** Stacked on G4-01 (the client started there).
- `App\Services\Payments\Chip\ChipClient` (`fromGateway()` for the platform row, `fromAccount()` for a company): `createPurchase()` (fills `brand_id`, requires `id` + `checkout_url` back), `getPurchase()` (id must look like a CHIP id and the answer must be that purchase), `getPublicKey()` (normalised PEM), `paymentMethods()`, static `verifySignature()` (returns false, never throws; an empty key is never accepted), `isValidPublicKey()`, `normalisePublicKey()`.
- **Retries:** GETs are retried once on a connection error; **`createPurchase()` is never retried** (a lost reply would otherwise create a second purchase). 15 s timeout, 5 s connect timeout.
- **Errors:** every failure is a `ChipException` with a message safe to show and the HTTP status as its code. Logs hold method, path (purchase ids reduced to `:id`), status and brand ID: never the key or response bodies.
- **`ChipGateway`** (subscriptions) now builds a `ChipClient` from the global row; payloads, return values and exception messages are unchanged, and it still skips the signature check when the platform row has no key (company callbacks in G4-04 always require one). `ChipGateway::normalisePublicKey()` stays as a proxy.
- ⚠ Still to confirm in the sandbox (G4-07): the callback signature header name for Collect, and the `/public_key/` and `/payment_methods/` response shapes.
- Tests: `ChipClientTest` (7); `ChipWebhookSignatureTest` and `ChipConnectionTest` unchanged and green.

### G4-03 — Payment requests and the Pay now button

**Changes.**
- `payment_requests` table (§2.2).
- Public page (G0-04) shows **Pay now** when the tenant has an active CHIP connection and the invoice has a balance. Click → `POST /d/{token}/pay`:
  - lock the invoice; amount = current `outstanding_amount` (DG-2: full balance only in v1);
  - reuse an open `created` request with the same amount that hasn't expired; otherwise create a new purchase:
    - `brand_id`; `client` = customer email (or a placeholder the company chooses if none) and name;
    - `purchase.products` = one line "Invoice INV-… " with `price` in cents; `currency` = MYR;
    - `reference` = invoice number; `success_callback` = `route('webhooks.chip.tenant', $account->uuid)`;
    - `success_redirect` / `failure_redirect` = back to `/d/{token}?payment=…`;
    - `due` / expiry per DG-5 (⚠ check CHIP field name);
  - store `provider_purchase_id`, `checkout_url`; redirect the customer to CHIP.
- Throttle the pay endpoint (`10/min` per token) to stop someone burning through purchases.
- After redirect back, the page shows "Payment received, thank you" only once the webhook has marked it paid; otherwise "We're confirming your payment…" with a short poll (the redirect itself proves nothing).

**Tests.** Purchase payload (amount in cents, reference, callback URL with the account uuid); reuse vs new request; paid / void invoice shows no button; disconnected account shows no button.

**As built.** Stacked on G4-02.
- **Table** `payment_requests` (migration `2026_12_15_000013`): tenant, invoice, payment_account_id, share_id (the link it came from), `provider_purchase_id` (unique), amount_cents, currency, status `created|paid|failed|expired|cancelled|needs_review`, checkout_url, expires_at, paid_at, payment_method, receipt_id, last_payload.
- **`PayNowService`:** `accountFor($invoice)` decides whether Pay now is offered: feature flag + `online_payments` module + an active CHIP account with a stored public key + invoice `posted`/`partial` with a balance + a payer email (the customer's, else the company's, since CHIP needs one). `start()` locks the invoice row, reuses an open purchase for the same amount with ≥ 15 min left, otherwise cancels older open requests (a part payment changed the amount) and creates a new 24 h purchase (DG-5): `client` = payer email + name, one product "Invois/Invoice {number}" at the outstanding amount in cents, `reference` = invoice number, `due` = expiry, `success_callback` = `/webhooks/chip/{account uuid}`, `success_redirect` / `failure_redirect` / `cancel_redirect` back to `/d/{token}?payment=return|failed`. ⚠ `due` and `cancel_redirect` to confirm in the sandbox.
- **Public page:** `POST /d/{token}/pay` (CSRF, `throttle:60,1` per IP plus the named limiter `document-pay`, 10/min per link) → `Inertia::location(checkout_url)`; CHIP errors come back as `?payment=error`, an invoice that can no longer be paid online as `?payment=unavailable`. `SharedInvoice.tsx`: **Pay now** button above the bank details ("Or pay by bank transfer"), and a status line: `paid` only when a request is `paid` (set by the webhook, G4-04), `confirming` after `?payment=return` with a 3 s poll for about 2 minutes then a "taking longer, don't pay again" note, `failed`, `error`, `unavailable`. Labels in `lang/ms|en/share.php`.
- **Disconnect** (G4-01) now cancels the account's open requests. A purchase a customer already has open at CHIP can still be paid there; G4-04 must record such a payment for review rather than drop it.
- **Webhook route** `POST /webhooks/chip/{account uuid}` exists (named `webhooks.chip.tenant`, sent with each purchase) but answers 404 until G4-04 adds the signed handler. Keep `features.online_payments` off until then.
- Tests: `PayNowTest` (8).

### G4-04 — Webhook → receipt

**Changes.**
- Route `POST /webhooks/chip/{account:uuid}` (no auth, CSRF-exempt — add to `bootstrap/app.php` `except`, scoped to `webhooks/chip/*`), `throttle:120,1`.
- `ChipWebhookController`:
  1. Load the account by uuid (bypassing tenant scope); unknown or disabled → 404.
  2. **Verify `X-Signature` against the account's stored public key. Missing key or bad signature → 401. Never skip** (unlike the subscription path).
  3. Re-fetch the purchase with `getPurchase(id)` using the account's key; trust only the fetched data (status, amount, brand_id = account brand_id).
  4. Inside `TenantContext::run($account->tenant)` and `DB::transaction`: lock the `payment_request` by `provider_purchase_id`; already `paid` → 200 (idempotent).
  5. If `status = paid` and amount = request amount: lock the invoice. If outstanding ≥ amount → `ReceiptRecorder::record()` with bank account = clearing account, date = paid date in Asia/Kuala_Lumpur, `payment_method` from the purchase (fpx / duitnow_qr / card / ewallet), `reference` = CHIP purchase id, allocation to the invoice, `source = chip`. Mark request `paid`, link `receipt_id`.
  6. Otherwise (invoice voided, already paid by another means, or outstanding < amount) → request `needs_review`, no receipt, notify the owner (DG-4).
  7. Write a delivery/audit row "Paid online via FPX — RM …".
- After commit: email the customer a payment confirmation (receipt PDF) and notify the company (in-app + email, setting).
- Always respond 200 after a valid, processed callback so CHIP stops retrying; 5xx only on genuine temporary errors.
- Display labels for `fpx`, `duitnow_qr`, `card`, `ewallet` on the receipt list, receipt page and receipt PDF (today they would show as "Fpx"), plus a "Recorded automatically from CHIP" note when `source = chip` (moved here from G0-02).

**Tests.** Valid callback creates exactly one receipt and journal (Dr CHIP clearing, Cr AR); invoice becomes `paid`; replayed callback → no second receipt; bad signature → 401 and nothing written; amount mismatch → `needs_review`; invoice voided meanwhile → `needs_review`; callback for account A's uuid with account B's purchase (brand mismatch) → rejected; works with the queue and no auth user.

**As built.** Stacked on G4-03.
- **Route** `POST /webhooks/chip/{account uuid}` → `ChipWebhookController` (no auth, `throttle:120,1`, CSRF-exempt via `webhooks/chip/*` in `bootstrap/app.php`). Unknown uuid or inactive company → 404. No stored public key, missing or bad `X-Signature` → 401 (never skipped). Purchase re-fetched with the account's key; another brand → 403. CHIP unreachable or 5xx → 503 so CHIP retries; a purchase CHIP doesn't know → 200. Database error → 503.
- **Deviation from step 1:** a **disconnected** account is still processed (signature still required): a customer may pay on a checkout opened before the disconnect, and DG-4 says that money goes to review, not into a 404.
- **`PurchasePaidHandler`** (shared with the G4-05 sweeper): only CHIP's `status = paid` counts. Locks the `payment_request` (by purchase id + account); `paid` or `needs_review` already → `already_handled` (no second receipt, no second notification). A receipt is recorded only when the request is still `created`, amount (cents) and currency match, the invoice is still `posted`/`partial` and owes at least the amount, and the clearing account is active. Then `ReceiptRecorder` (inside a savepoint): clearing bank account, date = CHIP's `paid_on` in Asia/Kuala_Lumpur, method mapped from CHIP (`fpx`, `duitnow_qr`, `card`, `ewallet`, else `online`), reference = purchase id, `source = chip`, allocated to the invoice. Request → `paid` with `receipt_id`; a `document_deliveries` row (`channel = chip`, `purpose = payment`) for the §10 audit trail.
- **DG-4 holds** (`needs_review` + `review_reason`): `amount_mismatch`, `currency_mismatch`, `invoice_not_open` (voided), `invoice_paid_meanwhile`, `no_clearing_account`, `receipt_failed` (e.g. a GL account missing; the request is held instead of CHIP retrying forever), `request_cancelled` / `request_expired` / `request_failed`. No receipt is ever made for these.
- **Notifications (after commit, queued):** owners (role `owner`, active) get `OnlinePaymentReceivedNotification` or `OnlinePaymentNeedsReviewNotification` (reason, CHIP purchase id, link to the invoice) by email; the app has no in-app notification store yet. The customer gets `OnlinePaymentReceiptMail` with the receipt PDF, only at their own email (not when the company email stood in as payer).
- **Display:** `App\Support\PaymentMethods` / `paymentMethodLabel()` (FPX, DuitNow QR, Card, e-Wallet…) on the receipt list, receipt page (plus "Recorded automatically from CHIP") and receipt PDF; the invoice's "Sent to customer" card shows "Paid online via CHIP (FPX): RM … · receipt …".
- ⚠ To confirm in the sandbox (G4-07): `transaction_data.payment_method` and `payment.paid_on` field names. Resolving a `needs_review` payment is manual for now (CHIP dashboard + a manual receipt or refund); a review list comes with G4-05/G4-06.
- Tests: `ChipWebhookTest` (9), with the books-balance check.

### G4-05 — Missed-webhook sweeper, expiry and notifications

**Changes.**
- Command `payments:sync-chip` every 10 minutes (scheduler): for `created` requests older than 15 minutes and younger than 3 days, `getPurchase()`; if paid → same handler as the webhook (shared `PurchasePaidHandler`). Past `expires_at` → `expired`.
- Admin dashboard: count of `needs_review` across tenants, last webhook received time.

**Tests.** Sweeper records a paid purchase whose webhook never arrived; doesn't double-record when the webhook arrives later.

**As built.** Stacked on G4-04.
- **`payments:sync-chip`** (`--dry-run`), scheduled every 10 minutes (`onOneServer`, `withoutOverlapping`). For each `created` request 15 min – 3 days old it re-fetches the purchase with the company's own key (another brand is skipped): `paid` → `PurchasePaidHandler` (same lock and idempotency as the webhook, so a late or earlier webhook never makes a second receipt); `expired` → expired; `cancelled` → cancelled; `error` → failed; anything else → expired once our 24 h expiry has passed. Older `created` requests past expiry are expired without calling CHIP. Status changes only move a request out of `created`, never overwrite what the webhook did. CHIP errors are counted and retried next run. Disconnected accounts are still checked (DG-4).
- **Notifications** need nothing new: payments the sweeper records or holds go through the same handler, which emails the owners and the customer (G4-04).
- **Admin dashboard** card "Online payments (CHIP)" (shown when the flag is on, a company is connected or something is held): payments held for review across all companies (red when > 0), connected companies, open purchases, last verified CHIP callback, last sweep (`App\Support\OnlinePaymentsHealth`, cache keys `chip:last_webhook_at`, `chip:last_sweep_at`).
- Tests: `SyncChipPaymentsTest` (5).

### G4-06 — Pay now on documents and in the app

**Changes.**
- Invoice PDF: line "Pay online: {short link}" (the share link) in Payment Details. QR choice per DG-8.
- Invoice Show page: "Online payments" card (requests, status, method, receipt link) and a "Needs review" banner with actions: create receipt anyway (allocate up to the balance, rest as unallocated), or mark refunded outside Buku Kira.
- Reminders, statements and demand letters automatically include Pay now through the share link.

**As built.** Stacked on G4-05. **Product decision 2026-12-14: for now each company uploads its own bank QR image instead of G1-01's decode/validate pipeline** (G1-01/G1-02 stay open for later; DG-7's "store the payload" is not used yet).
- **Bank QR per bank account** (migration `2026_12_15_000015`: `bank_accounts.payment_qr_path`, `payment_qr_label`): upload / replace / remove on the bank account's edit page (`POST|DELETE accounting/bank-accounts/{id}/qr`, `accounting.edit`; PNG/JPG, ≤ 2 MB, 150–4000 px). Stored on the `public` disk under `payment-qr/{tenant}/` with a random name (it is printed on invoices anyway); the old file is deleted on replace/remove. Printed as uploaded, not decoded: the edit page asks the user to check it scans to their account.
- **Invoice PDF** (`pdf/partials/payment-details`): each "Print on invoices" account shows its QR (embedded as a data URI, ~30 mm) with "Scan & enter RM {outstanding}, reference {invoice no.}" (BM/EN) while the invoice has a balance; nothing on paid invoices. When Pay now is offered (`PayNowService::accountFor`), a "Bayar dalam talian / Pay online (FPX, DuitNow, card): {link}" line: the public link's own URL on `/d/{token}/pdf`, the emailed link in `InvoiceMail`, and a fresh link on the signed-in download (only for users with `sales.create`, since a link token can't be recovered later). `InvoicePdf` now has `html()` for tests.
- **G1-02 interim rule applied:** the old invoice QR (a JSON blob until the e-invoice is valid) is printed only for a valid e-invoice, labelled "e-Invoice validation (LHDN)". **When E2-07 merges**, keep this rule in `InvoicePdf::viewData()`.
- **Public page:** the account's QR with the same caption and a "Save QR image" link (`lang/*/share.php`).
- **Invoice page:** "Online payments" card (`OnlinePaymentsCard.tsx`): each CHIP request with status, amount (what CHIP received), method, receipt link, who resolved it. A held payment (DG-4) shows a red banner with the reason and, for `sales.approve`, **Record receipt anyway** (the amount CHIP received, to the clearing account, allocated to this invoice up to its balance, the rest left unallocated as customer credit; source `chip`; delivery-log row) or **Mark refunded** (note required, no receipt). Migration `2026_12_15_000016` adds `resolution`, `resolution_note`, `resolved_by`, `resolved_at`; new request status `refunded`.
- Reminders, statements and demand letters point at the public link, which now carries Pay now and the bank QR: nothing extra needed.
- Tests: `BankQrAndOnlinePaymentsTest` (8); `InvoicePdfPaymentDetailsTest` unchanged and green.

### G4-07 — Sandbox run, pilot and manual

- Run all G4 tests against CHIP sandbox with a real test brand: FPX success, FPX failure, card success, DuitNow QR, cancelled, callback replay.
- Enable for 2–3 pilot tenants with `features.online_payments` + per-tenant module; watch `needs_review` and sweeper catches for two weeks.
- User manual (BM/EN) page: "Terima bayaran dalam talian dengan CHIP": sign up with CHIP, find Brand ID and key, settlement and fees (§11), what happens when a customer pays.

---

## 9. Decisions needed from the product owner

| ID | Decision | Options | Recommendation | Blocks |
|---|---|---|---|---|
| **DG-0** | Tell tenants about the placeholder bank account on past PDFs? | Silent fix vs release note vs direct email | **Email all tenants who downloaded or emailed invoice PDFs**: "PDFs before 13 Dec showed a sample bank account; please check none of your customers paid into it." | G0-01 release |
| **DG-1** 🔒 | Pay now money flow | (a) each company's own CHIP account; (b) Buku Kira collects for all companies and pays them out | ✅ **Accepted 2026-12-14: (a).** (b) means holding customer money for others, with licensing, KYC and payout liability (⚠ BNM e-money / payment facilitator rules not checked). (a) needs only a CHIP merchant account per company. | G4 |
| **DG-2** 🔒 | What amount the Pay now link charges | Full outstanding only; customer chooses an amount; statement "pay all" | ✅ **Accepted 2026-12-14: full outstanding of one invoice.** A statement Pay now creates one purchase for the total and allocates oldest-first (v2). | G4-03 |
| **DG-3** | Fees and settlement | Record receipt gross to a clearing account and fees at payout; or net | **Gross to "CHIP Clearing"**; the clerk records the payout transfer and the fee expense when CHIP settles (bank reconciliation already exists). No surcharge passed to customers (⚠ check card-scheme / BNM surcharge rules if a tenant asks). | G4-01, G4-04 |
| **DG-4** 🔒 | Overpayment / paid twice / invoice voided after payment | Auto receipt with unallocated balance; or hold for review | ✅ **Accepted 2026-12-14: hold as `needs_review`, notify owner.** Never create money silently. | G4-04 |
| **DG-5** 🔒 | Share link lifetime | 7 / 30 / 90 days / until paid | ✅ **Accepted 2026-12-13.** **30 days default**, tenant setting 7–90; links stay viewable (read-only, "Paid") after payment; revoked on void. CHIP purchase expiry 24 h, recreated on next click. | G0-04, G4-03 |
| **DG-6** | What the public page shows | Invoice only; also customer's other open invoices | ✅ **Accepted 2026-12-13.** **This invoice only.** Statements get their own link. Avoids exposing a customer's whole account to anyone who sees a forwarded link. | G0-04 |
| **DG-7** | How the DuitNow QR is stored | Decoded payload re-rendered; or original image | **Payload**, validated; original kept for support. | G1-01 |
| **DG-8** | Which QR on a PDF when both DuitNow and CHIP are set up | DuitNow static QR; QR to the Pay now page; both | ✅ **Decided 2026-12-14 (for now): the company uploads its own bank QR image (per bank account); the PDF prints that QR and, when CHIP is connected, a "Pay online: {link}" text line, not a second QR.** Never two payment QRs on one page. The original recommendation (QR to the Pay now page) can come later. | G4-06 |
| **DG-9** | WhatsApp automation | wa.me click-to-chat only; WhatsApp Business Cloud API | **wa.me only in this plan.** Revisit the Cloud API after measuring how many reminder tasks go unsent. | G2-03 |
| **DG-10** 🔒 | Letter of Demand wording | Write ourselves; have a lawyer review the BM and EN templates | **Lawyer review before release** (one-off fee). Default deadline 14 days. Interest clause only when the tenant enters a contractual rate. ✅ **2026-12-14: the feature ships switched OFF (site module `demand_letters`, Admin → Modules); the super admin turns it on after the review.** | G3-03 |
| **DG-11** | Plan gating | All plans; paid plans only | Bank details fix, DuitNow QR, WhatsApp button, statements: **all plans** (they make the product sticky). Pay now, demand letters, bulk statements, WhatsApp reminder queue: **paid plans**. | G2-03, G3-03, G4-01 |
| **DG-12** | Default reminder schedule | Today's 7/14/30 overdue; add before-due | **−3, 0, +7, +14, +30** days; tenants can edit. | G2-02 |

🔒 = blocking for the task named.

---

## 10. Security and privacy checklist

- **Public tokens:** 256-bit random, only the hash stored, constant-time lookup, same 404 for every failure, expiry + revocation, noindex, no-referrer, no-store, rate-limited, tenant from the share row only.
- **Public page content:** only what's on the PDF. No customer id, no other invoices, no internal notes.
- **Webhook:** signature mandatory with the tenant's own key, purchase re-fetched, brand id checked, idempotent by purchase id under a row lock, amount checked, no receipt on any mismatch. CSRF exemption limited to `webhooks/chip/*`.
- **Secrets:** CHIP API key `encrypted` cast, `$hidden`, never in Inertia props or logs; only the owner can set it. Rotation: replacing the key re-runs Test connection and refetches the public key.
- **PDPA:** WhatsApp messages carry a link, not the PDF or the customer's account details. Reminder channel can be set to `none` per customer. Delivery logs keep recipient numbers/emails for the same retention as invoices.
- **Audit:** every send, link view, online payment and demand letter writes a `document_deliveries` row; receipts from CHIP carry `source = chip` and the purchase id.

---

## 11. Out of scope / later

| Item | Why later |
|---|---|
| WhatsApp Business Cloud API (automatic WhatsApp reminders) | Meta verification, template approval and per-message cost per tenant. Decide after G2-03 usage data (DG-9). |
| Dynamic DuitNow QR with the amount embedded, auto-matched to the invoice | Needs an acquirer (or CHIP's DuitNow method, which G4 already covers). |
| Matching static-QR / bank-transfer payments to invoices from bank statements | Builds on bank reconciliation; separate design. |
| CHIP settlement import and automatic fee entries | Manual via bank reconciliation in v1 (DG-3). |
| Other gateways (Billplz, ToyyibPay, Stripe) | `ChipClient` shape keeps the door open; add on demand. |
| Partial payments and "pay statement" through CHIP | DG-2, v2. |
| Customer portal (login, all invoices, history) | Share links cover the need for now. |
| Credit reporting (CTOS / CCRIS) after a demand letter | Commercial agreements and legal review needed. |
| Recurring invoices / auto-charge | Separate feature. |

---

## 12. Risks

| Risk | Mitigation |
|---|---|
| A forwarded share link exposes an invoice to a third party | Invoice-only scope (DG-6), expiry, revoke button, view log on the invoice page. |
| Tenants paste the wrong CHIP key or a sandbox key in production | Test connection must pass; sandbox badge shown on the public page and in settings. |
| Missed or delayed CHIP callbacks leave invoices open after payment | Sweeper every 10 minutes (G4-05); "confirming payment" state on the public page. |
| Customer pays by DuitNow static QR *and* Pay now | Second payment → `needs_review` (DG-4); refund handled by the tenant. |
| Letter of Demand wording causes legal trouble for a tenant | Lawyer-reviewed templates (DG-10), on-screen disclaimer, no claims about small claims eligibility or interest unless configured. |
| WhatsApp reminder tasks pile up unsent | Dashboard count, daily owner email, 7-day expiry; measure before investing in the Cloud API. |
| DuitNow branding misuse | Use PayNet's official assets and guidelines [S4]; check brand-use terms before adding the logo. |
| PDF layout clash with E2-07 (LHDN QR) | Separate labelled blocks; whichever lands second rebases (§3). |

---

## Appendix A — Test catalogue

| Area | Test files (new unless noted) |
|---|---|
| G0-01 | `InvoicePdfPaymentDetailsTest` |
| G0-02 | `ReceiptRecorderTest`, existing receipt tests unchanged |
| G0-03 | `DocumentLocaleTest`, key checker in CI |
| G0-04 | `DocumentShareTest` (valid / expired / revoked / void / cross-tenant / headers / throttle) |
| G0-05 | `InvoiceSendTest` |
| G1 | `DuitNowQrTest` (decode, CRC, static vs dynamic, round trip) |
| G2 | `WhatsAppLinkTest`, `PaymentRemindersV2Test`, `ReminderTasksTest` |
| G3 | `CustomerLedgerTest` (as-of scenarios + invariant), `ARAgingExportTest`, `CustomerStatementTest`, `DemandLetterTest` |
| G4 | `ChipClientTest`, `TenantPaymentAccountTest`, `PaymentRequestTest`, `ChipTenantWebhookTest` (happy path, replay, bad signature, amount mismatch, voided invoice, brand mismatch), `ChipSyncCommandTest`, existing `ChipWebhookSignatureTest` |

All on MySQL (`accountpro_testing`), CHIP via `Http::fake`. G4-07 repeats the webhook scenarios against the CHIP sandbox by hand.

---

## Appendix B — Sources

All retrieved 13 Dec 2026.

- **[S1]** CHIP Collect — webhook signatures and authentication: https://docs.chip-in.asia/chip-collect/overview/webhook-signatures, https://docs.chip-in.asia/chip-collect/overview/authentication
- **[S2]** PayNet — DuitNow QR guidelines (Aug 2025): https://paynet.my/attachments/duitnow-qr/DNQR_Guidelines_0825.pdf
- **[S3]** PayNet developer docs — merchant-presented mode QR data objects: https://docs.developer.paynet.my/docs/duitNow-QR/integration/QR-generation-specification/merchant-presented-mode/qr-data-object ; static vs dynamic QR described in bank merchant terms, e.g. https://www.maybank2u.com.my/iwov-resources/pdf/personal/digital_banking/QRMerchant_TnC.pdf
- **[S4]** PayNet — DuitNow QR knowledge base (branding): https://knowledgebase.paynet.my/hc/en-us/sections/49579295194137-DuitNow-QR
- **[S5]** WhatsApp click-to-chat (`wa.me`) — WhatsApp Help Center "How to use click to chat" (⚠ not re-read for this plan; behaviour is long-standing).
- **[S6]** Small claims procedure (Order 93 Rules of Court 2012), RM5,000 limit — https://mahwengkwai.com/small-claims-procedure-disputes-below-rm5000/ , https://www.lowpartners.com/most-frequently-asked-questions-for-small-claims-procedure-in-malaysia
- **[S7]** Debt recovery and letters of demand in Malaysia — https://dnh.com.my/frequently-asked-questions-on-debt-recovery-in-malaysia/ , https://dnh.com.my/practical-guide-to-small-claims-action/
