//! Local SQLite tenant isolation (`_axioma_binding_meta`, WAL, `BEGIN IMMEDIATE`, `query_only=1`).

use axioma_tenant_core::{AccessMode, TenantError, TenantId};
use rusqlite::{Connection, Transaction, TransactionBehavior, params};

const INIT_META_SQL: &str = include_str!("../../../migrations/sqlite/001_binding_meta.sql");

/// Initialize `_axioma_binding_meta` for a dedicated single-org SQLite database file.
pub fn init_binding_meta(
    conn: &mut Connection,
    tenant_id: &TenantId,
    org_id: &str,
    writer_epoch: i64,
) -> Result<(), TenantError> {
    if org_id.trim().is_empty() || writer_epoch < 1 {
        return Err(TenantError::InvalidScope {
            reason: "invalid_sqlite_binding_meta".to_owned(),
        });
    }
    conn.execute_batch("PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 5000;")
        .map_err(|e| TenantError::ContextDenied {
            reason: format!("sqlite_pragma_failed:{e}"),
        })?;
    let tx = conn
        .transaction_with_behavior(TransactionBehavior::Immediate)
        .map_err(|e| TenantError::ContextDenied {
            reason: format!("sqlite_begin_failed:{e}"),
        })?;
    tx.execute_batch(INIT_META_SQL)
        .map_err(|e| TenantError::ContextDenied {
            reason: format!("sqlite_init_meta_failed:{e}"),
        })?;
    tx.execute(
        "INSERT INTO _axioma_binding_meta (tenant_id, org_id, writer_epoch) VALUES (?1, ?2, ?3)
         ON CONFLICT(tenant_id, org_id) DO UPDATE SET writer_epoch = MAX(writer_epoch, excluded.writer_epoch)",
        params![tenant_id.as_str(), org_id, writer_epoch],
    )
    .map_err(|e| TenantError::ContextDenied {
        reason: format!("sqlite_upsert_meta_failed:{e}"),
    })?;
    tx.commit().map_err(|e| TenantError::ContextDenied {
        reason: format!("sqlite_commit_failed:{e}"),
    })
}

/// Open a scoped SQLite transaction verifying `_axioma_binding_meta` (`tenant_id`, `org_id`, `writer_epoch`).
/// Writes strictly use `BEGIN IMMEDIATE`; reads enforce `PRAGMA query_only = 1`.
pub fn begin_scoped<'c>(
    conn: &'c mut Connection,
    tenant_id: &TenantId,
    org_id: &str,
    expected_writer_epoch: u64,
    mode: AccessMode,
) -> Result<Transaction<'c>, TenantError> {
    let query_only = match mode {
        AccessMode::Read => "PRAGMA query_only = 1;",
        AccessMode::Write => "PRAGMA query_only = 0;",
    };
    conn.execute_batch(&format!("PRAGMA busy_timeout = 5000; {query_only}"))
        .map_err(|e| TenantError::ContextDenied {
            reason: format!("sqlite_pragma_failed:{e}"),
        })?;

    let behavior = match mode {
        AccessMode::Read => TransactionBehavior::Deferred,
        AccessMode::Write => TransactionBehavior::Immediate,
    };
    let tx = conn
        .transaction_with_behavior(behavior)
        .map_err(|e| TenantError::ContextDenied {
            reason: format!("sqlite_begin_failed:{e}"),
        })?;

    let live_epoch: Option<i64> = tx
        .query_row(
            "SELECT writer_epoch FROM _axioma_binding_meta WHERE tenant_id = ?1 AND org_id = ?2",
            params![tenant_id.as_str(), org_id],
            |row| row.get(0),
        )
        .ok();
    let Some(epoch) = live_epoch else {
        return Err(TenantError::ContextDenied {
            reason: "sqlite_binding_meta_mismatch".to_owned(),
        });
    };
    let live_u64 = u64::try_from(epoch).map_err(|_| TenantError::EpochMismatch {
        epoch: "writer_epoch",
        expected: 1,
        observed: 0,
    })?;
    if mode == AccessMode::Write && expected_writer_epoch < live_u64 {
        return Err(TenantError::EpochMismatch {
            epoch: "writer_epoch",
            expected: live_u64,
            observed: expected_writer_epoch,
        });
    }
    Ok(tx)
}
