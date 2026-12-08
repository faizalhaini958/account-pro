#!/usr/bin/env bash
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
package_dir="$repo_root/deployment-package"
stage_dir="$(mktemp -d "${TMPDIR:-/tmp}/account-pro-deploy.XXXXXX")"
trap 'rm -rf "$stage_dir"' EXIT
app_dir="$stage_dir/app-files"
web_dir="$stage_dir/public-files"

for command_name in php composer npm rsync zip; do
    command -v "$command_name" >/dev/null || { echo "Missing: $command_name" >&2; exit 1; }
done
if [[ -e "$package_dir/app-files.zip" || -e "$package_dir/public-files.zip" ]]; then
    echo "Existing deploy ZIP found in $package_dir; archive it before rebuilding." >&2
    exit 1
fi

cd "$repo_root"
npm run build
mkdir -p "$app_dir" "$web_dir" "$package_dir"

rsync -a app/ "$app_dir/app/"
rsync -a config/ "$app_dir/config/"
rsync -a routes/ "$app_dir/routes/"
rsync -a resources/views/ "$app_dir/resources/views/"
rsync -a database/migrations/ "$app_dir/database/migrations/"
rsync -a database/seeders/ "$app_dir/database/seeders/"
rsync -a bootstrap/ "$app_dir/bootstrap/" --exclude 'cache/*'
rsync -a vendor/ "$app_dir/vendor/" --exclude '.git/'
rsync -a public/ "$app_dir/public/" --exclude 'storage' --exclude 'build.zip' --exclude 'hot' --exclude '.DS_Store'
rsync -a public/ "$web_dir/" --exclude 'index.php' --exclude 'storage' --exclude 'build.zip' --exclude 'hot' --exclude '.DS_Store'
cp artisan composer.json composer.lock "$app_dir/"

mkdir -p "$app_dir/bootstrap/cache" "$app_dir/storage/app/public" \
    "$app_dir/storage/app/private" "$app_dir/storage/framework/cache/data" \
    "$app_dir/storage/framework/sessions" "$app_dir/storage/framework/views" \
    "$app_dir/storage/logs"
touch "$app_dir/bootstrap/cache/.gitignore" "$app_dir/storage/app/public/.gitignore" \
    "$app_dir/storage/app/private/.gitignore" "$app_dir/storage/framework/cache/data/.gitignore" \
    "$app_dir/storage/framework/sessions/.gitignore" "$app_dir/storage/framework/views/.gitignore" \
    "$app_dir/storage/logs/.gitignore"

(
    cd "$app_dir"
    composer install --no-dev --no-scripts --no-interaction --no-progress --prefer-dist --optimize-autoloader
    composer check-platform-reqs --no-dev
    php artisan package:discover --ansi
)

cat > "$web_dir/index.php" <<'PHP'
<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// For /home/USER/public_html/SUBDOMAIN and /home/USER/bukukira-app.
// Change this path if your hosting layout differs.
$appBasePath = dirname(__DIR__, 2).'/bukukira-app';

if (file_exists($maintenance = $appBasePath.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

require $appBasePath.'/vendor/autoload.php';

/** @var Application $app */
$app = require_once $appBasePath.'/bootstrap/app.php';
$app->usePublicPath(__DIR__);

$app->handleRequest(Request::capture());
PHP

cat > "$package_dir/.env.template" <<'ENV'
APP_NAME="Buku Kira"
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=https://your-domain.example
APP_TIMEZONE=Asia/Kuala_Lumpur

LOG_CHANNEL=stack
LOG_LEVEL=error

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=
DB_USERNAME=
DB_PASSWORD=

SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=database
FILESYSTEM_DISK=local

MAIL_MAILER=log
MAIL_FROM_ADDRESS=
MAIL_FROM_NAME="${APP_NAME}"
ENV

cat > "$package_dir/README.md" <<'DOC'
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
DOC

(
    cd "$app_dir"
    zip -q -r "$package_dir/app-files.zip" .
)
(
    cd "$web_dir"
    zip -q -r "$package_dir/public-files.zip" .
)
(
    cd "$package_dir"
    shasum -a 256 app-files.zip public-files.zip > SHA256SUMS.txt
)

echo "Created: $package_dir"
