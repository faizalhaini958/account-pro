# Product Requirements Document

Product: Buku Kira
Document owner: Product and Engineering
Document status: Current-state PRD generated from codebase scan
Last updated: 2026-05-07
Primary repository: `/Users/faizalhainifadzil/Development/account-pro`

## 1. Executive Summary

Buku Kira is a multi-tenant accounting and business management web application for Malaysian small and medium businesses. The product combines core accounting, sales, purchases, inventory, fixed assets, reports, audit logs, subscription billing, payment gateway administration, and Malaysian e-Invoice readiness in one Laravel and Inertia React application.

The current application already contains substantial implemented product surface:

- Public landing, pricing, registration, login, email verification, password reset, terms, privacy, and about pages.
- Multi-company tenant management with company switching.
- Tenant-scoped role-based access control.
- Sales workflows for quotations, invoices, receipts, credit notes, delivery orders, cash transactions, PDFs, QR codes, and signatures.
- Purchase workflows for suppliers, purchase invoices, expenses, supplier payments, and expense categories.
- Accounting workflows for chart of accounts, journal entries, general ledger, cashbook, bank accounts, bank statements, and reconciliation.
- Inventory product/catalog management, categories, stock movements, FIFO stock costing, and inventory valuation.
- Fixed asset register, categories, locations, depreciation, maintenance, disposal, and asset statistics.
- Financial reports, operational reports, PDF exports, SST reporting, AR/AP aging, audit trail, and stock reports.
- LHDN/MyInvois e-Invoice preparation, queue-based submission, status checking, cancellation, and tenant e-Invoice settings.
- Subscription plans, free/paid tiers, 14-day trial logic, subscription limits, checkout, CHIP payment integration, Kipple Pay placeholder, and super-admin subscription controls.
- Email notification templates and observers for authentication, subscription lifecycle, invoices, and e-Invoice events.

This PRD documents the intended product behavior based on the actual application structure, not a generic accounting SaaS template. Where the code indicates partial implementation or placeholders, this document calls that out as a product gap or open decision.

## 2. Product Identity

The codebase uses `Buku Kira` as the canonical customer-facing brand:

- Application text, emails, PDFs, metadata, documentation, and legal pages should use `Buku Kira`.
- Package identifiers use `buku-kira` where a lowercase, hyphenated name is required.

Product requirement: keep the `Buku Kira` brand consistent across all customer-facing surfaces.

## 3. Target Users

### 3.1 Business Owner

The owner needs a simple way to manage company finances, invoices, customers, suppliers, payments, subscriptions, users, and compliance settings. The owner is expected to have full tenant access.

### 3.2 Accountant

The accountant manages bookkeeping accuracy, posting, chart of accounts, journal entries, financial statements, tax/SST outputs, bank reconciliation, audit trail, and reporting.

### 3.3 Sales Clerk

The sales clerk creates and updates customers, quotations, invoices, receipts, credit notes, delivery orders, and cash transactions within permission limits.

### 3.4 Purchase Clerk

The purchase clerk manages suppliers, purchase invoices, supplier payments, expense categories, and expenses.

### 3.5 Viewer

The viewer needs read-only access to relevant accounting, sales, purchase, inventory, and report information.

### 3.6 Super Admin

The super admin manages platform-wide users, subscriptions, payment gateways, SMTP settings, email templates, plans, transactions, and customer support actions such as banning, unbanning, impersonation, and subscription assignment.

## 4. Product Goals

- Provide a Malaysian SME accounting platform that is easy to adopt and suitable for daily bookkeeping.
- Support multi-company accounting from one user account.
- Keep tenant data isolated and permission controlled.
- Enable complete sales-to-ledger and purchase-to-ledger workflows.
- Generate business documents and reports in web and PDF formats.
- Support Malaysian e-Invoice configuration and MyInvois submission workflows.
- Offer subscription tiers that control company count, users per company, and monthly invoice limits.
- Provide admin-level operational controls for SaaS billing, users, payment gateways, SMTP, and templates.

## 5. Non-Goals For Current Scope

- Full banking feed integrations are not in current scope.
- Production-grade Kipple Pay integration is not complete.
- Production-grade MyInvois API integration is currently represented by a mock gateway service.
- Mobile native applications are not present in the current codebase.
- A public REST API for customers or third-party integrations is not currently exposed.
- Advanced approval workflows are seeded as permissions but not consistently implemented across every module.

## 6. Success Metrics

- Activation: percentage of registered users who create or complete the first company profile.
- Time to first invoice: median time from registration to first saved sales invoice.
- Posting reliability: percentage of posted transactions that produce balanced journal entries.
- Compliance readiness: percentage of active tenants with completed e-Invoice configuration fields.
- Subscription conversion: trial-to-paid conversion rate after the 14-day trial.
- Retention: active companies with at least one invoice, expense, or journal entry in the last 30 days.
- Support load: number of billing, e-Invoice, and permission-related support tickets per active tenant.
- Data integrity: count of tenant-scope leakage defects and unbalanced journal defects.

## 7. Core User Journeys

### 7.1 Registration And Company Setup

1. Visitor reviews landing page pricing.
2. Visitor selects a subscription plan and billing cycle.
3. User registers with name, email, password, optional company name, plan code, and billing cycle.
4. System creates the user, subscription, default company, owner role attachment, and current tenant.
5. For paid plans, system starts a 14-day trial and sends trial notification.
6. User lands on the dashboard.

Acceptance criteria:

- Registration must require a valid subscription plan and billing cycle.
- A new user must always receive an active current tenant.
- The user must be attached to the tenant with an owner/admin role.
- Paid-plan users must receive a trial end date.
- Free-plan users must have a non-expiring active subscription.

### 7.2 Multi-Company Operation

1. User views all companies they can access.
2. User creates additional companies if subscription limits allow.
3. User switches current company.
4. System updates the current tenant and reloads tenant-scoped navigation, permissions, and data.

Acceptance criteria:

- Users cannot access a company unless attached to it.
- Users cannot delete the currently active company.
- Users cannot delete their only company.
- Subscription limits must block company creation when exceeded.
- Tenant context must be set automatically on authenticated web requests.

### 7.3 Sales Invoice Lifecycle

1. User creates invoice with customer, dates, line items, tax percentage, notes, and optional signature/QR setting.
2. System calculates subtotal, tax amount, total, and outstanding amount.
3. Draft invoice can be edited or deleted.
4. Authorized user posts invoice.
5. Posting creates balanced journal entries and updates inventory for tracked products.
6. User can view, download PDF, add/remove signature, prepare e-Invoice, record payment, or void the invoice.

Acceptance criteria:

- Invoice must contain at least one line item.
- Due date must be on or after invoice date.
- Only draft invoices can be edited or deleted.
- Only draft invoices can be posted.
- Posted invoices can be voided only by users with approval permission.
- Posting must create balanced debit and credit journal lines.
- Product stock must reduce when tracked inventory items are posted.
- Voiding must reverse the posted journal entry and restore inventory movement where applicable.

### 7.4 Purchase Invoice Lifecycle

1. User creates supplier and purchase invoice.
2. User records line items and posting information.
3. Authorized user posts purchase invoice.
4. System records inventory stock-in for product lines and updates accounting data.
5. User records supplier payments and monitors AP aging.

Acceptance criteria:

- Purchase invoices must be tenant-scoped.
- Posted purchase invoices must update relevant inventory balances.
- Void behavior must prevent inconsistent stock and accounting balances.
- Supplier payments must allocate against outstanding invoices.

### 7.5 e-Invoice Workflow

1. Tenant configures e-Invoice settings such as TIN, BRN, SST registration, sandbox mode, classification, client ID, and client secret.
2. User prepares e-Invoice from a sales invoice.
3. System generates LHDN-style invoice payload and validates required supplier/customer identifiers.
4. System creates or updates e-Invoice document status.
5. User submits one document or batch submits multiple prepared documents.
6. Queue job submits document through gateway service.
7. User checks status and may cancel submitted/validated documents with reason.

Acceptance criteria:

- Only prepared documents can be submitted.
- Submitted, validated, rejected, and cancelled documents must not be resubmitted.
- Cancellation must require a reason.
- MyInvois credentials must be masked in settings UI after saving.
- e-Invoice status changes should trigger user-facing notifications.

Current product gap:

- `MyInvoisGatewayService` is a mock implementation. A production milestone must replace simulated UUID/status behavior with real LHDN MyInvois OAuth, submission, polling, cancellation, error mapping, and retry handling.

### 7.6 Subscription And Payment Flow

1. User selects or changes plan.
2. Checkout shows selected plan, current subscription, active payment gateways, amount, and billing cycle.
3. User selects gateway.
4. System creates gateway payment and a local pending transaction.
5. Gateway redirects user externally.
6. Callback updates subscription/payment state.

Acceptance criteria:

- Gateway must be active before shown to user.
- Payment amount must match selected plan and billing cycle.
- Local transaction must store gateway code, transaction ID, amount, currency, status, and metadata.
- CHIP configuration must require brand ID and API key.
- Payment callbacks must verify transaction authenticity.

Current product gap:

- CHIP has implementation details, but webhook signature verification remains TODO.
- Kipple Pay is a placeholder returning simulated behavior.

## 8. Functional Requirements By Module

### 8.1 Public Website

Requirements:

- Show product positioning for Malaysian business accounting.
- Show feature highlights: invoicing, compliance, tracking, analytics, payment, and multi-company support.
- Show active subscription plans with monthly/yearly pricing.
- Allow pricing toggle.
- Link to login, registration, privacy, terms, and about pages.
- Support light/dark theme and language switcher.

Observed implementation sources:

- `routes/web.php`
- `resources/js/Pages/Home.tsx`
- `resources/js/Pages/Landing.tsx`
- `resources/js/Pages/About.tsx`
- `resources/js/Pages/PrivacyPolicy.tsx`
- `resources/js/Pages/TermsOfUse.tsx`

### 8.2 Authentication

Requirements:

- Registration must create a user, subscription, default company, owner role assignment, current tenant, and trial notification where applicable.
- Login must reject inactive, banned, and pending users.
- Email verification must be required.
- Password reset must use branded notification templates.
- Profile page must allow user profile and password updates.

Observed implementation sources:

- `routes/auth.php`
- `app/Http/Controllers/Auth/*`
- `app/Http/Middleware/CheckUserStatus.php`
- `app/Models/User.php`
- `resources/js/Pages/Auth/*`
- `resources/views/emails/auth/*`

### 8.3 Dashboard

Requirements:

- Display sales today, receivables, payables, low stock count, seven-day sales trend, and recent invoices.
- Use tenant-scoped data.
- Provide navigation into business modules through the sidebar.

Observed implementation sources:

- `app/Http/Controllers/DashboardController.php`
- `resources/js/Pages/Dashboard.tsx`
- `resources/js/Components/AppSidebar.tsx`

### 8.4 Company And Tenant Management

Requirements:

- Users may belong to multiple companies.
- A current company must drive tenant-scoped data access.
- Users may create companies according to plan limits.
- Company profile must include name, address, SSM/SST fields, currency, timezone, financial year start, logo, signature, and GL settings.
- Company switching must update the authenticated user's current tenant.

Observed implementation sources:

- `app/Models/Tenant.php`
- `app/Http/Controllers/System/TenantController.php`
- `app/Http/Controllers/System/TenantSwitchController.php`
- `app/Http/Middleware/CheckTenant.php`
- `app/Services/TenantContext.php`
- `resources/js/Pages/System/Companies/*`

### 8.5 Role-Based Access Control

Requirements:

- Tenant members must have tenant-specific roles.
- Permissions must be cached per user and current tenant.
- Super admins bypass permission checks.
- Owner/admin roles should receive broad access.
- Accountant, sales clerk, purchase clerk, and viewer roles should receive limited access based on business duties.

Observed implementation sources:

- `database/seeders/RoleSeeder.php`
- `app/Models/User.php`
- `app/Models/Role.php`
- `app/Models/Permission.php`
- `app/Http/Middleware/CheckPermission.php`
- `resources/js/hooks/use-permissions.tsx`
- `resources/js/types/index.d.ts`

### 8.6 Sales

Requirements:

- Manage customers from sales and master-data areas.
- Manage quotations, quotation items, status transitions, PDF export, conversion to invoice, and signatures.
- Manage delivery orders and PDF export.
- Manage sales invoices with draft, posted, partial, overdue, void, PDF export, signature, QR code, and payment routes.
- Manage receipts and receipt allocations against outstanding customer invoices.
- Manage credit notes and posting.
- Manage cash transactions with receipt upload/removal, posting, and voiding.

Observed implementation sources:

- `app/Http/Controllers/Sales/*`
- `app/Models/Invoice.php`
- `app/Models/InvoiceItem.php`
- `app/Models/Quotation.php`
- `app/Models/Receipt.php`
- `app/Models/CreditNote.php`
- `app/Models/DeliveryOrder.php`
- `app/Models/CashTransaction.php`
- `resources/js/Pages/Sales/*`
- `resources/views/pdf/*`

### 8.7 Purchases

Requirements:

- Manage suppliers.
- Manage purchase invoices, purchase invoice items, posting, voiding, and inventory stock-in.
- Manage expenses and expense categories.
- Manage supplier payments and payment allocations.
- Support AP aging reporting.

Observed implementation sources:

- `app/Http/Controllers/Purchase/*`
- `app/Models/Supplier.php`
- `app/Models/PurchaseInvoice.php`
- `app/Models/PurchaseInvoiceItem.php`
- `app/Models/Expense.php`
- `app/Models/ExpenseCategory.php`
- `app/Models/SupplierPayment.php`
- `resources/js/Pages/Purchase/*`

### 8.8 Accounting

Requirements:

- Maintain tenant-specific chart of accounts.
- Seed default chart of accounts.
- Create journal entries with balanced journal lines.
- Post operational transactions using posting rules.
- Reverse journal entries for void behavior.
- Provide general ledger, cashbook, bank account, statement, and reconciliation views.

Observed implementation sources:

- `app/Http/Controllers/Accounting/*`
- `app/Services/PostingService.php`
- `app/Services/Posting/*`
- `app/Services/BankReconciliationService.php`
- `app/Models/ChartOfAccount.php`
- `app/Models/JournalEntry.php`
- `app/Models/JournalLine.php`
- `app/Models/BankAccount.php`
- `resources/js/Pages/Accounting/*`

### 8.9 Inventory

Requirements:

- Manage products, product categories, units, stock tracking, current stock, reorder levels, sale price, and purchase cost.
- Record stock-in, stock-out, and stock adjustments.
- Use FIFO stock layers for cost of goods sold.
- Recalculate product average cost from remaining stock layers.
- Provide stock movement history and inventory valuation.

Observed implementation sources:

- `app/Services/InventoryService.php`
- `app/Models/Product.php`
- `app/Models/ProductCategory.php`
- `app/Models/StockMovement.php`
- `app/Models/InventoryMovement.php`
- `resources/js/Pages/Master/Products/*`
- `resources/js/Pages/Master/Categories/*`
- `resources/js/Pages/Inventory/Movements/Index.tsx`

### 8.10 Fixed Assets

Requirements:

- Maintain asset register with asset code, name, serial/model/manufacturer, barcode, category, location, purchase data, supplier, warranty, depreciation fields, GL account mappings, assignment, department, notes, status, and disposal data.
- Support active/inactive/disposed/sold/written-off status tracking.
- Support asset categories and locations.
- Calculate and post depreciation.
- Maintain maintenance records.
- Show asset detail with recent depreciation and maintenance history.

Observed implementation sources:

- `app/Http/Controllers/Assets/*`
- `app/Models/Asset.php`
- `app/Models/AssetCategory.php`
- `app/Models/AssetLocation.php`
- `app/Models/AssetDepreciation.php`
- `app/Models/AssetMaintenance.php`
- `resources/js/Pages/Assets/*`

Current product gap:

- Asset disposal controller notes a TODO for disposal journal entries.

### 8.11 Reports

Requirements:

- Provide financial reports: profit and loss, balance sheet, trial balance, general ledger, AR aging, AP aging, inventory valuation, SST summary, and audit trail.
- Provide operational reporting pages for sales, stock, and reporting index.
- Support PDF export where controller support exists.
- Support Excel export where export service support exists.

Observed implementation sources:

- `app/Http/Controllers/ReportController.php`
- `app/Http/Controllers/Reporting/ReportController.php`
- `app/Services/ReportService.php`
- `app/Services/SSTReportService.php`
- `app/Services/PDFService.php`
- `app/Services/ExportService.php`
- `app/Exports/*`
- `resources/js/Pages/Reports/*`
- `resources/js/Pages/Reporting/*`

### 8.12 Audit Logs

Requirements:

- Capture auditable business activities.
- Allow authorized users to filter and view audit logs.
- Allow export by users with audit export permission.
- Show event labels in user-friendly language.

Observed implementation sources:

- `app/Http/Controllers/AuditLogController.php`
- `app/Models/AuditLog.php`
- `app/Services/AuditTrailService.php`
- `resources/js/Pages/AuditLog/*`

### 8.13 Document PDFs, Signatures, And QR Codes

Requirements:

- Generate PDFs for invoices, quotations, delivery orders, receipts, payment vouchers, credit notes, financial reports, and subscription receipts.
- Support company-level stored signature images.
- Support document-level computer-generated and live signatures.
- Support invoice QR code generation.
- Include tenant branding in PDFs where supported.

Observed implementation sources:

- `app/Services/PDFService.php`
- `app/Services/QRCodeService.php`
- `resources/views/pdf/*`
- `docs/SIGNATURE_IMPLEMENTATION.md`
- `docs/SIGNATURE_USAGE.md`

### 8.14 Subscription Billing

Requirements:

- Seed free, basic, professional, and enterprise plans.
- Enforce plan limits for maximum companies, users per company, and invoices per month.
- Provide trial banner and trial-ended modal.
- Allow users to cancel subscriptions.
- Allow super admin to view, cancel, resume, and extend subscriptions.
- Allow super admin to manage subscription plans.

Observed implementation sources:

- `database/seeders/SubscriptionPlanSeeder.php`
- `app/Models/SubscriptionPlan.php`
- `app/Models/UserSubscription.php`
- `app/Services/SubscriptionLimitService.php`
- `app/Http/Controllers/Subscription/*`
- `app/Http/Controllers/Admin/SubscriptionController.php`
- `app/Http/Controllers/Admin/SubscriptionPlanController.php`
- `resources/js/Pages/Subscription/Checkout/Index.tsx`
- `resources/js/Components/TrialBanner.tsx`
- `resources/js/Components/TrialExpiredModal.tsx`

### 8.15 Payment Gateways

Requirements:

- Store payment gateway configuration securely.
- Allow super admin to configure, test, and toggle payment gateways.
- Support CHIP payments with brand ID and API key.
- Support Kipple Pay once production implementation is added.
- Create transaction records for checkout attempts.
- Handle gateway callbacks and update local transaction/subscription state.

Observed implementation sources:

- `app/Services/Payment/*`
- `app/Http/Controllers/Admin/PaymentGatewayController.php`
- `app/Http/Controllers/Subscription/PaymentCallbackController.php`
- `app/Models/PaymentGateway.php`
- `app/Models/Transaction.php`
- `docs/CHIP_PAYMENT_GATEWAY.md`
- `docs/CHIP_CONFIGURATION_FIXED.md`

Current product gaps:

- CHIP webhook signature verification is logged but not fully implemented.
- Kipple Pay gateway is simulated.

### 8.16 Email Templates And Notifications

Requirements:

- Provide branded authentication, subscription, invoice, payment reminder, and e-Invoice email templates.
- Support SMTP administration and test email sending.
- Queue notifications where appropriate.
- Schedule trial reminders and payment reminders.

Observed implementation sources:

- `resources/views/emails/*`
- `app/Notifications/*`
- `app/Mail/*`
- `app/Observers/*`
- `app/Http/Controllers/Admin/SmtpSettingsController.php`
- `app/Http/Controllers/Admin/EmailTemplateController.php`
- `routes/console.php`
- `docs/EMAIL_NOTIFICATIONS.md`
- `docs/EMAIL_TEMPLATE_MANAGEMENT.md`

## 9. Data Model Summary

Primary domain entities observed in migrations and models:

- Users and authentication: `users`, `password_reset_tokens`, `sessions`.
- Multi-tenancy: `tenants`, `tenant_user`.
- RBAC: `roles`, `permissions`, `role_permission`.
- Sales: `customers`, `quotations`, `quotation_items`, `invoices`, `invoice_items`, `receipts`, `receipt_allocations`, `delivery_orders`, `delivery_order_items`, `credit_notes`, `credit_note_items`, `cash_transactions`.
- Purchases: `suppliers`, `purchase_invoices`, `purchase_invoice_items`, `expenses`, `expense_categories`, `supplier_payments`, `supplier_payment_allocations`, `payment_vouchers`.
- Accounting: `chart_of_accounts`, `journal_entries`, `journal_lines`, `bank_accounts`, `bank_statements`, `bank_statement_lines`, `bank_reconciliation_matches`, `document_numbering`.
- Inventory: `products`, `product_categories`, `units`, `stock_movements`, `inventory_movements`.
- Assets: `asset_categories`, `asset_locations`, `assets`, `asset_depreciations`, `asset_maintenances`.
- e-Invoice: `einvoice_documents`, `einvoice_batches`, `einvoice_logs`, `einvoice_submissions`.
- SaaS billing: `subscription_plans`, `user_subscriptions`, `payment_gateways`, `payment_transactions`, `transactions`, `system_settings`.
- Audit and configuration: `audit_logs`, `settings`, `email_templates`, `jobs`, `cache`.

## 10. Architecture And Technology Requirements

### 10.1 Backend

- Laravel 12.
- PHP 8.2+.
- Eloquent models and migrations.
- Inertia Laravel for server-driven React pages.
- Laravel Sanctum dependency present.
- Queue jobs for asynchronous e-Invoice submission.
- DomPDF for PDF generation.
- Maatwebsite Excel for exports.
- Simple QrCode for QR generation.
- Ziggy for route usage in React.

### 10.2 Frontend

- React 18.
- TypeScript.
- Inertia React.
- Vite.
- Tailwind CSS.
- shadcn/Radix style UI primitives.
- Lucide icons.
- i18next/react-i18next language support.
- Recharts for dashboard/reporting visualizations.
- React Signature Canvas for live signature behavior.

### 10.3 Build And Test Commands

- PHP dependencies: `composer install`.
- JavaScript dependencies: `npm install`.
- Frontend build: `npm run build`.
- Frontend dev server: `npm run dev`.
- Full development script: `composer run dev`.
- Laravel tests: `composer test` or `php artisan test`.

## 11. Security, Privacy, And Compliance Requirements

- Do not expose `.env` or secrets in documentation or UI.
- Super admin routes must require `super-admin` middleware.
- Tenant routes must enforce authenticated user access and tenant membership.
- Permission routes must enforce `permission:*` middleware or controller authorization.
- Sensitive payment gateway credentials must be encrypted at rest.
- MyInvois client secrets must be masked in UI after save.
- Banned, inactive, or pending users must be blocked from authenticated use.
- Email verification must be required for users.
- Tenant data must remain isolated through tenant context and model scopes.
- Audit logs must track sensitive operational actions.
- PDF and e-Invoice documents must avoid cross-tenant access.

## 12. Subscription Plan Requirements

Current seeded plans:

| Plan | Monthly | Yearly | Companies | Users/Company | Invoices/Month | Notes |
| --- | ---: | ---: | ---: | ---: | ---: | --- |
| Free | RM 0 | RM 0 | 1 | 1 | 10 | Basic accounting, basic reports |
| Basic | RM 49 | RM 470 | 3 | 3 | 100 | Full accounting features, all reports |
| Professional | RM 99 | RM 950 | 5 | 10 | 500 | e-Invoice, priority support, API access copy |
| Enterprise | RM 249 | RM 2390 | 20 | 50 | Unlimited | Custom integrations, SLA, onboarding |

Product note:

- Basic plan feature copy says "2 companies" while the seeded `max_tenants` is 3. This should be resolved so pricing copy and enforcement match.
- Professional plan feature copy says "API access", but no public API is currently exposed. Either implement API access or remove/qualify the claim.

## 13. Permissions Matrix

Seeded module permissions:

| Module | Actions |
| --- | --- |
| sales | view, create, edit, delete, approve |
| purchases | view, create, edit, delete, approve |
| accounting | view, create, edit, delete, approve |
| inventory | view, create, edit, delete, approve |
| assets | view, create, edit, delete, approve |
| reports | view, create, edit, delete, approve, export |
| settings | view, create, edit, delete, approve |
| users | view, create, edit, delete, approve |
| einvoice | view, submit, cancel |
| audit-log | view, export, delete |

Product note:

- Frontend `Permission` type currently omits some seeded permissions such as `einvoice.*`, `audit-log.delete`, and several `approve` permissions for inventory/settings/users. Align seeders, backend checks, and TypeScript permission unions.

## 14. Quality Requirements

- Tenant isolation tests must pass before release.
- RBAC tests must pass before release.
- Subscription limit tests must pass before release.
- Posting service must reject unbalanced entries.
- Inventory service must pass FIFO cost and valuation tests.
- e-Invoice tests must verify required payload and QR output.
- Auth, registration, profile, and signature feature tests must remain green.
- Build must complete without TypeScript errors.
- PDF exports should be manually checked for layout and correct tenant branding.

## 15. Known Product Gaps And Risks

| Area | Gap / Risk | Impact | Recommendation |
| --- | --- | --- | --- |
| Brand | Product surfaces should consistently use Buku Kira | Customer confusion if old aliases return | Keep application text, emails, PDFs, metadata, documentation, and legal pages aligned |
| MyInvois | Gateway is mock-based | Not production compliant | Implement real OAuth, submission, polling, cancellation, and error handling |
| Kipple Pay | Placeholder behavior | Misleading payment availability | Hide until implemented or mark as coming soon |
| CHIP | Webhook signature verification TODO | Payment integrity risk | Implement signature verification and webhook tests |
| Asset disposal | Disposal journal entry TODO | Accounting mismatch | Add posting rule for disposal proceeds/gain/loss |
| API access | Pricing mentions API access | Overpromising | Either implement API access or remove from plan features |
| Basic plan copy | Copy says 2 companies, limit is 3 | Billing/support confusion | Align seeded copy and limits |
| Permission typing | TS permission union not fully aligned with seeded permissions | UI access mismatch | Generate permissions or update type manually |
| README | Root README is generic Laravel text | Onboarding weakness | Replace with project-specific README |
| Deployment package | Duplicate app files exist in `deployment-package/` | Documentation drift | Define whether package is generated artifact or maintained source |

## 16. Release Readiness Checklist

Before production release:

- Resolve product brand name.
- Replace root README with project-specific setup and product overview.
- Validate all subscription plan copy against enforcement values.
- Complete payment callback and webhook handling for enabled gateways.
- Complete MyInvois production integration.
- Confirm tenant scope on every model used by user-facing modules.
- Verify all module permissions are enforced consistently in routes, controllers, and UI.
- Run PHP unit/feature test suite.
- Run TypeScript build.
- Verify PDF output for invoices, quotations, receipts, delivery orders, credit notes, and reports.
- Confirm SMTP settings and email template previews work.
- Add backup, retention, and audit policy documentation.

## 17. Future Roadmap Candidates

### Near Term

- Project-specific README.
- Brand unification.
- Production MyInvois integration.
- Payment webhook hardening.
- Permission type alignment.
- Asset disposal posting.
- Dashboard filters by date period.
- Better invoice numbering through `NumberingService` across all sales documents.

### Medium Term

- Bank statement import and real reconciliation match persistence.
- Customer and supplier statements.
- Recurring invoices and recurring expenses.
- Email invoice sending from invoice UI.
- Product search/autocomplete for large catalogs.
- Approval workflow for invoices, expenses, purchase invoices, and journal entries.
- User invitation emails for tenant users.
- API access for Professional and Enterprise plans.

### Long Term

- Mobile responsive workflow audit and dedicated mobile UX refinements.
- Public API and webhook platform.
- Accounting close period / lock date.
- Multi-currency accounting.
- Bank feed integrations.
- Advanced analytics and cash-flow forecasting.
- Custom role builder.
- Enterprise onboarding and SLA reporting.

## 18. Source Files Reviewed

This PRD was created from a codebase scan of:

- `routes/web.php`
- `routes/auth.php`
- `routes/console.php`
- `composer.json`
- `package.json`
- `app/Http/Controllers/**`
- `app/Models/**`
- `app/Services/**`
- `app/Http/Middleware/**`
- `app/Jobs/**`
- `database/migrations/**`
- `database/seeders/**`
- `resources/js/Pages/**`
- `resources/js/Components/**`
- `resources/js/Layouts/**`
- `resources/views/pdf/**`
- `resources/views/emails/**`
- `tests/**`
- Existing documentation in `docs/`
