# PostgreSQL owner

`axiomasoft/tenant-postgres` creates and owns one PostgreSQL database per tenant resource. It clones
verified templates, keeps a pool of pending databases, stamps each database with a binding marker,
verifies that marker at runtime, and records every physical operation as a durable receipt.

Install it only when it is the **sole** owner of those databases. Never run two provisioners or marker
writers for the same resources.

## What the host supplies

| Input | Purpose |
| --- | --- |
| Catalog connection | A Laravel `Connection` to the owner's catalog database. All metadata lives here. |
| Runtime route | `Closure(object $resource): array`, the restricted connection settings the application uses for a resource. |
| Runtime role | The PostgreSQL role the application connects as. It must not be able to create databases or change markers. |
| `TemplateTrust` | Signed template integrity manifests and the keys that may sign them. |
| Template marker | The exact marker expected in the template database. |
| Database naming | `Closure(string $id): string`, your naming policy for new databases. |
| `RecoveryAnchor` | An independent, durable generation record outside the catalog backup, for example `FileRecoveryAnchor`. |
| `ArchiveStore` | Where exports are written and verified, for example `PgDumpArchiveStore`. Required for export and delete. |
| Retention policy | `Closure(string $kind, object $intent, object $resource): bool`, consulted before every export or delete. Absent means refused. |
| `Admission` | A fresh authorization callback, `Closure(string $purpose, string $target): bool`, passed to every call. |
| `ClusterRouteCatalog` | Optional. Management and runtime routes per cluster when there is more than one. |

Database and role names are allow-listed before any DDL runs: `[A-Za-z0-9_]`, at most 63 bytes.

## Install the catalog

Run the migrations in `PostgresSchema::migrationPath()` on the catalog connection. They create:
`tenant_pg_clusters`, `tenant_pg_templates`, `tenant_pg_resources`, `tenant_pg_operations`,
`tenant_pg_provision_attempts`, `tenant_pg_control`, `tenant_pg_lifecycle_operations` and
`tenant_pg_lifecycle_outbox` ([catalog reference](../reference/postgres-catalog)).

On a fresh catalog:

1. apply the migrations;
2. create the anchor in a private durable directory with `FileRecoveryAnchor::create($path)`;
3. insert `tenant_pg_control` row `id = 1` with the anchor's generation.

Never initialize over an existing catalog or a missing anchor to get past a recovery check.

Lock each golden template with `PostgresFactory::lockTemplate($connection, $templateDatabase,
$managementRole)`. It keeps the template connectable for the management role and closes it to runtime
roles.

## Compose the owner

```php
use Tenant\Postgres\{Admission, FileRecoveryAnchor, PgDumpArchiveStore, PostgresFactory};

$owner = PostgresFactory::owner(
    catalog: $catalog,
    connections: $app->make('db'),
    trust: $templateTrust,
    runtimeRoute: fn (object $resource): array => $routes->runtimeFor($resource),
    databaseNameFor: fn (string $id): string => 'tenant_'.str_replace('-', '', $id),
    runtimeRole: 'tenant_runtime',
    templateMarker: $templateMarker,
    archives: new PgDumpArchiveStore('/var/lib/tenant/archives', 'local-archive', $managementRoute, '/usr/bin/pg_dump'),
    anchor: new FileRecoveryAnchor('/var/lib/tenant/anchor.json'),
    retentionPolicy: fn (string $kind, object $intent, object $resource): bool => $policy->allows($kind, $intent, $resource),
);
```

`owner()` returns a `ProvisioningOwner`, which implements `PostgresLifecycle`:

| Method | Does |
| --- | --- |
| `claim(ProvisionIntent, OperationKey, Admission)` | Allocates a pooled database or clones the template, stamps the marker, and returns a receipt. |
| `queryOperation(OperationRef, Admission)` | Reads the original receipt. |
| `reconcile(OperationRef, Admission)` | Settles an `unknown` operation once its original backend is provably gone. |
| `cancelIntent(OperationRef, Admission)` | Records a durable cancellation request. |
| `requestExport(ExportIntent, OperationKey, Admission)` / `queryExport(ExportRef, Admission)` | Archives a resource and reports its `ExportState` (`Ready` once the archive is verified). |
| `requestDelete(DeleteIntent, OperationKey, Admission)` | Drops a database after a verified export. |
| `dropUnactivated($resourceRef, $incarnation, $claimKey, $admission, $expectedDatabaseOid = null)` | Compensates a provisioned database that was never activated. Pass the original database OID when the database still exists. |
| `admitRecovery(RecoveryIntent, Admission)` | Returns an operator-only `RecoveryPlan`; see [Recovery](../advanced/recovery). |

## Receipts and idempotency

Every effect is keyed by an `OperationKey` (namespace and key, `[A-Za-z0-9][A-Za-z0-9._:-]*`, at most 128
bytes each). Repeating a call with the same key and the same intent returns the original receipt; the same
key with a different intent fails with `tenant.idempotency_conflict`.

An `OperationReceipt` carries the operation ID, intent digest, resource reference, incarnation, attempt
generation, receipt version and two enums:

| `status` (`OperationStatus`) | Meaning |
| --- | --- |
| `Accepted` | Recorded; no physical effect has started. |
| `Running` | The effect is in progress. |
| `Succeeded` | The effect completed and was observed. |
| `Cancelled` | A cancellation was honoured; see `observedEffect` for what physically happened. |
| `Unknown` | The outcome could not be observed. It blocks other writers until reconciled. |

`observedEffect` (`ObservedEffect`) is `None`, `Archived`, `Dropped`, `Quarantined`, `Verified` or
`VerifiedPool`. The catalog enforces both vocabularies with CHECK constraints.

A failure that is not one of the owner's typed errors becomes `tenant.operation_unknown` for effects and
`tenant.unavailable` for queries. Treat `unknown` as "do not retry blindly": call `reconcile()`.

## Runtime verification

For the `laravel-pg-database` profile, bind the verifier the application uses at request time:

```php
$this->app->singleton(RuntimeConnectionVerifier::class, fn () => PostgresFactory::runtimeVerifier(
    trustedKeys: ['route-key-1' => $base64urlEd25519PublicKey],
));
```

`RuntimePostgresBindingVerifier` checks a signed route descriptor and the `public.tenant_binding` marker in
the tenant database. It makes no catalog query and takes no advisory lock, and it refuses persistent PDO
connections.

`PostgresFactory::bindings($catalog, $runtimeRoute, $anchor)` returns `ResourceBindings` for
management code: `resolve($resourceRef)` verifies the catalog row, the anchor and the physical marker.
Its routes are process-local; never serialize them or treat a resource reference as admission.

## Safety rules

- Physical effects run outside metadata transactions, under a same-session advisory fence on the target.
  DDL uses the pinned PDO directly, so a lost reply is not retried by the framework.
- `Running` and `Unknown` operations block other writers. Reconciliation requires the original backend
  PID **and** its start time to be gone, even if the advisory lock has disappeared.
- An unproven outcome stays quarantined. The owner never terminates an arbitrary backend or recreates an
  uncertain target.
- Cancellation is a request, not a rollback: a late `DROP` that is observed still records the original
  tombstone with a cancelled receipt and `observedEffect = Dropped`. A cancelled export never becomes ready.
- `PgDumpArchiveStore` writes custom-format archives and their manifest under a private directory with
  the configured absolute `pg_dump`. Use a client that matches the server version. Receipts contain only
  safe references, never paths, DSNs or signed URLs.
- Readiness grants no commercial right; trial, grace and retention decisions stay with the host.
