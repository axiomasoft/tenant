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

### P2. Resource state transition table
The resource, operation and effect vocabularies are enums backed by CHECK constraints, and the postgres
internals use the enum values instead of string literals. Template (`ready`) and cluster (`active`)
statuses are still free strings with a single value each. What is left is one explicit transition table
(which status may follow which) checked in one place instead of in each `UPDATE ... WHERE status = ?`.
*Risk:* touches every catalog write. *Benefit:* illegal transitions become impossible to write.

## Typing

### P4. `Diagnostic::$reason`
Observations, exports, recovery, isolation modes and profile ids are typed. `Diagnostic::$reason` is still
a string with one value (`observer_failed`). It is an SPI type, so an enum is a breaking change for
diagnostic sinks; do it only when a second reason appears or at 2.0.

`ContextReference` keeps its public `envelope` array next to the typed properties for codecs; decide
whether to deprecate it before 2.0.

## Structure

### P6. Split large classes
Done for `SafeTenantRuntime` (selection, observation delivery and frame restoration in internal helpers)
and for `GuardedFilesystem` (path policy in `StoragePaths`). `ProvisionJournal` (≈310 lines) and
`RecoveryOperator` (≈280 lines) are cohesive transaction scripts; split them only together with the
transition table from P2.

## Tooling

### P9. Restore the configuration schema check
`packman config-schema` cannot express the `string|list<string>|null` union of `database_search_path`, so
the generated schema was wrong and the check was removed. The hand-written
`packages/laravel/resources/schemas/config.schema.json` is kept. Restore the check once Packman supports
unions.

### P10. Contract schemas and wire documentation
The previous JSON schemas for contracts were removed with the old documentation. If external producers
need them, generate them from the value objects rather than writing them by hand.
