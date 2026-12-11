# Deploying on RunCloud

Production runs on a RunCloud server. The web app deploys from git: a push to `main`
triggers the RunCloud webhook, RunCloud pulls `main`, then runs the deployment script.

**Every push to `main` is a production release.** Push only commits that pass
`php artisan test`, `./vendor/bin/pint --test` and `npm run build`.

The older [DEPLOYMENT_GUIDE.md](DEPLOYMENT_GUIDE.md), [DEPLOYMENT_QUICK_REF.md](DEPLOYMENT_QUICK_REF.md)
and `deploy-prepare.sh` describe uploading zip packages to cPanel shared hosting; RunCloud
does not need them.

## Server requirements

- **PHP 8.2 or later** for the web app: RunCloud → Web Application → Settings → PHP
  version. The deployment script uses `php` if it is 8.2+, otherwise RunCloud's newest
  PHP 8.2+ build (`/RunCloud/Packages/php8xrc/bin/php`), so the server's default CLI can
  stay older. Composer runs on that same PHP.
- **Node.js 20.19+ or 22.12+** (Vite 7's requirement). The script stops with the version
  it found if Node is older. Install Node 22 for the web app's user with nvm (no root
  needed): log in over SSH as that user and run
  ```
  curl -o- https://raw.githubusercontent.com/nvm-sh/nvm/v0.40.3/install.sh | bash
  source ~/.nvm/nvm.sh && nvm install 22 && nvm alias default 22
  ```
  The deployment script loads nvm's default Node by itself. (Or, as root, for every user:
  `curl -fsSL https://deb.nodesource.com/setup_22.x | bash - && apt-get install -y nodejs`.)
- Composer and MySQL / MariaDB.

## Web application settings

| Setting | Value |
|---|---|
| Git branch | `main` |
| Auto deploy | RunCloud webhook on push |
| Public path | `public` |
| Deployment script | the two lines below, with **enable deployment script** ticked |

RunCloud → Web Application → Git → Deployment script. RunCloud fetches on the webhook
but does **not** merge, so the box must merge, then run the script from the repo:

```
git merge --ff-only
bash scripts/runcloud-deploy.sh
```

Put only these two lines in the box; don't paste the script's contents. Merging first
means each deploy runs the script version it was committed with. `--ff-only` stops the
deploy if the server's checkout has local commits instead of making a merge commit.
The script picks a PHP 8.2+ build itself, so RunCloud's "Replacer" isn't needed; to
force one, use `PHP_BIN=/RunCloud/Packages/php83rc/bin/php bash scripts/runcloud-deploy.sh`.
RunCloud stops the box after 10 minutes; a normal deploy takes a few.

[scripts/runcloud-deploy.sh](scripts/runcloud-deploy.sh) runs, in order:

0. (the box) `git merge --ff-only`
1. `composer install --no-dev --optimize-autoloader`
2. `npm ci`, `npm run i18n:check`, `npm run build` (`public/build` is not in git)
3. Maintenance mode on, `php artisan migrate --force`
4. `storage:link` (first deploy), `optimize:clear`, `optimize`
5. `queue:restart`, maintenance mode off (also when a step fails)

## Environment (`.env` in RunCloud)

Keep the server's `.env` outside git (RunCloud → Web Application → Environment, or the
file in the app root). Points that matter:

- `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://…`
- `APP_KEY`: must stay the same as the key the data was encrypted with (MyInvois and CHIP
  secrets are stored encrypted). The local key and the production key are the same; never
  run `key:generate` on the server.
- `DB_*`: the RunCloud database and user.
- `QUEUE_CONNECTION=database`
- `MAIL_*`: the real mail settings.
- `FEATURE_EINVOICE_SUBMISSION=false` (until the real LHDN client exists),
  `FEATURE_REQUIRE_EMAIL_VERIFICATION=true`.

After changing `.env`, run `php artisan optimize` (or redeploy) so the cached config
picks it up.

## Cron job (required: emails and scheduled tasks)

RunCloud → Cron Jobs → add one job, **run as the web app's user**, every minute:

```
* * * * * /RunCloud/Packages/php83rc/bin/php /home/<user>/webapps/<app>/artisan schedule:run
```

Use the PHP 8.2+ binary of the web app's PHP version (php82rc / php83rc / php84rc): the
server's plain `php` may be older (8.0 on this server) and would fail every minute.

That single entry runs everything in `routes/console.php`, including the queue worker
(`queue:work --stop-when-empty` every minute), so no Supervisor worker is needed.
`php artisan schedule:list` shows the tasks. The admin dashboard shows the scheduler
heartbeat and warns when it is older than 5 minutes.

Before adding the cron job on a database that has real subscriptions, run
`php artisan subscriptions:expire --dry-run` and read the list: the first scheduled run
expires every lapsed subscription and emails the owners.

## Loading data from the local database

Production data comes from the local `accountpro` database. Ask Claude for a production
dump: it is built from a copy with the queue, sessions and cache emptied, without
`payment_gateways` (so production keeps its CHIP settings), and with every default
`password` replaced by a random one.

1. Make sure the code on `main` matches the dump's schema (the dump's `migrations` table
   lists every migration it includes).
2. Import the `.sql` file into the production database (RunCloud phpMyAdmin, or
   `mysql -u <user> -p <database> < dump.sql`). It replaces the tables it contains and
   leaves `payment_gateways` alone.
3. Copy `storage/app` (uploads: receipts, attachments, logos) to the server by SFTP.
4. `php artisan optimize:clear && php artisan optimize`.
5. Set the super admin's password (password reset, or `php artisan tinker`).
6. Add the cron job last.

## Rolling back

Revert the bad commit and push (`git revert <sha> && git push origin main`); the webhook
deploys the revert. Migrations are not rolled back automatically: if the bad commit
added one, run `php artisan migrate:rollback --step=<n>` on the server first, or restore
the database backup.

## Checks after a deploy

- RunCloud deployment log ends with `== Deployed <sha>`.
- Log in, post an invoice and a receipt, open the balance sheet, print an invoice PDF.
- Admin dashboard: scheduler heartbeat is fresh; `php artisan queue:failed` is empty.
