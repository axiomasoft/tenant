# Tenant for Laravel (`axiomasoft/tenant-laravel`)

Laravel 12/13 integration for `axiomasoft/tenant`.

- Two runtime profiles: `laravel-scoped` (context for code that owns its own data isolation) and
  `laravel-pg-database` (a guarded PostgreSQL connection per resource, the default).
- Guarded database, cache, session and local storage facilities that refuse handles from another frame.
- `ContextRequestBoundary` for HTTP, including streamed responses, and signed scalar queue jobs through
  `ContextDispatcher`.
- `TenantDoctorCheck`, a Packman `DoctorCheck` for the installation.

```bash
composer require axiomasoft/tenant-laravel
```

Bind a `Tenant\Contracts\Context\ContextResolver` in your service provider and choose a profile in
`config/tenant.php`. Step by step: [Laravel host setup](https://github.com/axiomasoft/tenant/blob/main/docs/guides/laravel.md). Choosing a profile:
[Laravel profiles](https://github.com/axiomasoft/tenant/blob/main/docs/concepts/profiles.md). All keys: [configuration](https://github.com/axiomasoft/tenant/blob/main/docs/reference/configuration.md).

MIT licensed.
