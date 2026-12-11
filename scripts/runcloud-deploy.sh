#!/usr/bin/env bash
# RunCloud deployment script: RunCloud pulls `main` (git webhook) and then runs this
# from the web app root. In RunCloud → Web Application → Git → Deployment Script, use:
#
#   bash scripts/runcloud-deploy.sh
#
# PHP_BIN picks the PHP CLI if `php` is not 8.2+ on the server, e.g.
#   PHP_BIN=/RunCloud/Packages/php83rc/bin/php bash scripts/runcloud-deploy.sh
set -euo pipefail

PHP="${PHP_BIN:-php}"
cd "$(dirname "$0")/.."

echo "== PHP $($PHP -r 'echo PHP_VERSION;'), Node $(node -v)"
node -e 'if (parseInt(process.versions.node) < 22) { console.error("Node 22+ is required (i18next 27)"); process.exit(1) }'

echo "== PHP dependencies"
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

echo "== Frontend"
npm ci --no-audit --no-fund
npm run i18n:check
npm run build

# Down only for the migration and cache rebuild (seconds), not for the build above.
echo "== Maintenance mode"
$PHP artisan down --retry=15 || true
trap '$PHP artisan up' EXIT

echo "== Database"
$PHP artisan migrate --force

echo "== Storage link and caches"
[ -L public/storage ] || $PHP artisan storage:link
$PHP artisan optimize:clear
$PHP artisan optimize

# The scheduler starts a fresh worker every minute; this makes a running one exit after its job.
$PHP artisan queue:restart

echo "== Deployed $(git rev-parse --short HEAD)"
