# Recovery

Recovery restores a tenant database from a verified archive, either back into the same logical resource
(`restore`) or into a new one (`clone`). It is an **operator** procedure: every step needs an explicit
`Admission`, and nothing reopens automatically.

Get the operator with `ProvisioningOwner::recoveryOperator()`. Recovery needs the `archives` store and a
`RecoveryAnchor` (`FileRecoveryAnchor` or your own implementation) passed to `PostgresFactory::owner()`;
without an anchor every step fails with `tenant.recovery_unsupported`.

## The recovery anchor

The anchor lives **outside** the catalog database, so a restored catalog backup cannot roll it back. It
holds the current recovery generation and the original receipts of every operation (`remember()`).
`tenant_pg_control.recovery_generation` and each database's marker must match it. A mismatch closes
admission: bindings fail and operations refuse to run until an operator reconciles.

## Steps

Read the target resource reference, incarnation, cluster ID and database name from the owner catalog
before admitting the plan. The example uses those values from a `ResourceSnapshot`.

```php
$operator = $owner->recoveryOperator();

$plan = $operator->admit(new RecoveryIntent(
    kind: RecoveryKind::Restore,         // or RecoveryKind::Clone
    archiveRef: $exportRef,
    archiveHash: $sha256,                // the archive's SHA-256, 64 hex characters
    targetResourceRef: $target->resourceRef,
    targetIncarnation: $target->incarnation,
    targetClusterId: $target->clusterId,
    targetDatabase: $target->databaseName,
    purpose: 'recovery:restore',
), $admission);

$generation = $operator->quarantine($plan, $admission);
// Restore the archive into $plan->intent->targetDatabase with your operator tool (pg_restore).
$recovery = $operator->complete($plan, $generation, $admission);
// Run your own checks, then:
$operator->reopen($recovery, $admission);
```

| Step | Does |
| --- | --- |
| `admit()` | Checks the anchor history and that the archive is verified and matches the hash. A restore must target the archived resource; a clone must target another one. Returns a `RecoveryPlan` with the operator checklist in `steps`. |
| `quarantine()` | Rechecks the plan, refuses while any lifecycle or provisioning operation is `accepted`, `running` or `unknown`, marks **every** live resource `quarantined`, then advances the anchor and the catalog generation. |
| *(operator)* | Stop workers and restore the archive into the frozen target database. |
| `complete()` | Under a physical fence, verifies that the restored marker equals the archived one, gives the resource a new incarnation and route revision, stamps the marker with the new generation, and verifies it through the runtime route. The resource stays `quarantined`. |
| `reopen()` | Requires admission for `recovery:reopen`, verifies the replacement again and moves the resource to `ready`. |

Other resources stay `quarantined` after a recovery. Reopen each one only after verifying it.

## Restoring the catalog itself

After you restore a backup of the catalog database, its generation is older than the anchor's. Call
`reconcileCatalogGeneration($anchor->generation(), $admission)` (purpose `recovery:catalog`). It checks
that the anchor's remembered history is complete in the catalog, refuses while restored operations are
unresolved, quarantines all live resources and records the anchor's generation. Missing history cannot
be waived (`tenant.retention_history_missing`).

## Rules

- Recovery never terminates backends, never recreates an uncertain target, and never trusts a catalog
  row over the anchor.
- A changed archive between `admit()` and `complete()` fails with `tenant.archive_unverified`.
- Any mismatch leaves the target `quarantined` (`tenant.resource_quarantined`); fix the cause and repeat
  the step.
