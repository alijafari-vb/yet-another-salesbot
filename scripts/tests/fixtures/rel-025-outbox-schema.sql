CREATE TABLE event_outbox (
    event_ref VARBINARY(128) NOT NULL,
    scope_kind VARBINARY(6) NOT NULL,
    tenant_ref VARBINARY(128) NOT NULL,
    store_ref VARBINARY(128) NOT NULL,
    aggregate_ref VARBINARY(128) NOT NULL,
    aggregate_sequence INT NOT NULL,
    envelope VARBINARY(2048) NOT NULL,
    PRIMARY KEY (event_ref),
    UNIQUE KEY outbox_aggregate_sequence (scope_kind, tenant_ref, store_ref, aggregate_ref, aggregate_sequence),
    CHECK (aggregate_sequence > 0),
    CHECK ((scope_kind = 'tenant' AND store_ref = '') OR (scope_kind = 'store' AND store_ref <> ''))
) ENGINE=InnoDB;

CREATE TABLE fixture_record (
    id VARBINARY(128) NOT NULL,
    revision INT NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB;
