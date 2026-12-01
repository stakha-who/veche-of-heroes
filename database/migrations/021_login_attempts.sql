CREATE TABLE login_attempts (
    client_ip VARBINARY(16) PRIMARY KEY,
    window_started_at DATETIME NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
