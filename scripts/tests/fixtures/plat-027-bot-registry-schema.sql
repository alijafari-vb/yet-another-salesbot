CREATE TABLE fixture_bot_registry (
    tenant_ref VARBINARY(255) NOT NULL,
    store_ref VARBINARY(255) NOT NULL,
    bot_ref VARBINARY(128) NOT NULL,
    revision VARBINARY(128) NOT NULL,
    PRIMARY KEY (tenant_ref, store_ref, bot_ref)
) ENGINE=InnoDB;
