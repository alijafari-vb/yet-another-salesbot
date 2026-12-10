CREATE TABLE event_inbox (
    consumer_ref VARBINARY(128) NOT NULL,
    event_ref VARBINARY(128) NOT NULL,
    envelope VARBINARY(2048) NOT NULL,
    PRIMARY KEY (consumer_ref, event_ref)
) ENGINE=InnoDB;

CREATE TABLE fixture_projection (
    consumer_ref VARBINARY(128) NOT NULL,
    scope_kind VARBINARY(6) NOT NULL,
    tenant_ref VARBINARY(128) NOT NULL,
    store_ref VARBINARY(128) NOT NULL,
    aggregate_ref VARBINARY(128) NOT NULL,
    revision INT NOT NULL,
    enabled BOOLEAN NOT NULL,
    applications INT NOT NULL,
    PRIMARY KEY (consumer_ref, scope_kind, tenant_ref, store_ref, aggregate_ref),
    CHECK (revision > 0),
    CHECK ((scope_kind = 'tenant' AND store_ref = '') OR (scope_kind = 'store' AND store_ref <> ''))
) ENGINE=InnoDB;
