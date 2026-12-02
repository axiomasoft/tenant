# Proposals

Changes that are worth doing but too risky or too large for a refactoring pass. Each needs its own
decision and pull request. When one is done, delete it here and, if it changes a contract, record an
[ADR](https://github.com/axiomasoft/tenant/tree/main/docs/adr).

## Reliability

### P1. Self-contained integration job in CI
The worker-poison, PHP-FPM and Redis-session behaviour is covered by unit tests with fakes only. Add a CI
job that starts PHP-FPM and Redis as services and asserts that a poisoned worker exits with status 70 (or
is killed under FPM) and that no job is acknowledged.
*Risk:* slower, more flaky CI. *Benefit:* the most important fail-stop path is tested for real.

### P2. Typed resource state machine
`tenant_pg_resources.status` is a free string (`provisioning`, `pending`, `ready`, `active`, `exporting`,
`exported`, `deleting`, `deleted`, `quarantined`, `recovering`) and transitions are spread over several
classes. Introduce a `ResourceStatus` enum, one transition table, and a CHECK constraint. Decide first
whether `active` is still needed: the package never writes it.

### P3. Constrain `tenant_pg_lifecycle_outbox.effect`
The outbox copies the observed effect but has no CHECK constraint, unlike the operation tables.

## Typing

### P4. Remaining string vocabularies as enums
`RuntimeObservation::$kind`, `ExportReceipt::$state`, `RecoveryIntent::$kind` and the stage and mode
strings inside profile declarations are still strings. Converting them is a breaking API change.

### P5. `ContextReference` as a typed object
`ContextReference` wraps an `array<string, mixed>`. A typed value object with an `Extension` list would
remove the remaining array shape checks.

## Structure

### P6. Split large classes
`SafeTenantRuntime` (about 480 lines), `GuardedFilesystem`, `ProvisionJournal`, `SignedRouteDescriptor`
and `RecoveryOperator` mix several responsibilities. Candidates: a frame stack and an observation
dispatcher out of the runtime; stream tracking out of the filesystem; fence handling out of the journal.

### P7. Move postgres exceptions into the postgres namespace
`axiomasoft/tenant-postgres` maps `Tenant\Exceptions\` to `src/Exceptions/Public`, so it adds classes to
the core namespace. Moving them to `Tenant\Postgres\Exceptions\` is cleaner but breaks callers that catch
them by name.

### P8. One search-path reset helper
`SchemaSearchPath::reset()` is wrapped in an identical "reset quietly" `try`/`catch` in several places.

## Tooling

### P9. Restore the configuration schema check
`packman config-schema` cannot express the `string|list<string>|null` union of `database_search_path`, so
the generated schema was wrong and the check was removed. The hand-written
`packages/laravel/resources/schemas/config.schema.json` is kept. Restore the check once Packman supports
unions.

### P10. Contract schemas and wire documentation
The previous JSON schemas for contracts were removed with the old documentation. If external producers
need them, generate them from the value objects rather than writing them by hand.
