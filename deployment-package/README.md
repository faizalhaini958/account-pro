# Buku Kira shared hosting package

This package contains the current Laravel code, production PHP dependencies, and built frontend assets. It has **no SQL dump, `.env`, APP_KEY, database credentials, or local uploaded files**.

## Upload

1. On a host with PHP 8.2+ and the required Composer extensions, create `/home/USER/bukukira-app` outside the web root. Extract `app-files.zip` there.
2. Set the subdomain document root to `/home/USER/public_html/SUBDOMAIN`. Extract `public-files.zip` there, including the hidden `.htaccess` file.
3. Check `index.php` in the document root. Its `$appBasePath` assumes the two directories above. Adjust that one line if the app directory has a different name or location.
4. Copy `.env.template` to `/home/USER/bukukira-app/.env`. Fill in the actual domain and MySQL credentials. Set `APP_KEY` to the **existing key** when moving an existing installation, so encrypted data and sessions remain usable. For a new installation, run `php artisan key:generate` once. Keep `.env` private.
5. Import your own SQL backup into the chosen MySQL database. Check `php artisan migrate:status` and review any pending migrations against your backup before running `php artisan migrate --force`. Do not run seeders on an imported database.
6. Give the PHP account write access to `bukukira-app/storage` and `bukukira-app/bootstrap/cache`. From `bukukira-app`, run `php artisan optimize:clear`, then `php artisan config:cache` and `php artisan view:cache`.
7. Create both `/home/USER/public_html/SUBDOMAIN/storage` and `/home/USER/bukukira-app/public/storage` as symlinks to `/home/USER/bukukira-app/storage/app/public`. From `/home/USER/bukukira-app`, `ln -s ../storage/app/public public/storage` creates the private link; create the web link from its document root with an absolute target. The package deliberately excludes local uploaded files; copy them separately if the imported database references logos, signatures, or receipts.
8. For background jobs, configure a cron job under the app's PHP version, for example `cd /home/USER/bukukira-app && php artisan queue:work --stop-when-empty --tries=3`. Configure another cron job every minute for `php artisan schedule:run` to send scheduled reminders. Use absolute PHP paths if the host's default CLI PHP is older.

Open the site, sign in, check assets and uploads, and review `storage/logs/laravel.log` if an error occurs. Do not expose `app-files` under the document root.
