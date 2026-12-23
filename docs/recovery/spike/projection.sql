CREATE TABLE recovery_subscription_owner (
    tenant_id BIGINT UNSIGNED NOT NULL,
    subscription_id VARBINARY(32) NOT NULL,
    owner_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (tenant_id, subscription_id)
) ENGINE=InnoDB;

CREATE TABLE recovery_legacy_order (
    tenant_id BIGINT UNSIGNED NOT NULL,
    order_id VARBINARY(32) NOT NULL,
    subscription_id VARBINARY(32) NOT NULL,
    source_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (tenant_id, order_id),
    UNIQUE KEY one_source_order (order_id),
    FOREIGN KEY (tenant_id, order_id) REFERENCES manual_orders (tenant_id, id),
    FOREIGN KEY (tenant_id, subscription_id) REFERENCES recovery_subscription_owner (tenant_id, subscription_id)
) ENGINE=InnoDB;
