-- Declarative schema for Tenant storage-side fencing (PostgreSQL 19).
CREATE TABLE tnt_placement_fence (
    tenant_id       TEXT        NOT NULL,
    resource_ref    TEXT        NOT NULL,
    placement_epoch BIGINT      NOT NULL CHECK (placement_epoch >= 1),
    writer_epoch    BIGINT      NOT NULL CHECK (writer_epoch >= 1),
    write_allowed   BOOLEAN     NOT NULL DEFAULT TRUE,
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (tenant_id, resource_ref)
);
