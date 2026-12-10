CREATE TABLE quote_snapshot (
    tenant_ref VARBINARY(191) NOT NULL,
    store_ref VARBINARY(191) NOT NULL,
    quote_ref VARBINARY(191) NOT NULL,
    snapshot BLOB NOT NULL,
    PRIMARY KEY (tenant_ref, store_ref, quote_ref)
) ENGINE=InnoDB;
