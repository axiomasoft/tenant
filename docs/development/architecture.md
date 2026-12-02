# Architecture

## Packages

The repository is a monorepo of four Composer packages released together. Packages depend on each other
with `self.version`.

| Package | Namespace | Depends on | Role |
| --- | --- | --- | --- |
| `axiomasoft/tenant` (`packages/core`) | `Tenant\` | Packman | Framework-free contracts, value objects, composition and the runtime. |
| `axiomasoft/tenant-laravel` (`packages/laravel`) | `Tenant\Laravel\` | core, Laravel 12/13 | Profiles, facilities, HTTP and queue boundaries for Laravel. |
| `axiomasoft/tenant-postgres` (`packages/postgres`) | `Tenant\Postgres\` | core, Illuminate database | Database-per-resource owner: catalog, claims, lifecycle, recovery, runtime verifier. |
| `axiomasoft/tenant-panels` (`packages/panels`) | `Tenant\Panels\` | core, Packman panels | Runs panel work inside a Tenant context. |

```mermaid
flowchart LR
  laravel[tenant-laravel] --> core[tenant]
  postgres[tenant-postgres] --> core
  panels[tenant-panels] --> core
  core --> packman[(Packman)]
  laravel -. optional .-> postgres
```

The core must stay neutral: `scripts/check-package-boundaries.php` fails if it requires Laravel,
Illuminate, PostgreSQL or product packages, or imports their namespaces.

## Core layers

```mermaid
flowchart TB
  contracts[Contracts<br/>ContextResolver, TenantRuntime, Participant, BindingVerifier, …]
  data[Data and Enums<br/>Selection, Purpose, IsolationIdentity, ContextReference, …]
  composition[Composition<br/>CompositionBuilder → CompiledComposition]
  runtime[Runtime<br/>SafeTenantRuntime, GenerationGuard]
  internal[Internal<br/>transition, frames, validation]
  runtime --> composition --> contracts
  runtime --> internal
  contracts --> data
```

- **Contracts** are the extension points; hosts and adapter packages implement them.
- **Composition** compiles profiles, participants, services and replacements once and freezes them.
- **Runtime** is the only place that publishes a context. `SafeTenantRuntime` owns the frame stack, the
  generation guard and poisoning. Two stateless internal helpers do the rest: `SelectionResolver` resolves
  a selection and proves the result matches it (and runs the binding verifier), `ObservationDispatcher`
  delivers observations and reports failing sinks.

## Laravel package

- `TenantServiceProvider` reads `config/tenant.php` into `TenantOptions` and wires three registrars:
  runtime (`SafeTenantRuntime`, `TenantRuntime`, `Tenant`), facilities (database, cache, session,
  storage) and queues.
- `LaravelRuntimeFactory` builds the composition for the selected `RuntimeProfile` and applies the
  `tenant.*` container hooks.
- `ContextRequestBoundary` and the queue boundary wrap each request or job in a frame and stop the process
  through `ProcessBoundary` when the runtime cannot be trusted.

## PostgreSQL package

- `PostgresFactory::owner()` assembles `ProvisioningOwner` from internal services: `ClaimWithPool`
  (claims and pool fill), `ProvisionJournal` (template clones), `LifecycleJournal` (export, delete),
  `UnactivatedDrop` (compensation) and `RecoveryOperator`.
- Every effect goes through a journal row in the catalog (see [PostgreSQL catalog](../reference/postgres-catalog))
  before any DDL runs.
- `RuntimePostgresBindingVerifier` is the request-time path; it uses a signed route descriptor and the
  marker in the tenant database and never touches the catalog.

## Errors

All failures are `TenantFailure` subclasses whose reasons map to `TenantErrorCode`. The catalogue is
checked by `packman error-codes --check`; see [Errors](../reference/errors).
