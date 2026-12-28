USE thoiloan_server;

CREATE TABLE IF NOT EXISTS starter_tutorials (
  base_id BIGINT UNSIGNED PRIMARY KEY,
  stage ENUM('place_cannon','build_cannon','defense_ready','defending','counterattack','complete') NOT NULL DEFAULT 'place_cannon',
  cannon_id BIGINT UNSIGNED,
  defense_started_at DATETIME(3),
  defense_snapshot JSON,
  defense_finished_ms INT UNSIGNED,
  counterattack_id BIGINT UNSIGNED,
  completed_at DATETIME(3),
  FOREIGN KEY (base_id) REFERENCES bases(id),
  FOREIGN KEY (counterattack_id) REFERENCES battles(id) ON DELETE SET NULL
) ENGINE=InnoDB;
