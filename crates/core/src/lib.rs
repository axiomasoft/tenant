//! Zero-IO Tenant binding, independent epochs, scope profile contract, and fail-closed validator.

use axioma_paritone_core::PrefixedUlid;
use serde::{Deserialize, Serialize};
use thiserror::Error;

/// Canonical tenant identifier validated to use prefix `ten_`.
#[derive(Debug, Clone, PartialEq, Eq, PartialOrd, Ord, Hash, Serialize, Deserialize)]
#[serde(transparent)]
pub struct TenantId(PrefixedUlid);

impl TenantId {
    /// Parse and validate a `ten_`-prefixed ULID.
    pub fn parse(raw: &str) -> Result<Self, TenantError> {
        let id = PrefixedUlid::parse(raw).map_err(|_| TenantError::ContextDenied {
            reason: "invalid_tenant_ulid".to_owned(),
        })?;
        if id.prefix() != "ten_" {
            return Err(TenantError::ContextDenied {
                reason: "expected_ten_prefix".to_owned(),
            });
        }
        Ok(Self(id))
    }

    /// Borrow the full `ten_...` string.
    #[must_use]
    pub fn as_str(&self) -> &str {
        self.0.as_str()
    }
}

/// Non-empty opaque subject reference (user, service, or system actor).
#[derive(Debug, Clone, PartialEq, Eq, Hash, Serialize, Deserialize)]
#[serde(transparent)]
pub struct SubjectRef(String);

impl SubjectRef {
    /// Construct a validated non-empty subject reference.
    pub fn new(raw: impl Into<String>) -> Result<Self, TenantError> {
        let s = raw.into();
        if s.trim().is_empty() {
            return Err(TenantError::ContextDenied {
                reason: "empty_subject_ref".to_owned(),
            });
        }
        Ok(Self(s))
    }

    /// Borrow the subject reference string.
    #[must_use]
    pub fn as_str(&self) -> &str {
        &self.0
    }
}

/// Non-empty opaque resource reference (database, installation, shard, or cell).
#[derive(Debug, Clone, PartialEq, Eq, Hash, Serialize, Deserialize)]
#[serde(transparent)]
pub struct ResourceRef(String);

impl ResourceRef {
    /// Construct a validated non-empty resource reference.
    pub fn new(raw: impl Into<String>) -> Result<Self, TenantError> {
        let s = raw.into();
        if s.trim().is_empty() {
            return Err(TenantError::ContextDenied {
                reason: "empty_resource_ref".to_owned(),
            });
        }
        Ok(Self(s))
    }

    /// Borrow the resource reference string.
    #[must_use]
    pub fn as_str(&self) -> &str {
        &self.0
    }
}

/// Non-empty operation purpose (e.g. `docs:read`, `billing:write`).
#[derive(Debug, Clone, PartialEq, Eq, Hash, Serialize, Deserialize)]
#[serde(transparent)]
pub struct Purpose(String);

impl Purpose {
    /// Construct a validated non-empty purpose.
    pub fn new(raw: impl Into<String>) -> Result<Self, TenantError> {
        let s = raw.into();
        if s.trim().is_empty() {
            return Err(TenantError::ContextDenied {
                reason: "empty_purpose".to_owned(),
            });
        }
        Ok(Self(s))
    }

    /// Borrow the purpose string.
    #[must_use]
    pub fn as_str(&self) -> &str {
        &self.0
    }
}

/// Explicit access mode separating read-only paths from mutating paths.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum AccessMode {
    /// Read-only access (transaction opened `READ ONLY`).
    Read,
    /// Read-write access (requires valid writer fence when enabled).
    Write,
}

/// Independent epoch/version domains — never conflated or cross-compared.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Default, Serialize, Deserialize)]
pub struct BindingEpochs {
    /// Router binding decision version (`bindingVersion`).
    pub binding_version: u64,
    /// Physical database placement fence epoch.
    pub placement_epoch: u64,
    /// Storage-side monotonic writer fence epoch.
    pub writer_epoch: u64,
    /// Authorization policy epoch.
    pub policy_epoch: u64,
    /// Optional staff/membership epoch.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub staff_epoch: Option<u64>,
    /// Optional recovery generation after failover/restore.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub recovery_generation: Option<u64>,
    /// Optional venue operational authority epoch (Airesto profile).
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub venue_authority_epoch: Option<u64>,
}

/// Canonical Tenant error codes (`spec/v1/errors.v1.json`).
#[derive(Debug, Clone, PartialEq, Eq, Error)]
pub enum TenantError {
    /// Admission denied prior to opening resource or publishing context.
    #[error("CONTEXT_DENIED: {reason}")]
    ContextDenied {
        /// Diagnostic reason code without PII.
        reason: String,
    },
    /// Binding decision version is stale or zero.
    #[error("STALE_BINDING: expected >= {expected}, observed {observed}")]
    StaleBinding {
        /// Minimum expected binding version.
        expected: u64,
        /// Observed binding version.
        observed: u64,
    },
    /// An independent epoch check failed (placement, writer, policy, staff, recovery, or venue).
    #[error("EPOCH_MISMATCH ({epoch}): expected >= {expected}, observed {observed}")]
    EpochMismatch {
        /// Name of the mismatched epoch domain.
        epoch: &'static str,
        /// Expected minimum epoch.
        expected: u64,
        /// Observed epoch.
        observed: u64,
    },
    /// Product scope profile failed validation.
    #[error("INVALID_SCOPE: {reason}")]
    InvalidScope {
        /// Diagnostic reason code without PII.
        reason: String,
    },
    /// Transaction dropped without explicit commit or rollback; connection must be discarded.
    #[error("TAINTED_CONNECTION: {reason}")]
    TaintedConnection {
        /// Diagnostic reason code without PII.
        reason: String,
    },
    /// Cleanup or frame restoration could not be verified.
    #[error("UNVERIFIED_CLEANUP: {reason}")]
    UnverifiedCleanup {
        /// Diagnostic reason code without PII.
        reason: String,
    },
}

impl TenantError {
    /// Canonical uppercase error code matching `spec/v1/errors.v1.json`.
    #[must_use]
    pub const fn code(&self) -> &'static str {
        match self {
            Self::ContextDenied { .. } => "CONTEXT_DENIED",
            Self::StaleBinding { .. } => "STALE_BINDING",
            Self::EpochMismatch { .. } => "EPOCH_MISMATCH",
            Self::InvalidScope { .. } => "INVALID_SCOPE",
            Self::TaintedConnection { .. } => "TAINTED_CONNECTION",
            Self::UnverifiedCleanup { .. } => "UNVERIFIED_CLEANUP",
        }
    }
}

/// Product-specific scope profile attached to a `TenantBinding`.
pub trait ScopeProfile: Clone + Send + Sync {
    /// Short stable profile identifier (e.g. `"aifina"`, `"airesto"`, `"billium"`).
    fn profile_name(&self) -> &'static str;

    /// Validate all product-specific invariants fail-closed.
    fn validate(&self) -> Result<(), TenantError>;
}

/// Minimal empty profile for pure core checks and generic consumers.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Default)]
pub struct EmptyScope;

impl ScopeProfile for EmptyScope {
    fn profile_name(&self) -> &'static str {
        "core"
    }

    fn validate(&self) -> Result<(), TenantError> {
        Ok(())
    }
}

/// Trusted immutable host binding carried into every scoped operation.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct TenantBinding<P: ScopeProfile> {
    /// Verified tenant identifier (`ten_...`).
    pub tenant_id: TenantId,
    /// Verified subject reference.
    pub subject_ref: SubjectRef,
    /// Target resource reference.
    pub resource_ref: ResourceRef,
    /// Declared operation purpose.
    pub purpose: Purpose,
    /// Read vs write access mode.
    pub mode: AccessMode,
    /// Expiration timestamp in Unix epoch seconds.
    pub valid_until_epoch_sec: i64,
    /// Independent epoch/version domains.
    pub epochs: BindingEpochs,
    /// Product-specific typed scope.
    pub scope: P,
}

/// PII-free audit decision produced by `BindingValidator`.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct AuditDecision {
    /// Whether admission succeeded.
    pub allowed: bool,
    /// Optional canonical uppercase error code.
    pub error_code: Option<String>,
    /// Profile identifier.
    pub profile: String,
    /// Binding decision version evaluated.
    pub binding_version: u64,
    /// Placement epoch evaluated.
    pub placement_epoch: u64,
    /// Writer epoch evaluated.
    pub writer_epoch: u64,
    /// Policy epoch evaluated.
    pub policy_epoch: u64,
}

/// Fail-closed validator for `TenantBinding` and independent epoch checks.
pub struct BindingValidator;

impl BindingValidator {
    /// Validate a binding against current wall-clock epoch seconds (fail-closed).
    pub fn validate<P: ScopeProfile>(
        binding: &TenantBinding<P>,
        now_epoch_sec: i64,
    ) -> Result<AuditDecision, TenantError> {
        if now_epoch_sec > binding.valid_until_epoch_sec {
            return Err(TenantError::ContextDenied {
                reason: "binding_expired".to_owned(),
            });
        }
        if binding.epochs.binding_version == 0 {
            return Err(TenantError::StaleBinding {
                expected: 1,
                observed: 0,
            });
        }
        binding.scope.validate()?;
        Ok(AuditDecision {
            allowed: true,
            error_code: None,
            profile: binding.scope.profile_name().to_owned(),
            binding_version: binding.epochs.binding_version,
            placement_epoch: binding.epochs.placement_epoch,
            writer_epoch: binding.epochs.writer_epoch,
            policy_epoch: binding.epochs.policy_epoch,
        })
    }

    /// Compare expected vs observed epochs independently (no cross-domain numeric comparison).
    pub fn check_epochs(
        expected: &BindingEpochs,
        observed: &BindingEpochs,
    ) -> Result<(), TenantError> {
        if observed.binding_version < expected.binding_version {
            return Err(TenantError::StaleBinding {
                expected: expected.binding_version,
                observed: observed.binding_version,
            });
        }
        check_one("placement_epoch", expected.placement_epoch, observed.placement_epoch)?;
        check_one("writer_epoch", expected.writer_epoch, observed.writer_epoch)?;
        check_one("policy_epoch", expected.policy_epoch, observed.policy_epoch)?;
        if let Some(exp) = expected.staff_epoch {
            check_one("staff_epoch", exp, observed.staff_epoch.unwrap_or(0))?;
        }
        if let Some(exp) = expected.recovery_generation {
            check_one(
                "recovery_generation",
                exp,
                observed.recovery_generation.unwrap_or(0),
            )?;
        }
        if let Some(exp) = expected.venue_authority_epoch {
            check_one(
                "venue_authority_epoch",
                exp,
                observed.venue_authority_epoch.unwrap_or(0),
            )?;
        }
        Ok(())
    }
}

fn check_one(epoch: &'static str, expected: u64, observed: u64) -> Result<(), TenantError> {
    if observed < expected {
        Err(TenantError::EpochMismatch {
            epoch,
            expected,
            observed,
        })
    } else {
        Ok(())
    }
}
