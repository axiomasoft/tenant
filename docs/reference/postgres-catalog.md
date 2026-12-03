# PostgreSQL catalog

The tables below are created by the migrations in `Tenant\Postgres\PostgresSchema::migrationPath()`.
Only `axiomasoft/tenant-postgres` writes to them. Treat them as internal: read receipts through
`ProvisioningOwner`, not with SQL.

| Table | Holds |
| --- | --- |
| `tenant_pg_clusters` | Database servers: `status` (`active` clusters receive new databases), template version, `database_count` and `capacity`. |
| `tenant_pg_templates` | Template databases: version, `status` (`ready` templates can be cloned), database name and schema hash. |
| `tenant_pg_resources` | One row per resource: cluster, template version, `status`, `resource_ref`, `incarnation`, `database_name`, `route_revision`, `recovery_generation`, sign-up key and digest, `capacity_released`, `deleted_at`. |
| `tenant_pg_operations` | Claim receipts keyed by `key_hash`: intent digest, resource, `status`, `attempt_generation`, `receipt_version`, `observed_effect`. |
| `tenant_pg_provision_attempts` | Template clone attempts: cluster, template, manifest hash, target database, `status`, `observed_effect`, `cancel_requested`. |
| `tenant_pg_control` | Row `id = 1` with the catalog's `recovery_generation`, which must match the external anchor. |
| `tenant_pg_lifecycle_operations` | Export, delete and unactivated-drop operations: kind, purpose, target, `status`, `observed_effect`, `cancel_requested`, export reference and manifest, and the original backend PID, backend start time and database OID. |
| `tenant_pg_lifecycle_outbox` | One row per final lifecycle receipt: resource, incarnation, effect and receipt version. |

Run the catalog migrations on the existing catalog connection to upgrade in place. The status migration
normalizes the legacy resource status `active` to `ready`. Any other unknown status or effect stops the
migration transaction. Review the affected rows before retrying.

## Status values

In `tenant_pg_operations`, `tenant_pg_provision_attempts` and `tenant_pg_lifecycle_operations`, `status`
is one of `accepted`, `running`, `succeeded`, `cancelled`, `unknown`, and `observed_effect` one of `none`,
`archived`, `dropped`, `quarantined`, `verified`, `verified_pool`. CHECK constraints enforce both lists,
which are the values of `OperationStatus` and `ObservedEffect`.

`tenant_pg_resources.status` is one of `provisioning` (allocated or being claimed), `pending` (a verified
pooled clone), `ready` (claimed and verified), `exporting`, `exported`, `deleting`, `deleted`,
`quarantined` and `recovering`, enforced by a CHECK constraint. Ordinary binding resolution admits only
`ready`; export and delete may start from `ready`, `exporting` or `exported`.

`tenant_pg_lifecycle_outbox.effect` uses the `observed_effect` vocabulary and has the same CHECK.

### Allowed status changes

A status may only change along the edges below; the database rejects anything else with SQLSTATE `23514`
(`Illegal status transition`). Writing the current value again is always allowed. The edges are defined by
`ResourceStatus::next()` and `OperationStatus::next()` and enforced by triggers created in the last
migration, so a bug or a manual `UPDATE` cannot, for example, reopen a settled receipt or turn a `deleted`
resource into `ready`.

```mermaid
stateDiagram-v2
    [*] --> provisioning
    provisioning --> pending
    pending --> provisioning: claimed
    provisioning --> ready: activated
    ready --> exporting
    exporting --> exported
    exported --> exporting
    ready --> deleting
    exporting --> deleting
    exported --> deleting
    provisioning --> deleting: unactivated drop
    deleting --> deleted
    quarantined --> exported: verified archive
    quarantined --> deleted: verified drop
    quarantined --> ready: reopen
    quarantined --> recovering
    deleted --> recovering
    recovering --> quarantined
    deleted --> quarantined
```

Any non-terminal resource state may also move to `quarantined` when its outcome cannot be proven.

Operations: `accepted` → `running` or `cancelled`; `running` → `succeeded`, `cancelled` or `unknown`;
`unknown` → `running` (resumed), `succeeded` or `cancelled`. `succeeded` and `cancelled` never change.

## The tenant database marker

Every provisioned database contains `public.tenant_binding` with one row: `protocol`
(`tenant.binding/1`), `owner_id` (`tenant-postgres`), `resource_ref`, `incarnation` and
`recovery_generation`. The runtime role can read it but not change it. Verifiers compare it with the
expected binding before the database is used.
