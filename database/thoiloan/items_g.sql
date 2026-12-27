USE thoiloan_server;

CREATE TABLE IF NOT EXISTS obstacle_clear_receipts (
  object_id BIGINT UNSIGNED PRIMARY KEY,
  base_id BIGINT UNSIGNED NOT NULL,
  obstacle_code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  experience INT UNSIGNED NOT NULL,
  elixir_reward INT UNSIGNED NOT NULL,
  dark_elixir_reward INT UNSIGNED NOT NULL,
  completed_at DATETIME(3) NOT NULL,
  claimed_at DATETIME(3),
  INDEX (base_id, claimed_at, object_id),
  FOREIGN KEY (base_id) REFERENCES bases(id),
  CHECK (claimed_at IS NULL OR claimed_at >= completed_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS builder_finish_quotes (
  base_id BIGINT UNSIGNED PRIMARY KEY,
  object_id BIGINT UNSIGNED NOT NULL,
  quote_hash BINARY(32) NOT NULL,
  job_signature BINARY(32) NOT NULL,
  price_g INT UNSIGNED NOT NULL,
  expires_at DATETIME(3) NOT NULL,
  FOREIGN KEY (base_id) REFERENCES bases(id),
  CHECK (price_g > 0)
) ENGINE=InnoDB;

INSERT INTO catalog_rules (code, attributes) VALUES
  ('StarterItemsV1', '{"items":[{"code":"gold_pouch","name":"Túi vàng nhỏ","quantity":1,"resource":"gold","amount":100},{"code":"elixir_pouch","name":"Túi dầu nhỏ","quantity":1,"resource":"elixir","amount":100}]}'),
  ('BuilderFinishV1', '{"seconds_per_g":60,"quote_seconds":15}')
ON DUPLICATE KEY UPDATE code = VALUES(code);
