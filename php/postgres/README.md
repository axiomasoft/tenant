# Tenant PostgreSQL owner (`axiomasoft/tenant-postgres`)

A database per tenant on PostgreSQL, owned end to end:

- claims from a pool of verified template clones, filled on demand;
- a marker table in every database that binds it to its resource, incarnation and recovery generation;
- a request-time verifier that checks a signed route and the marker without touching the catalog;
- journalled export, delete and compensation (`dropUnactivated`) with idempotent receipts;
- operator-driven recovery anchored outside the catalog.

Every physical effect is recorded before it runs. Outcomes that cannot be proven stay `unknown` or
`quarantined`; the package never retries uncertain DDL, terminates foreign backends or recreates an
uncertain database.

```bash
composer require axiomasoft/tenant-postgres
```

Requires `pdo_pgsql` and `sodium`. Guide: [PostgreSQL owner](https://github.com/axiomasoft/tenant/blob/main/docs/guides/postgres.md). See also
[recovery](https://github.com/axiomasoft/tenant/blob/main/docs/advanced/recovery.md), [failure handling](https://github.com/axiomasoft/tenant/blob/main/docs/advanced/failure-handling.md) and the
[catalog reference](https://github.com/axiomasoft/tenant/blob/main/docs/reference/postgres-catalog.md).

MIT licensed; `LICENSE.corex` carries an additional MIT notice.
