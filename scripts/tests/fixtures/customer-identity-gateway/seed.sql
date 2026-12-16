CREATE TABLE user (
    id VARCHAR(500) PRIMARY KEY, username VARCHAR(40), User_Status VARCHAR(30), number VARCHAR(30), verify INT
) ENGINE=InnoDB DEFAULT COLLATE=utf8mb4_unicode_ci;
INSERT INTO user VALUES ('710000000001', 'fixture-customer-a', 'active', 'none', 0),
                        ('710000000002', 'fixture-customer-b', 'active', 'none', 0);

CREATE TABLE admin (id_admin VARCHAR(40) PRIMARY KEY);
CREATE TABLE setting (get_number VARCHAR(50), iran_number VARCHAR(50), verifystart VARCHAR(50));
INSERT INTO setting VALUES ('off', 'off', 'off');
CREATE TABLE channels (link VARCHAR(100) PRIMARY KEY);
CREATE TABLE shopSetting (Namevalue VARCHAR(100) PRIMARY KEY, value TEXT);
