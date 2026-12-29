CREATE TABLE IF NOT EXISTS _axioma_binding_meta (
    tenant_id    TEXT    NOT NULL,
    org_id       TEXT    NOT NULL,
    writer_epoch INTEGER NOT NULL CHECK (writer_epoch >= 1),
    PRIMARY KEY (tenant_id, org_id)
) STRICT;
