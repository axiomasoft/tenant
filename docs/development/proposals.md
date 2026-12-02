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

### P2. Resource status literals in code
Done in part: `ResourceStatus` names the vocabulary, a CHECK constraint enforces it, and the binding and
lifecycle admission checks use it; the never-written `active` status was removed. About forty reads and
writes in the postgres internals still use string literals for resource and operation states. Replace
them with `ResourceStatus`/`OperationStatus` values, ideally together with one transition table.

## Typing

### P4. Remaining string vocabularies
Done for observations (`ObservationKind`, `ObservationOutcome`), exports (`ExportState`) and recovery
(`RecoveryKind`). Remaining: the stage and mode strings inside profile declarations and
`Diagnostic::$reason`.

### P5. `ContextReference` as a typed object
`ContextReference` wraps an `array<string, mixed>`. A typed value object with an `Extension` list would
remove the remaining array shape checks.

## Structure

### P6. Split large classes
Done for `SafeTenantRuntime` (selection matching and observation delivery moved to internal helpers).
Remaining candidates: `cleanup()` of the runtime as a frame restorer, stream tracking out of
`GuardedFilesystem`, fence handling out of `ProvisionJournal`, and `SignedRouteDescriptor` and
`RecoveryOperator`.

## Tooling

### P9. Restore the configuration schema check
`packman config-schema` cannot express the `string|list<string>|null` union of `database_search_path`, so
the generated schema was wrong and the check was removed. The hand-written
`packages/laravel/resources/schemas/config.schema.json` is kept. Restore the check once Packman supports
unions.

### P10. Contract schemas and wire documentation
The previous JSON schemas for contracts were removed with the old documentation. If external producers
need them, generate them from the value objects rather than writing them by hand.
