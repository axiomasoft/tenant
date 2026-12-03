# Laravel profiles

The host chooses `tenant.runtime_profile` once, before boot. The value is a
`Tenant\Laravel\Enums\RuntimeProfile`, and each profile compiles a different composition. A request or
panel cannot weaken it, and a queued reference must name a profile ID and version that the worker has
registered.

| | `laravel-scoped` | `laravel-pg-database` (default) |
| --- | --- | --- |
| Context and nested restoration | Tenant runtime | Tenant runtime |
| Eloquent connections and row isolation | The host and its packages | A guarded PostgreSQL connection per resource |
| Binding verifier | Not used | Required |
| Database facility | Must be disabled, with a `shared.database` declaration | Enabled |
| Cache, session, storage | Each guarded by Tenant or declared as host-owned | Each guarded by Tenant or declared as host-owned |
| Facility metadata facet | `tenant:resource` → `ScopeDescriptor` | `tenant:database` → `ResourceDescriptor` |
| Accepted selections | `laravel-scoped/1` (tenant, central) and `single/1` (single) | `laravel-pg-database/1` (tenant, central) |
| Creating, exporting, deleting databases | Out of scope | A separate physical owner, for example `tenant-postgres` |

## `laravel-scoped`

Choose this when the application already isolates its data: global scopes, `tenant_id` columns,
ownership checks or a separate connection per space. Tenant supplies the active context, nested
restoration and, optionally, guarded cache, session and storage. It leaves every Eloquent connection as
the host configured it and does not register the guarded PostgreSQL driver.

Every active context still carries a resource reference, incarnation and route revision, so queued
references and session namespaces stay distinguishable. The binding can be synthetic; it does not prove
physical isolation.

For a single installation, select `Selection::single(...)`. Your resolver must enforce the fixed
identity.

## `laravel-pg-database`

Choose this when each tenant has its own PostgreSQL database and Tenant must switch to it. The profile
requires the database facility, a binding verifier and scope generation. On entry the resolver returns
a `ResourceDescriptor` route under `tenant:database`; the verifier checks the expected resource,
incarnation and route against the database's own marker before product participants run; then ordinary
queries use the guarded `tenant` connection.

The route must name `host`, `database`, `username` and `password`. Put a non-default `port` and any TLS
settings in the same route so the verifier and the connection use the same values. Application-level
settings of the central connection, such as `application_name`, are inherited. The connection uses the
`public, pg_temp` search path unless `tenant.database_search_path` says otherwise.

This profile does not require `tenant-postgres`. Any physical owner can supply the verifier and the
trusted routes; install `tenant-postgres` only when it is the owner that provisions and deletes the
databases.

## Changing profile

Switching a live application from one profile to the other is a deliberate migration. Queued references
name their profile; do not relabel old `laravel-pg-database` references as scoped ones.
