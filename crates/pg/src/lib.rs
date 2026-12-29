//! PostgreSQL 19 transaction-local tenant isolation (`SET LOCAL`, `NULLIF`, fencing, taint-on-drop).

use axioma_tenant_core::{AccessMode, BindingEpochs, TenantError, TenantId};
use sqlx::{AssertSqlSafe, Executor, PgConnection, Postgres, pool::PoolConnection, query, query_scalar};
use std::ops::{Deref, DerefMut};
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};

/// Product-specific GUC binder executed as the first transaction-local statement after `BEGIN`.
pub trait GucBinder: Send + Sync {
    /// Ordered `(guc_name, value)` pairs bound strictly via `set_config(name, value, true)`.
    fn guc_pairs(&self) -> Vec<(&'static str, String)>;
}

/// Optional storage-side fence configuration against `tnt_placement_fence`.
#[derive(Debug, Clone)]
pub struct FenceExpectation {
    /// Target schema containing `tnt_placement_fence` (e.g. `"public"`).
    pub schema: String,
    /// Resource reference key.
    pub resource_ref: String,
    /// Required minimum placement and writer epochs.
    pub epochs: BindingEpochs,
}

/// Shared flag recording whether an active transaction was dropped without explicit commit/rollback.
#[derive(Debug, Default)]
pub struct TaintTracker(AtomicBool);

impl TaintTracker {
    /// Create a clean tracker.
    #[must_use]
    pub fn new() -> Self {
        Self(AtomicBool::new(false))
    }

    /// Returns `true` if a `TenantTx` was dropped uncommitted.
    #[must_use]
    pub fn is_tainted(&self) -> bool {
        self.0.load(Ordering::Acquire)
    }

    /// Mark the connection as tainted.
    pub fn mark_tainted(&self) {
        self.0.store(true, Ordering::Release);
    }
}

/// Transaction guard that binds transaction-local GUCs, optionally enforces `tnt_placement_fence`,
/// and marks the connection tainted if dropped without explicit `commit().await` or `rollback().await`.
pub struct TenantTx {
    conn: Option<PoolConnection<Postgres>>,
    taint: Arc<TaintTracker>,
    completed: bool,
    mode: AccessMode,
}

impl TenantTx {
    /// Begin a new PostgreSQL transaction on a pooled connection, bind transaction-local GUCs,
    /// pin `search_path` with `pg_temp` last, and optionally verify `tnt_placement_fence`.
    pub async fn begin<B: GucBinder>(
        mut conn: PoolConnection<Postgres>,
        tenant_id: &TenantId,
        mode: AccessMode,
        search_path: &str,
        binder: &B,
        fence: Option<&FenceExpectation>,
    ) -> Result<Self, TenantError> {
        let taint = Arc::new(TaintTracker::new());
        Self::begin_with_tracker(&mut conn, tenant_id, mode, search_path, binder, fence).await?;
        Ok(Self {
            conn: Some(conn),
            taint,
            completed: false,
            mode,
        })
    }

    /// Variant accepting an external `Arc<TaintTracker>` so callers can observe cancel-drop taint.
    pub async fn begin_tracked<B: GucBinder>(
        mut conn: PoolConnection<Postgres>,
        taint: Arc<TaintTracker>,
        tenant_id: &TenantId,
        mode: AccessMode,
        search_path: &str,
        binder: &B,
        fence: Option<&FenceExpectation>,
    ) -> Result<Self, TenantError> {
        Self::begin_with_tracker(&mut conn, tenant_id, mode, search_path, binder, fence).await?;
        Ok(Self {
            conn: Some(conn),
            taint,
            completed: false,
            mode,
        })
    }

    async fn begin_with_tracker<B: GucBinder>(
        conn: &mut PgConnection,
        tenant_id: &TenantId,
        mode: AccessMode,
        search_path: &str,
        binder: &B,
        fence: Option<&FenceExpectation>,
    ) -> Result<(), TenantError> {
        if search_path.is_empty()
            || !search_path
                .bytes()
                .all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || matches!(b, b'_' | b',' | b' '))
        {
            return Err(TenantError::InvalidScope {
                reason: "invalid_search_path".to_owned(),
            });
        }

        let begin_sql = match mode {
            AccessMode::Read => "BEGIN READ ONLY",
            AccessMode::Write => "BEGIN READ WRITE",
        };
        conn.execute(begin_sql)
            .await
            .map_err(|e| TenantError::ContextDenied {
                reason: format!("begin_failed:{e}"),
            })?;

        let result: Result<(), TenantError> = async {
            let safe_path = format!("{search_path}, pg_temp");
            query("SELECT pg_catalog.set_config('search_path', $1, true)")
                .bind(safe_path)
                .execute(&mut *conn)
                .await
                .map_err(|e| TenantError::ContextDenied {
                    reason: format!("set_search_path_failed:{e}"),
                })?;

            for (name, val) in binder.guc_pairs() {
                query("SELECT pg_catalog.set_config($1, $2, true)")
                    .bind(name)
                    .bind(val)
                    .execute(&mut *conn)
                    .await
                    .map_err(|e| TenantError::InvalidScope {
                        reason: format!("set_guc_failed:{name}:{e}"),
                    })?;
            }

            if let Some(exp) = fence {
                verify_fence(&mut *conn, tenant_id, mode, exp).await?;
            }
            Ok(())
        }
        .await;

        if let Err(err) = result {
            let _ = conn.execute("ROLLBACK").await;
            return Err(err);
        }
        Ok(())
    }

    /// Returns the transaction access mode.
    #[must_use]
    pub const fn mode(&self) -> AccessMode {
        self.mode
    }

    /// Read a transaction-local GUC safely via `NULLIF(current_setting($1, true), '')`.
    pub async fn read_guc(&mut self, name: &str) -> Result<Option<String>, TenantError> {
        let conn = self.conn_mut()?;
        query_scalar("SELECT NULLIF(pg_catalog.current_setting($1, true), '')")
            .bind(name)
            .fetch_one(&mut **conn)
            .await
            .map_err(|e| TenantError::ContextDenied {
                reason: format!("read_guc_failed:{e}"),
            })
    }

    /// Commit the transaction cleanly and return the underlying connection to the pool.
    pub async fn commit(mut self) -> Result<(), TenantError> {
        let mut conn = self.take_conn()?;
        conn.execute("COMMIT")
            .await
            .map_err(|e| TenantError::ContextDenied {
                reason: format!("commit_failed:{e}"),
            })?;
        self.completed = true;
        Ok(())
    }

    /// Roll back the transaction cleanly and return the underlying connection to the pool.
    pub async fn rollback(mut self) -> Result<(), TenantError> {
        let mut conn = self.take_conn()?;
        conn.execute("ROLLBACK")
            .await
            .map_err(|e| TenantError::ContextDenied {
                reason: format!("rollback_failed:{e}"),
            })?;
        self.completed = true;
        Ok(())
    }

    fn conn_mut(&mut self) -> Result<&mut PoolConnection<Postgres>, TenantError> {
        self.conn
            .as_mut()
            .ok_or_else(|| TenantError::TaintedConnection {
                reason: "tx_already_closed".to_owned(),
            })
    }

    fn take_conn(&mut self) -> Result<PoolConnection<Postgres>, TenantError> {
        self.conn
            .take()
            .ok_or_else(|| TenantError::TaintedConnection {
                reason: "tx_already_closed".to_owned(),
            })
    }
}

impl Deref for TenantTx {
    type Target = PgConnection;

    fn deref(&self) -> &Self::Target {
        match self.conn.as_deref() {
            Some(c) => c,
            None => unreachable_conn_error(),
        }
    }
}

impl DerefMut for TenantTx {
    fn deref_mut(&mut self) -> &mut Self::Target {
        match self.conn.as_deref_mut() {
            Some(c) => c,
            None => unreachable_conn_error(),
        }
    }
}

#[allow(clippy::panic)]
fn unreachable_conn_error() -> ! {
    panic!("TenantTx accessed after close")
}

impl Drop for TenantTx {
    fn drop(&mut self) {
        if !self.completed {
            self.taint.mark_tainted();
            // Detach the pooled connection so sqlx closes it instead of returning it dirty to pool.
            if let Some(mut conn) = self.conn.take() {
                conn.close_on_drop();
            }
        }
    }
}

async fn verify_fence(
    conn: &mut PgConnection,
    tenant_id: &TenantId,
    mode: AccessMode,
    exp: &FenceExpectation,
) -> Result<(), TenantError> {
    if exp.schema.is_empty()
        || !exp
            .schema
            .bytes()
            .all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || b == b'_')
    {
        return Err(TenantError::InvalidScope {
            reason: "invalid_fence_schema".to_owned(),
        });
    }
    let sql = format!(
        "SELECT placement_epoch, writer_epoch, write_allowed \
         FROM {}.tnt_placement_fence \
         WHERE tenant_id = $1 AND resource_ref = $2",
        exp.schema
    );
    let row: Option<(i64, i64, bool)> = sqlx::query_as(AssertSqlSafe(sql.as_str()))
        .bind(tenant_id.as_str())
        .bind(&exp.resource_ref)
        .fetch_optional(&mut *conn)
        .await
        .map_err(|e| TenantError::ContextDenied {
            reason: format!("fence_query_failed:{e}"),
        })?;
    let Some((live_placement, live_writer, write_allowed)) = row else {
        return Err(TenantError::ContextDenied {
            reason: "fence_row_missing".to_owned(),
        });
    };
    let live_placement_u64 = u64::try_from(live_placement).map_err(|_| TenantError::EpochMismatch {
        epoch: "placement_epoch",
        expected: exp.epochs.placement_epoch,
        observed: 0,
    })?;
    let live_writer_u64 = u64::try_from(live_writer).map_err(|_| TenantError::EpochMismatch {
        epoch: "writer_epoch",
        expected: exp.epochs.writer_epoch,
        observed: 0,
    })?;
    if exp.epochs.placement_epoch < live_placement_u64 {
        return Err(TenantError::EpochMismatch {
            epoch: "placement_epoch",
            expected: live_placement_u64,
            observed: exp.epochs.placement_epoch,
        });
    }
    if mode == AccessMode::Write {
        if !write_allowed {
            return Err(TenantError::ContextDenied {
                reason: "placement_write_fenced".to_owned(),
            });
        }
        if exp.epochs.writer_epoch < live_writer_u64 {
            return Err(TenantError::EpochMismatch {
                epoch: "writer_epoch",
                expected: live_writer_u64,
                observed: exp.epochs.writer_epoch,
            });
        }
    }
    Ok(())
}
