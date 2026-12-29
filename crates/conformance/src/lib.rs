//! Cross-language conformance and storage isolation tests for Tenant.

#[cfg(test)]
mod tests {
    use axioma_tenant_core::{
        AccessMode, BindingEpochs, BindingValidator, EmptyScope, Purpose, ResourceRef, SubjectRef,
        TenantBinding, TenantId,
    };
    use axioma_tenant_pg::{FenceExpectation, GucBinder, TaintTracker, TenantTx};
    use axioma_tenant_sqlite::{begin_scoped, init_binding_meta};
    use serde::Deserialize;
    use sqlx::postgres::PgPoolOptions;
    use std::path::Path;
    use std::sync::Arc;

    #[derive(Deserialize)]
    struct BindingCase {
        id: String,
        now_epoch_sec: i64,
        tenant_id: String,
        subject_ref: String,
        resource_ref: String,
        purpose: String,
        mode: AccessMode,
        valid_until_epoch_sec: i64,
        epochs: BindingEpochs,
        expected: ExpectedDecision,
    }

    #[derive(Deserialize)]
    struct EpochCase {
        id: String,
        expected: BindingEpochs,
        observed: BindingEpochs,
        result: ExpectedDecision,
    }

    #[derive(Deserialize)]
    struct ExpectedDecision {
        allowed: bool,
        error_code: Option<String>,
    }

    struct TestBinder(&'static str, String);

    impl GucBinder for TestBinder {
        fn guc_pairs(&self) -> Vec<(&'static str, String)> {
            vec![(self.0, self.1.clone())]
        }
    }

    fn root() -> std::path::PathBuf {
        Path::new(env!("CARGO_MANIFEST_DIR"))
            .parent()
            .and_then(Path::parent)
            .unwrap()
            .to_path_buf()
    }

    #[test]
    fn binding_validation_vectors_match_golden() {
        let raw = std::fs::read_to_string(root().join("conformance/v1/binding_validation.json"))
            .unwrap();
        let cases: Vec<BindingCase> = serde_json::from_str(&raw).unwrap();
        assert_eq!(cases.len(), 6);
        for case in cases {
            let outcome = (|| {
                let binding = TenantBinding {
                    tenant_id: TenantId::parse(&case.tenant_id)?,
                    subject_ref: SubjectRef::new(case.subject_ref)?,
                    resource_ref: ResourceRef::new(case.resource_ref)?,
                    purpose: Purpose::new(case.purpose)?,
                    mode: case.mode,
                    valid_until_epoch_sec: case.valid_until_epoch_sec,
                    epochs: case.epochs,
                    scope: EmptyScope,
                };
                BindingValidator::validate(&binding, case.now_epoch_sec)
            })();
            match outcome {
                Ok(decision) => {
                    assert!(case.expected.allowed, "case {}", case.id);
                    assert!(decision.allowed);
                    assert_eq!(case.expected.error_code, None);
                }
                Err(err) => {
                    assert!(!case.expected.allowed, "case {} failed: {err}", case.id);
                    assert_eq!(
                        case.expected.error_code.as_deref(),
                        Some(err.code()),
                        "case {}",
                        case.id
                    );
                }
            }
        }
    }

    #[test]
    fn epoch_staleness_vectors_match_golden() {
        let raw = std::fs::read_to_string(root().join("conformance/v1/epochs_and_staleness.json"))
            .unwrap();
        let cases: Vec<EpochCase> = serde_json::from_str(&raw).unwrap();
        assert_eq!(cases.len(), 6);
        for case in cases {
            match BindingValidator::check_epochs(&case.expected, &case.observed) {
                Ok(()) => assert!(case.result.allowed, "case {}", case.id),
                Err(err) => {
                    assert!(!case.result.allowed, "case {} failed: {err}", case.id);
                    assert_eq!(
                        case.result.error_code.as_deref(),
                        Some(err.code()),
                        "case {}",
                        case.id
                    );
                }
            }
        }
    }

    #[test]
    fn sqlite_isolation_fences_stale_writer_and_blocks_write_in_read_mode() {
        let dir = tempfile::tempdir().unwrap();
        let db_path = dir.path().join("org_test.sqlite");
        let mut conn = rusqlite::Connection::open(&db_path).unwrap();
        let ten = TenantId::parse("ten_01ARZ3NDEKTSV4RRFFQ69G5FAV").unwrap();
        init_binding_meta(&mut conn, &ten, "org_01ARZ3NDEKTSV4RRFFQ69G5FAV", 5).unwrap();

        let stale = begin_scoped(
            &mut conn,
            &ten,
            "org_01ARZ3NDEKTSV4RRFFQ69G5FAV",
            4,
            AccessMode::Write,
        );
        assert_eq!(stale.unwrap_err().code(), "EPOCH_MISMATCH");

        let wrong_org = begin_scoped(&mut conn, &ten, "org_other", 5, AccessMode::Read);
        assert_eq!(wrong_org.unwrap_err().code(), "CONTEXT_DENIED");

        let tx = begin_scoped(
            &mut conn,
            &ten,
            "org_01ARZ3NDEKTSV4RRFFQ69G5FAV",
            5,
            AccessMode::Read,
        )
        .unwrap();
        assert!(tx.execute("CREATE TABLE forbidden(id INT)", []).is_err());
        drop(tx);

        let tx = begin_scoped(
            &mut conn,
            &ten,
            "org_01ARZ3NDEKTSV4RRFFQ69G5FAV",
            5,
            AccessMode::Write,
        )
        .unwrap();
        tx.execute("CREATE TABLE ok_table(id INT PRIMARY KEY)", [])
            .unwrap();
        tx.commit().unwrap();
    }

    #[tokio::test]
    async fn pg19_set_local_fencing_and_taint_on_drop() {
        let Ok(dsn) = std::env::var("TENANT_PG19_DSN") else {
            return;
        };
        let pool = PgPoolOptions::new()
            .max_connections(2)
            .connect(&dsn)
            .await
            .unwrap();
        let ten = TenantId::parse("ten_01ARZ3NDEKTSV4RRFFQ69G5FAV").unwrap();

        let init_sql = include_str!(
            "../../../migrations/pg19/001_tenant_placement_fence.sql"
        )
        .replace("__SCHEMA__", "public");
        sqlx::query(sqlx::AssertSqlSafe(init_sql.as_str()))
            .execute(&pool)
            .await
            .unwrap();
        sqlx::query(
            "INSERT INTO public.tnt_placement_fence (tenant_id, resource_ref, placement_epoch, writer_epoch, write_allowed) \
             VALUES ($1, 'res_a', 3, 5, true) ON CONFLICT (tenant_id, resource_ref) \
             DO UPDATE SET placement_epoch = 3, writer_epoch = 5, write_allowed = true",
        )
        .bind(ten.as_str())
        .execute(&pool)
        .await
        .unwrap();

        let binder = TestBinder("axioma.tenant_id", ten.as_str().to_owned());
        let ok_fence = FenceExpectation {
            schema: "public".to_owned(),
            resource_ref: "res_a".to_owned(),
            epochs: BindingEpochs {
                binding_version: 1,
                placement_epoch: 3,
                writer_epoch: 5,
                policy_epoch: 1,
                ..BindingEpochs::default()
            },
        };

        // 1. Valid write tx sets transaction-local GUC and clears on commit.
        let mut tx = TenantTx::begin(
            pool.acquire().await.unwrap(),
            &ten,
            AccessMode::Write,
            "public",
            &binder,
            Some(&ok_fence),
        )
        .await
        .unwrap();
        assert_eq!(
            tx.read_guc("axioma.tenant_id").await.unwrap().as_deref(),
            Some(ten.as_str())
        );
        tx.commit().await.unwrap();

        let leaked: Option<String> =
            sqlx::query_scalar("SELECT NULLIF(pg_catalog.current_setting('axioma.tenant_id', true), '')")
                .fetch_one(&pool)
                .await
                .unwrap();
        assert_eq!(leaked, None);

        // 2. Stale writer_epoch rejected fail-closed.
        let mut stale_fence = ok_fence.clone();
        stale_fence.epochs.writer_epoch = 4;
        let stale_err = TenantTx::begin(
            pool.acquire().await.unwrap(),
            &ten,
            AccessMode::Write,
            "public",
            &binder,
            Some(&stale_fence),
        )
        .await;
        assert_eq!(stale_err.err().unwrap().code(), "EPOCH_MISMATCH");

        // 3. Uncommitted Drop marks connection tainted and closes it instead of returning dirty.
        let tracker = Arc::new(TaintTracker::new());
        let tx = TenantTx::begin_tracked(
            pool.acquire().await.unwrap(),
            Arc::clone(&tracker),
            &ten,
            AccessMode::Read,
            "public",
            &binder,
            Some(&ok_fence),
        )
        .await
        .unwrap();
        drop(tx);
        assert!(tracker.is_tainted());
    }
}
