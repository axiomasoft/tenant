# Introduction

Tenant is a set of PHP packages that give an application **one isolation runtime**. The host decides
which tenant a piece of work belongs to; the runtime resolves that selection, verifies the binding the
selected profile requires, activates the registered facilities, runs your code and restores the previous
frame afterwards, also when your code throws.

```php
$result = $tenant->run(
    Selection::tenant(new IsolationIdentity('org', 'acme'), new ProfileRef('laravel-scoped', 1)),
    new Purpose('billing:invoice'),
    static fn (ContextState $state): int => Invoice::count(), // runs inside the acme frame
);
// The previous context is visible again here.
```

## What you get

- **Explicit contexts.** The runtime always publishes one of three kinds: `missing`, `central` or
  `active` (`Tenant\Enums\ContextKind`). Missing is never treated as central, and central is selected
  only on purpose.
- **Nested frames.** `run()` and `enter()`/`restore()` form a stack. Each frame remembers what it
  activated and restores it in reverse order.
- **Fail closed.** A resolver, verifier or participant that throws denies the switch. A restore that
  fails *poisons* the runtime: every later call refuses with `tenant.runtime_poisoned`, and the HTTP and
  queue boundaries stop the process instead of reusing it.
- **Deterministic composition.** Facilities and product participants declare what they provide and
  require. The composition is compiled once, ordered topologically and frozen.
- **Durable references.** A queued job carries a scalar `tenant.context/1` reference that includes the
  resource incarnation and route revision. A worker re-resolves and re-verifies it; a stale job is
  refused, never redirected to the current tenant.

## Packages

| Package | Responsibility | Install when |
| --- | --- | --- |
| `axiomasoft/tenant` | Identities, selections, composition, the runtime and the error catalogue | Always. It depends only on PHP and Packman. |
| `axiomasoft/tenant-laravel` | Laravel provider, guarded database/cache/session/storage, HTTP boundary, signed queue jobs, doctor check | The host is a Laravel application. |
| `axiomasoft/tenant-postgres` | PostgreSQL ownership: template clones, pooled databases, binding markers, export/delete receipts, recovery | Tenant must create and own one PostgreSQL database per resource. |
| `axiomasoft/tenant-panels` | Packman panel admission inside the same runtime | The host uses `axiomasoft/packman-panels`. |

The adapters depend on the core and not on each other. The core has no Laravel, PostgreSQL or panel
dependency.

## What Tenant does not do

- **Authorization.** The host resolver decides whether a subject may enter a tenant for a purpose.
  Tenant enforces that decision and the binding; it grants nothing by itself.
- **Row scoping.** With the `laravel-scoped` profile, your Eloquent scopes and ownership checks still
  isolate rows. A runtime context does not add `where tenant_id = ?` to any query.
- **Commercial state.** A ready database carries no trial, plan or grace entitlement.

## Requirements

| | Supported |
| --- | --- |
| PHP | 8.4, 8.5, 8.6 |
| Laravel (adapters) | 12, 13 |
| PostgreSQL (`tenant-postgres`, `laravel-pg-database`) | 19 is tested in CI |
| Packman | 0.1.2 or later in the 0.1 line |

Continue with [Installation](./installation).
