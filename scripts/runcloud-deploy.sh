#!/usr/bin/env bash
# RunCloud deployment script. RunCloud fetches `main` on the webhook but does not merge,
# so the Deployment Script box in RunCloud (Web Application → Git → Deployment script,
# with "enable deployment script" ticked) must merge first and then call this file:
#
#   git merge --ff-only
#   bash scripts/runcloud-deploy.sh
#
# Merging first means each deploy runs the version of this script it was committed with.
# RunCloud runs the box from the web app root and stops it after 10 minutes.
#
# PHP: PHP_BIN if set, else `php` if it is 8.2+, else RunCloud's newest PHP 8.2+ build.
# Node: nvm's default Node if nvm is installed for this user, else `node` on PATH.
set -euo pipefail
cd "$(dirname "$0")/.."

php_ok() { "$1" -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 1);' 2>/dev/null; }

PHP="${PHP_BIN:-}"
if [ -z "$PHP" ]; then
  for candidate in php /RunCloud/Packages/php84rc/bin/php /RunCloud/Packages/php83rc/bin/php /RunCloud/Packages/php82rc/bin/php; do
    if command -v "$candidate" >/dev/null 2>&1 && php_ok "$candidate"; then PHP="$candidate"; break; fi
  done
fi
if [ -z "$PHP" ] || ! php_ok "$PHP"; then
  echo "No PHP 8.2+ CLI found (php is $(php -r 'echo PHP_VERSION;' 2>/dev/null || echo missing)). Install PHP 8.2+ in RunCloud or set PHP_BIN." >&2
  exit 1
fi

if [ -s "$HOME/.nvm/nvm.sh" ]; then
  set +u; . "$HOME/.nvm/nvm.sh"; nvm use --silent default >/dev/null 2>&1 || true; set -u
fi

echo "== PHP $($PHP -r 'echo PHP_VERSION;') ($PHP), Node $(node -v)"
# Vite 7 and laravel-vite-plugin 2 need Node ^20.19.0 || >=22.12.0.
node -e '
const [major, minor] = process.versions.node.split(".").map(Number);
const ok = (major === 20 && minor >= 19) || (major === 22 && minor >= 12) || major > 22;
if (!ok) {
  console.error(`Node ${process.versions.node} is too old: the frontend build (Vite 7) needs Node 20.19+ or 22.12+. See DEPLOYMENT_RUNCLOUD.md.`);
  process.exit(1);
}'

echo "== PHP dependencies"
$PHP "$(command -v composer)" install --no-dev --no-interaction --prefer-dist --optimize-autoloader

echo "== Frontend"
# Build tools and frontend imports live in devDependencies. RunCloud may set
# NODE_ENV=production, which otherwise makes npm ci omit them.
npm ci --include=dev --no-audit --no-fund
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
