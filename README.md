# Tenant

[![CI](https://github.com/axiomasoft/tenant/actions/workflows/ci.yml/badge.svg)](https://github.com/axiomasoft/tenant/actions/workflows/ci.yml)

Tenant is one isolation runtime for PHP and Laravel applications that serve many tenants from the same
process. The host selects a tenant; the runtime verifies the binding the profile requires, activates the
tenant's facilities (database, cache, session, storage), runs your code and restores the previous context.
Every failure denies, and a failed restore stops the worker instead of risking another tenant's data.

```php
$tenant->run(
    Selection::tenant(new IsolationIdentity('org', 'acme'), new ProfileRef('laravel-scoped', 1)),
    new Purpose('app:report'),
    fn (ContextState $state) => Report::generate(),
);
```

## Packages

| Package | Use it for |
| --- | --- |
| [`axiomasoft/tenant`](packages/core/README.md) | The framework-free core: identities, selections, composition, runtime and errors. Always installed. |
| [`axiomasoft/tenant-laravel`](packages/laravel/README.md) | Laravel integration: profiles, guarded facilities, HTTP and queue boundaries. |
| [`axiomasoft/tenant-postgres`](packages/postgres/README.md) | A PostgreSQL database per tenant: provisioning, pooling, verification, export, delete and recovery. |
| [`axiomasoft/tenant-panels`](packages/panels/README.md) | Packman panel entry inside the same runtime. |

Requirements: PHP 8.4 to 8.6 with `intl`; Laravel 12 or 13 for the adapters; PostgreSQL for
`tenant-postgres` (CI runs PostgreSQL 18 and 19).

```bash
composer require axiomasoft/tenant-laravel
```

## Documentation

**Using Tenant**

- [Introduction](docs/getting-started/introduction.md), [installation](docs/getting-started/installation.md)
  and [quick start](docs/getting-started/quick-start.md)
- Concepts: [selections and contexts](docs/concepts/contexts.md), [runtime and frames](docs/concepts/runtime.md),
  [composition](docs/concepts/composition.md), [Laravel profiles](docs/concepts/profiles.md)
- Guides: [Laravel](docs/guides/laravel.md), [HTTP](docs/guides/http.md), [queues](docs/guides/queues.md),
  [panels](docs/guides/panels.md), [PostgreSQL](docs/guides/postgres.md), [participants](docs/guides/participants.md)
- Reference: [configuration](docs/reference/configuration.md), [bindings](docs/reference/bindings.md),
  [errors](docs/reference/errors.md), [wire format](docs/reference/wire-format.md),
  [PostgreSQL catalog](docs/reference/postgres-catalog.md)
- Advanced: [failure handling](docs/advanced/failure-handling.md), [recovery](docs/advanced/recovery.md),
  [security](docs/advanced/security.md)

**Developing Tenant**

[Development overview](docs/development/index.md), [architecture](docs/development/architecture.md),
[processes](docs/development/processes.md), [testing](docs/development/testing.md), [CI](docs/development/ci.md),
[proposals](docs/development/proposals.md) and [ADRs](docs/adr). Contributor rules are in
[CONTRIBUTING.md](CONTRIBUTING.md).

Build the documentation site locally with `npm ci && npm run docs:dev`.

## License and security

MIT, see [LICENSE](LICENSE). Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).
