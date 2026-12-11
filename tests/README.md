# Tests

The reference database is **MySQL** (`accountpro_testing`). Start XAMPP MySQL, then run `composer test`.

## SQLite

`DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test` runs all migrations. These tests are known to fail on SQLite only and are not blocking:

| Test | Reason |
|---|---|
| `Feature\ExampleTest` | The home page queries `subscription_plans` outside the refreshed in-memory connection. |
| `Feature\RestoreVoidedReversalEntriesTest` | The repair command uses MySQL `CONCAT()`. |

Tests that rely on MySQL behaviour (strict mode, `ENUM` checks, `lockForUpdate`) only prove anything on MySQL.
