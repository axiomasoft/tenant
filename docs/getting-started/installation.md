# Installation

Install only the packages you need. Every adapter requires the core at the same version.

```sh
composer require axiomasoft/tenant            # portable runtime only
composer require axiomasoft/tenant-laravel    # Laravel host
composer require axiomasoft/tenant-postgres   # PostgreSQL physical owner
composer require axiomasoft/tenant-panels     # Packman panels bridge
```

PHP extensions: the core needs `intl`; the Laravel adapter adds `posix`; the PostgreSQL owner needs
`pdo`, `pdo_pgsql` and `sodium`.

## Laravel

The service providers are discovered automatically:

| Package | Provider |
| --- | --- |
| `axiomasoft/tenant-laravel` | `Tenant\Laravel\TenantServiceProvider` |
| `axiomasoft/tenant-postgres` | `Tenant\Postgres\TenantPostgresServiceProvider` |
| `axiomasoft/tenant-panels` | `Tenant\Panels\TenantPanelsServiceProvider` |

`TenantServiceProvider` merges the package defaults from `config/tenant.php`. Create your own
`config/tenant.php` to override them; the keys are listed in the
[configuration reference](../reference/configuration).

The provider needs a `Tenant\Contracts\Context\ContextResolver` binding. Bind it in a service provider's
`register()` method, before the application boots; see [Laravel host setup](../guides/laravel).

## Check the installation

The Laravel adapter registers a Packman doctor check (`Tenant\Laravel\Diagnostics\TenantDoctorCheck`).
Run Packman's doctor command to validate the configuration, the central connection, queue
`after_commit` safety and the tenant cache stores:

```sh
php artisan packman:doctor
```

## PostgreSQL owner

`tenant-postgres` keeps its catalog in its own migrations. Run the files in
`Tenant\Postgres\PostgresSchema::migrationPath()` on the catalog connection before you compose the owner.
See [PostgreSQL owner](../guides/postgres).
