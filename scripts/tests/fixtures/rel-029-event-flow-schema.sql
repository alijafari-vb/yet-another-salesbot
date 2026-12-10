CREATE TABLE fixture_published (
    event_ref VARBINARY(128) NOT NULL,
    revision INT NOT NULL,
    PRIMARY KEY (event_ref),
    CHECK (revision > 0)
) ENGINE=InnoDB;

CREATE TABLE fixture_applied (
    applied_index INT NOT NULL AUTO_INCREMENT,
    consumer_ref VARBINARY(128) NOT NULL,
    event_ref VARBINARY(128) NOT NULL,
    observed_sequence INT NOT NULL,
    revision INT NOT NULL,
    enabled BOOLEAN NOT NULL,
    PRIMARY KEY (applied_index),
    CHECK (observed_sequence > 0),
    CHECK (revision > 0)
) ENGINE=InnoDB;
