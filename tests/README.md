# Tests

The reference database is **MySQL** (`accountpro_testing`). Start XAMPP MySQL, then run `composer test`.

## SQLite

`DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test` runs all migrations. These tests are known to fail on SQLite only and are not blocking (5 tests; all pass on MySQL):

| Test | Reason |
|---|---|
| `Feature\ExampleTest` | The home page queries `subscription_plans` outside the refreshed in-memory connection. |
| `Feature\RestoreVoidedReversalEntriesTest` | The repair command uses MySQL `CONCAT()`. |
| `Unit\Services\ReportServiceTest` (balance sheet, trial balance) | On SQLite Eloquent stores a `date` cast as `Y-m-d 00:00:00`, so the reports' `je.date <= 'Y-m-d'` leaves out entries dated on the cut-off day. MySQL's `DATE` column has no time part. |
| `Feature\Accounting\OpeningBalanceTest` (one effective opening) | Same cause: the opening entry is dated on the cut-off date the test checks. |

Tests that rely on MySQL behaviour (strict mode, `ENUM` checks, `lockForUpdate`) only prove anything on MySQL.
