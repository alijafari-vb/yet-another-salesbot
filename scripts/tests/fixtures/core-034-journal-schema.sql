CREATE TABLE journal_entry (
    tenant_ref VARBINARY(191) NOT NULL,
    store_ref VARBINARY(191) NOT NULL,
    entry_ref VARBINARY(191) NOT NULL,
    entry BLOB NOT NULL,
    PRIMARY KEY (tenant_ref, store_ref, entry_ref)
) ENGINE=InnoDB;
