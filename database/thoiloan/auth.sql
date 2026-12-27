USE thoiloan_server;

CREATE TABLE IF NOT EXISTS account_sessions (
  token_hash BINARY(32) PRIMARY KEY,
  account_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  expires_at DATETIME(3) NOT NULL,
  INDEX (account_id, expires_at),
  FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
  CHECK (expires_at > created_at)
) ENGINE=InnoDB;
