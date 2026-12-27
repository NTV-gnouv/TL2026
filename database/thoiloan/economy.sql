USE thoiloan_server;

CREATE TABLE IF NOT EXISTS village_operations (
  base_id BIGINT UNSIGNED NOT NULL,
  operation_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  command_hash BINARY(32) NOT NULL,
  result JSON NOT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (base_id, operation_key),
  FOREIGN KEY (base_id) REFERENCES bases(id)
) ENGINE=InnoDB;
