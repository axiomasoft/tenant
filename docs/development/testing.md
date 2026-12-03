# Testing

Tests use [Pest](https://pestphp.com) and Orchestra Testbench. `phpunit.xml` defines one suite per package
(`Tenant`, `TenantLaravel`, `TenantPostgres`, `TenantPanels`) plus `Install`, which runs end-to-end
installation scenarios (core only, single mode, an external plugin, the neutral dependency graph).

## Commands

| Command | Runs |
| --- | --- |
| `composer test` | Every test outside the `pg` group (SQLite in memory). |
| `composer test:parallel` | The same, in parallel. |
| `composer test:pg` | The `pg` group against a real PostgreSQL server. |
| `composer lint` / `composer lint:check` | Pint (fix / check). |
| `composer analyse` | PHPStan with Packman's base configuration, Larastan and strict rules. |
| `composer refactor` / `composer refactor:check` | Rector (apply / dry run). |
| `composer gate`, `composer php-api`, `composer error-codes` | Packman: package manifest gate, public API snapshot, error catalogue. |
| `composer boundaries` | Checks that the core package stays framework-free. |
| `composer security:audit` | `composer audit` for known advisories. |

After changing public API, regenerate the snapshot with `vendor/bin/packman php-api --write` and commit
the result.

## PostgreSQL tests

Tests in the `pg` group need a disposable server. They are mostly in `packages/postgres/tests`. They connect with the `PGSQL_*` variables from
`phpunit.xml` (host `127.0.0.1`, port `54329`, database `tenant_test`, user `skm`, password `skm_dev`);
override them in the environment if needed. A guard refuses to run unless the database name ends in
`_test` and `PACKMAN_TEST_DESTRUCTIVE_OPT_IN=1` is set (also in `phpunit.xml`). The tests create and drop databases and roles, so never point
them at a server holding data you care about.

A throwaway local server:

```bash
docker run --rm -d --name tenant-pg -p 54329:5432 \
  -e POSTGRES_USER=skm -e POSTGRES_PASSWORD=skm_dev -e POSTGRES_DB=tenant_test postgres:19
composer test:pg
docker stop tenant-pg
```

## Writing tests

- Put unit tests beside the package they cover (`packages/<name>/tests`).
- Tag tests that need PostgreSQL with `->group('pg')`.
- Failure paths matter as much as success: assert the error reason (`TenantFailure::reason()`), the
  observations emitted and that the runtime is or is not poisoned afterwards.
- CI fails on skipped, incomplete, risky and deprecation-triggering tests.
