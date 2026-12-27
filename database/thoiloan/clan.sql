USE thoiloan_server;

SET @thoiloan_clan_battle_migration = IF(
  EXISTS (
    SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'battles' AND CONSTRAINT_NAME = 'battle_mode_shape'
  ),
  'DO 0',
  'ALTER TABLE battles
  MODIFY COLUMN mode ENUM(''campaign'',''raid'',''war'') NOT NULL,
  DROP CONSTRAINT IF EXISTS CONSTRAINT_1,
  DROP CONSTRAINT IF EXISTS battle_mode_shape,
  ADD CONSTRAINT battle_mode_shape CHECK (
    (mode = ''campaign'' AND stage_code IS NOT NULL AND defender_base_id IS NULL)
    OR (mode IN (''raid'',''war'') AND stage_code IS NULL AND defender_base_id IS NOT NULL AND attacker_base_id <> defender_base_id)
  )'
);
PREPARE thoiloan_clan_battle_stmt FROM @thoiloan_clan_battle_migration;
EXECUTE thoiloan_clan_battle_stmt;
DEALLOCATE PREPARE thoiloan_clan_battle_stmt;

ALTER TABLE reinforcement_requests
  ADD COLUMN IF NOT EXISTS purpose ENUM('attack','defense') NOT NULL DEFAULT 'attack';

CREATE UNIQUE INDEX IF NOT EXISTS clan_unique_name ON clans (name);

CREATE TABLE IF NOT EXISTS clan_join_requests (
  clan_id BIGINT UNSIGNED NOT NULL,
  base_id BIGINT UNSIGNED NOT NULL,
  requested_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (clan_id, base_id),
  FOREIGN KEY (clan_id) REFERENCES clans(id),
  FOREIGN KEY (base_id) REFERENCES bases(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS clan_war_queue (
  clan_id BIGINT UNSIGNED PRIMARY KEY,
  roster_size TINYINT UNSIGNED NOT NULL,
  queued_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  INDEX (roster_size, queued_at),
  FOREIGN KEY (clan_id) REFERENCES clans(id),
  CHECK (roster_size BETWEEN 1 AND 5)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS clan_match_gate (
  id TINYINT UNSIGNED PRIMARY KEY
) ENGINE=InnoDB;

INSERT IGNORE INTO clan_match_gate (id) VALUES (1);

CREATE TABLE IF NOT EXISTS clan_war_rewards (
  war_id BIGINT UNSIGNED NOT NULL,
  base_id BIGINT UNSIGNED NOT NULL,
  gold INT UNSIGNED NOT NULL,
  elixir INT UNSIGNED NOT NULL,
  PRIMARY KEY (war_id, base_id),
  FOREIGN KEY (war_id, base_id) REFERENCES clan_war_roster(war_id, base_id)
) ENGINE=InnoDB;
