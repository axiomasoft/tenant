# Errors

Every Tenant failure is a `Tenant\Exceptions\TenantFailure` with a stable reason. The reason maps to one
`Tenant\Errors\Enums\TenantErrorCode`, which Packman renders as an RFC 9457 problem
(`TenantProblemDefinitions` registers the catalogue). Match on the code or the exception class, never on
the message.

```php
try {
    $runtime->run($selection, $purpose, $work);
} catch (TenantFailure $failure) {
    $code = TenantErrorCode::fromReason($failure->reason());
    $code->defaultStatus();   // HTTP status
    $code->isRetryable();     // safe to retry later
    $failure->causes();       // underlying throwables, for logs only
}
```

`ContextRestoreFailed`, `RuntimePoisoned` and `FrameLeak` mean the process can no longer be trusted. Let
the boundary stop it; do not retry in the same process.

## Catalogue

| Code | Category | HTTP | Retry | Exception | Title |
| --- | --- | --- | --- | --- | --- |
| `tenant.missing` | Authorization | 403 |  | `ScopeRequired` | Tenant isolation scope is required. |
| `tenant.denied` | Authorization | 403 |  | `ContextDenied` | Tenant isolation context denied. |
| `tenant.unavailable` | Unavailable | 503 | yes | `ContextUnavailable`, `ClaimUnavailable`, `PoolExhausted` | Tenant isolation resource is unavailable. |
| `tenant.stale_incarnation` | Conflict | 409 |  | `StaleIncarnation` | Tenant resource incarnation is stale. |
| `tenant.stale_route` | Conflict | 409 | yes | `StaleRoute` | Tenant route revision is stale. |
| `tenant.binding_mismatch` | Conflict | 409 |  | `BindingMismatch` | Tenant binding proof mismatch. |
| `tenant.unsupported_profile` | Unsupported | 422 |  | `UnsupportedProfile` | Unsupported isolation profile. |
| `tenant.unsupported_version` | Unsupported | 422 |  | `TenantFailure` | Unsupported tenant context wire version. |
| `tenant.unsupported_extension` | Unsupported | 422 |  | `UnsupportedExtension` | Unsupported tenant context extension. |
| `tenant.invalid_reference` | Validation | 422 |  | `TenantFailure` | Invalid tenant context reference. |
| `tenant.untrusted_producer` | Authorization | 403 |  | `TenantFailure` | Untrusted tenant context producer. |
| `tenant.selection_lost` | NotFound | 404 |  | `SelectionLost` | Selected product reference is lost. |
| `tenant.switch_failed` | Internal | 500 |  | `ContextSwitchFailed` | Tenant context switch failed. |
| `tenant.restore_failed` | Internal | 500 |  | `ContextRestoreFailed` | Tenant context restore failed. |
| `tenant.runtime_poisoned` | Internal | 500 |  | `RuntimePoisoned` | Tenant runtime is poisoned. |
| `tenant.transition_in_progress` | Conflict | 409 | yes | `ContextTransitionInProgress` | Tenant context transition is in progress. |
| `tenant.invalid_frame_token` | Validation | 422 |  | `InvalidFrameToken` | Invalid tenant frame token. |
| `tenant.concurrent_entry` | Conflict | 409 | yes | `ConcurrentEntry` | Concurrent tenant runtime entry refused. |
| `tenant.stale_handle` | Conflict | 409 |  | `StaleHandle` | Tenant facility handle is stale. |
| `tenant.open_resource` | Conflict | 409 | yes | `OpenResource` | Open tracked resource blocks transition. |
| `tenant.frame_leak` | Internal | 500 |  | `FrameLeak` | Unclosed tenant frame or stream leaked. |
| `tenant.unsupported_capability` | Unsupported | 422 |  | `TenantFailure` | Unsupported tenant capability. |
| `tenant.facility_configuration` | Internal | 500 |  | `TenantFailure` | Invalid tenant facility configuration. |
| `tenant.duplicate_implementation` | Conflict | 409 |  | `TenantFailure` | Duplicate participant implementation identifier. |
| `tenant.exclusive_slot_conflict` | Conflict | 409 |  | `TenantFailure` | Exclusive composition slot conflict. |
| `tenant.replacement_target_missing` | NotFound | 404 |  | `TenantFailure` | Composition replacement target is missing. |
| `tenant.replacement_incompatible` | Conflict | 409 |  | `TenantFailure` | Composition replacement is incompatible. |
| `tenant.replacement_conflict` | Conflict | 409 |  | `TenantFailure` | Conflicting composition replacements. |
| `tenant.missing_dependency` | Validation | 422 |  | `TenantFailure` | Missing required composition dependency. |
| `tenant.ambiguous_capability` | Conflict | 409 |  | `TenantFailure` | Ambiguous capability provider. |
| `tenant.dependency_cycle` | Conflict | 409 |  | `TenantFailure` | Composition dependency cycle detected. |
| `tenant.incompatible_spi` | Unsupported | 422 |  | `TenantFailure` | Incompatible tenant SPI version. |
| `tenant.composition_frozen` | Conflict | 409 |  | `TenantFailure` | Tenant composition is frozen. |
| `tenant.invalid_stage_order` | Validation | 422 |  | `TenantFailure` | Invalid composition stage ordering. |
| `tenant.observer_failed` | Internal | 500 |  | `TenantFailure` | Tenant runtime observer failed. |
| `tenant.diagnostic_failed` | Internal | 500 |  | `TenantFailure` | Tenant diagnostic sink failed. |
| `tenant.identity_encoding_unsupported` | Unsupported | 422 |  | `TenantFailure` | Unsupported tenant identity encoding. |
| `tenant.idempotency_conflict` | Conflict | 409 |  | `IdempotencyConflict`, `ClaimConflict` | Operation idempotency conflict. |
| `tenant.operation_unknown` | Unavailable | 503 |  | `OperationUnknown` | Physical operation outcome is unknown. |
| `tenant.recovery_unsupported` | Unsupported | 422 |  | `RecoveryUnsupported` | Physical recovery is unsupported. |
| `tenant.resource_quarantined` | Conflict | 409 |  | `ResourceQuarantined` | Physical resource is quarantined. |
| `tenant.archive_unverified` | Conflict | 409 |  | `ArchiveUnverified` | Archive integrity verification failed. |
| `tenant.retention_history_missing` | NotFound | 404 |  | `RetentionHistoryMissing` | Retention operation history is missing. |
| `tenant.original_operation_missing` | NotFound | 404 |  | `OriginalOperationMissing` | Original operation receipt is missing. |

Namespaces: `ScopeRequired`, `ContextDenied`, `ContextUnavailable`, `ContextSwitchFailed`,
`ContextRestoreFailed`, `ContextTransitionInProgress`, `SelectionLost`, `UnsupportedProfile` and
`UnsupportedExtension` are in `Tenant\Exceptions\Context`; `RuntimePoisoned`, `FrameLeak`,
`InvalidFrameToken`, `ConcurrentEntry`, `StaleHandle` and `OpenResource` in `Tenant\Exceptions\Runtime`;
`BindingMismatch`, `StaleIncarnation` and `StaleRoute` in `Tenant\Exceptions\Verification`.
`ClaimUnavailable`, `PoolExhausted` and `ClaimConflict` are in `Tenant\Postgres\Exceptions\Claim`. The
PostgreSQL owner's lifecycle errors (`IdempotencyConflict`, `OperationUnknown`, `RecoveryUnsupported`,
`ResourceQuarantined`, `ArchiveUnverified`, `RetentionHistoryMissing`, `OriginalOperationMissing`) are in
`Tenant\Postgres\Exceptions` and ship with `axiomasoft/tenant-postgres`. Codes without a dedicated class are thrown
as `TenantFailure` with that reason.
