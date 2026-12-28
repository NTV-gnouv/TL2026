USE thoiloan_server;

CREATE TABLE IF NOT EXISTS arena_teams (
  base_id BIGINT UNSIGNED NOT NULL,
  slot TINYINT UNSIGNED NOT NULL,
  troops JSON NOT NULL,
  spells JSON NOT NULL,
  PRIMARY KEY (base_id, slot),
  FOREIGN KEY (base_id) REFERENCES bases(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS arena_active_team (
  base_id BIGINT UNSIGNED PRIMARY KEY,
  slot TINYINT UNSIGNED NOT NULL,
  FOREIGN KEY (base_id, slot) REFERENCES arena_teams(base_id, slot) ON DELETE CASCADE
) ENGINE=InnoDB;
