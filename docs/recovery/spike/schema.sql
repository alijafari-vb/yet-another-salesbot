CREATE TABLE manual_orders (
    tenant_id BIGINT UNSIGNED NOT NULL,
    id BIGINT UNSIGNED NOT NULL,
    debtor_id BIGINT UNSIGNED NOT NULL,
    billed BIGINT NOT NULL CHECK (billed > 0),
    PRIMARY KEY (tenant_id, id)
) ENGINE=InnoDB;

CREATE TABLE receipt_events (
    tenant_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    command_key VARBINARY(96) NOT NULL,
    amount BIGINT NOT NULL CHECK (amount > 0),
    reverses VARBINARY(96) NULL,
    posted_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (tenant_id, command_key),
    UNIQUE KEY unique_reversal (tenant_id, reverses),
    UNIQUE KEY order_events (tenant_id, order_id, command_key),
    CONSTRAINT receipt_order FOREIGN KEY (tenant_id, order_id)
        REFERENCES manual_orders (tenant_id, id),
    CONSTRAINT receipt_origin FOREIGN KEY (tenant_id, order_id, reverses)
        REFERENCES receipt_events (tenant_id, order_id, command_key)
) ENGINE=InnoDB;
