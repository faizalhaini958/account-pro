# Buku Kira: shared hosting update (8 December 2026)

This package contains the current Laravel application, production PHP dependencies, and built frontend assets. It covers the Cash Transactions wording and receipt link, invoice receipt posting, and Expenses in Profit & Loss. It does not contain `.env`, database data, or uploaded files.

## Files

- `app-files.zip`: extract over the existing private Laravel application directory (for example `/home/USER/bukukira-app`). It includes `vendor` and application source.
- `public-files.zip`: extract over the existing subdomain document root (for example `/home/USER/public_html/SUBDOMAIN`). It includes the Vite build, `.htaccess`, and an `index.php` that expects the private application at `dirname(__DIR__, 2).'/bukukira-app'`.
- `.env.template`: reference only. Keep the server's existing `.env` and `APP_KEY`.
- `SHA256SUMS.txt`: checksums for both ZIP files.

## Update an existing installation

1. Back up the existing application files, document root, database, and `storage/app` uploads. Record the current `APP_KEY` and do not replace the live `.env`.
2. Verify that the server directory layout matches the packaged `public-files.zip/index.php`. If it differs, adjust `$appBasePath` in that file before upload.
3. Extract `app-files.zip` into the private application directory and `public-files.zip` into the subdomain document root. Preserve the server's `.env`, `storage/app`, `storage/logs`, and other user data. Do not use a deployment method that deletes files absent from the ZIP.
4. From the private application directory, run `php artisan optimize:clear`, then `php artisan config:cache` and `php artisan view:cache`. Check `php artisan migrate:status`; review any pending migrations against the database backup before applying them. This package does not execute migrations.
5. Check that the PHP user can write to `storage` and `bootstrap/cache`. The new Cash Transactions receipt route reads `storage/app/public/cash-transactions/` directly, so existing receipt files must remain there. Other site assets may still require the existing document-root `storage` symlink.
6. Verify: a saved cash sale shows **Awaiting confirmation**, confirming it updates the totals, its receipt opens, an invoice payment records without a 500, and a posted Expense appears in Profit & Loss for its date. Check `storage/logs/laravel.log` if a step fails.

The Profit & Loss fix includes posted Expenses without a linked journal entry in that report. It does not create historical journal entries or update the balance sheet for those legacy records.
