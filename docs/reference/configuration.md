# Configuration

`axiomasoft/tenant-laravel` reads `config/tenant.php` once and compiles it into
`Tenant\Laravel\Configuration\TenantOptions`. Unknown keys, wrong types and duplicate store names are
refused with a path to the offending key (for example `tenant.cache_stores`). The package defaults are:

```php
return [
    'runtime_profile' => 'laravel-pg-database',
    'central_connection' => 'central',
    /** @var string|list<string>|null */
    'database_search_path' => null,
    'cache_stores' => ['tenant'],
    'central_cache_stores' => ['central'],
    'facilities' => ['database' => true, 'cache' => true, 'session' => true, 'storage' => true],
    'storage_driver' => 'local',
    'shared' => [],
];
```

## Keys

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `runtime_profile` | string | `laravel-pg-database` | `laravel-pg-database` or `laravel-scoped` (`RuntimeProfile`). See [Laravel profiles](../concepts/profiles). |
| `central_connection` | string | `central` | The control-plane database connection. Must be non-empty and not `tenant`. With `laravel-pg-database` it must exist in `database.connections`. |
| `database_search_path` | string, list or null | `null` | Search path for the guarded tenant connection. `null` means `public, pg_temp`. See below. |
| `cache_stores` | list of strings | `['tenant']` | Stores that the cache facility scopes per resource. |
| `central_cache_stores` | list of strings | `['central']` | Stores that stay central. The queue integration requires exactly one; it holds worker control state. |
| `facilities.database` | bool | `true` | Guarded tenant database connection. Must be `false` for `laravel-scoped`. |
| `facilities.cache` | bool | `true` | Scope `cache_stores` per resource. |
| `facilities.session` | bool | `true` | Scope sessions per resource. |
| `facilities.storage` | bool | `true` | Resource-scoped local storage through the `tenant.storage` binding. |
| `storage_driver` | string | `local` | Filesystem driver for the storage facility. Only `local` is supported while storage is enabled. |
| `shared` | map | `[]` | For each **disabled** facility: `['owner' => '…', 'purpose' => '…']`. Keys: `database`, `cache`, `session`, `storage`. |

## Facility rules

The provider validates the compiled options against the rest of the Laravel configuration and refuses to
boot with `tenant.facility_configuration` when a rule fails:

- Every disabled facility has a `shared` owner and purpose. `laravel-scoped` always needs
  `shared.database`.
- Every `cache_stores` entry exists, uses the `redis` or `array` driver (a `redis` store names its
  connection), and is not also a central store. With the cache facility on, `cache.default` is one of
  `cache_stores`.
- With the session facility on, `session.driver` is `file` (with an absolute `session.files` path) or
  `redis` (with a dedicated redis `session.store` that is neither a tenant nor a central cache store).
- With the storage facility on, `storage_driver` is `local`.

## `database_search_path`

Used only by the guarded connection of `laravel-pg-database`. Give a comma-separated string
(`'org, crm, ext'`) or a list (`['org', 'crm', 'ext']`). Each entry must be a plain PostgreSQL schema
identifier, appear once, and not be a system schema (`information_schema` or `pg_*` other than
`pg_temp`). `pg_temp` may only be last and is appended when missing, so `['org', 'crm']` becomes
`org, crm, pg_temp`.

## JSON schema

`packages/laravel/resources/schemas/config.schema.json` describes the configuration shape for editors and
tooling. The compiled options and the facility rules above remain the authority.
