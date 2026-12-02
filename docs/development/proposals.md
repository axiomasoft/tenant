# Proposals

Changes that are worth doing but too risky or too large for a refactoring pass. Each needs its own
decision and pull request. When one is done, delete it here and, if it changes a contract, record an
[ADR](https://github.com/axiomasoft/tenant/tree/main/docs/adr).

## Reliability

### P1. FPM and Redis integration job in CI
Real-process tests now cover the CLI and queue worker half of the fail-stop path (exit status 70, no job
acknowledged). Still untested for real: the SIGKILL under PHP-FPM and Redis-backed sessions. Add a CI job
with PHP-FPM and Redis as services that asserts both.
*Risk:* slower, more flaky CI. *Benefit:* the remaining fail-stop path is tested for real.

### P2. Template and cluster statuses
Resource and operation statuses are enums with CHECK constraints and trigger-enforced transition tables.
Template (`ready`) and cluster (`active`) statuses are still free strings with a single value each. Give
them an enum and a CHECK only when a second state appears.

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
`RecoveryOperator` (≈280 lines) are cohesive transaction scripts. The transition tables did not expose a
natural seam in them (the writes stay conditional UPDATEs inside their transactions), so they are left
whole until a concrete change needs one of the halves.

## Tooling

### P9. Generated configuration schema
`packman config-schema` cannot express the `string|list<string>|null` union of `database_search_path`, so
the hand-written `packages/laravel/resources/schemas/config.schema.json` is kept; a test pins its keys,
facility keys, `runtime_profile` enum and defaults to `config/tenant.php` and `RuntimeProfile`. Switch to
generation once Packman supports unions.

### P10. Schemas for the other contracts
`ContextReference` has a JSON Schema checked against the class by a test. Archive manifests and receipts
have none; if external producers need them, write each schema with the same kind of parity test rather
than by hand alone.
