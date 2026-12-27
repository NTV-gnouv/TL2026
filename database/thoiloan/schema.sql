CREATE DATABASE IF NOT EXISTS thoiloan_server
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE thoiloan_server;

CREATE TABLE IF NOT EXISTS catalog_entries (
  category ENUM('building','troop','spell','obstacle') NOT NULL,
  code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  level SMALLINT UNSIGNED NOT NULL,
  source_file VARCHAR(80) CHARACTER SET ascii NOT NULL,
  attributes JSON NOT NULL,
  PRIMARY KEY (category, code, level),
  CHECK (level > 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS catalog_rules (
  code VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  attributes JSON NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS accounts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  handle VARCHAR(40) NOT NULL UNIQUE,
  password_hash VARCHAR(255),
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS bases (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  account_id BIGINT UNSIGNED NOT NULL UNIQUE,
  name VARCHAR(80) NOT NULL,
  map_width TINYINT UNSIGNED NOT NULL DEFAULT 40,
  map_height TINYINT UNSIGNED NOT NULL DEFAULT 40,
  gold INT UNSIGNED NOT NULL DEFAULT 0,
  elixir INT UNSIGNED NOT NULL DEFAULT 0,
  dark_elixir INT UNSIGNED NOT NULL DEFAULT 0,
  premium_g INT UNSIGNED NOT NULL DEFAULT 0,
  trophies INT UNSIGNED NOT NULL DEFAULT 0,
  FOREIGN KEY (account_id) REFERENCES accounts(id),
  INDEX (trophies, id),
  CHECK (map_width > 0 AND map_height > 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS base_objects (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  base_id BIGINT UNSIGNED NOT NULL,
  category ENUM('building','troop','spell','obstacle') NOT NULL,
  code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  level SMALLINT UNSIGNED NOT NULL,
  tile_x TINYINT UNSIGNED NOT NULL,
  tile_y TINYINT UNSIGNED NOT NULL,
  stored_resource INT UNSIGNED NOT NULL DEFAULT 0,
  resource_updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE (base_id, id),
  UNIQUE (base_id, id, category, code),
  FOREIGN KEY (base_id) REFERENCES bases(id),
  FOREIGN KEY (category, code, level) REFERENCES catalog_entries(category, code, level),
  CHECK (category IN ('building','obstacle'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS base_tiles (
  base_id BIGINT UNSIGNED NOT NULL,
  tile_x TINYINT UNSIGNED NOT NULL,
  tile_y TINYINT UNSIGNED NOT NULL,
  object_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (base_id, tile_x, tile_y),
  FOREIGN KEY (base_id, object_id) REFERENCES base_objects(base_id, id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS builders (
  base_id BIGINT UNSIGNED NOT NULL,
  slot TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (base_id, slot),
  FOREIGN KEY (base_id) REFERENCES bases(id),
  CHECK (slot BETWEEN 1 AND 5)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS builder_jobs (
  base_id BIGINT UNSIGNED NOT NULL,
  builder_slot TINYINT UNSIGNED NOT NULL,
  object_id BIGINT UNSIGNED NOT NULL UNIQUE,
  target_category ENUM('building','troop','spell','obstacle') NOT NULL,
  target_code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  target_level SMALLINT UNSIGNED,
  action ENUM('build','upgrade','clear') NOT NULL,
  starts_at DATETIME(3) NOT NULL,
  finishes_at DATETIME(3) NOT NULL,
  PRIMARY KEY (base_id, builder_slot),
  INDEX (finishes_at),
  FOREIGN KEY (base_id, builder_slot) REFERENCES builders(base_id, slot),
  FOREIGN KEY (base_id, object_id, target_category, target_code)
    REFERENCES base_objects(base_id, id, category, code),
  FOREIGN KEY (target_category, target_code, target_level)
    REFERENCES catalog_entries(category, code, level),
  CHECK (finishes_at >= starts_at),
  CHECK ((action = 'clear' AND target_category = 'obstacle' AND target_level IS NULL)
      OR (action IN ('build','upgrade') AND target_category = 'building' AND target_level IS NOT NULL))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS army_inventory (
  base_id BIGINT UNSIGNED NOT NULL,
  category ENUM('building','troop','spell','obstacle') NOT NULL,
  code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  level SMALLINT UNSIGNED NOT NULL,
  quantity INT UNSIGNED NOT NULL,
  PRIMARY KEY (base_id, category, code, level),
  FOREIGN KEY (base_id) REFERENCES bases(id),
  FOREIGN KEY (category, code, level) REFERENCES catalog_entries(category, code, level),
  CHECK (category IN ('troop','spell'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS production_jobs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  base_id BIGINT UNSIGNED NOT NULL,
  facility_id BIGINT UNSIGNED NOT NULL,
  category ENUM('building','troop','spell','obstacle') NOT NULL,
  code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  level SMALLINT UNSIGNED NOT NULL,
  quantity SMALLINT UNSIGNED NOT NULL,
  action ENUM('train','brew','research') NOT NULL,
  starts_at DATETIME(3) NOT NULL,
  finishes_at DATETIME(3) NOT NULL,
  FOREIGN KEY (base_id, facility_id) REFERENCES base_objects(base_id, id),
  FOREIGN KEY (category, code, level) REFERENCES catalog_entries(category, code, level),
  INDEX (base_id, facility_id, starts_at),
  INDEX (finishes_at),
  CHECK (quantity > 0 AND finishes_at >= starts_at),
  CHECK ((action = 'train' AND category = 'troop')
      OR (action = 'brew' AND category = 'spell')
      OR (action = 'research' AND category IN ('troop','spell')))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS research_levels (
  base_id BIGINT UNSIGNED NOT NULL,
  category ENUM('building','troop','spell','obstacle') NOT NULL,
  code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  level SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY (base_id, category, code),
  FOREIGN KEY (base_id) REFERENCES bases(id),
  FOREIGN KEY (category, code, level) REFERENCES catalog_entries(category, code, level),
  CHECK (category IN ('troop','spell'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS battles (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  attacker_base_id BIGINT UNSIGNED NOT NULL,
  defender_base_id BIGINT UNSIGNED,
  mode ENUM('campaign','raid') NOT NULL,
  stage_code VARCHAR(32),
  defense_snapshot JSON NOT NULL,
  engine_version VARCHAR(32) CHARACTER SET ascii NOT NULL,
  started_at DATETIME(3) NOT NULL,
  ended_at DATETIME(3),
  stars TINYINT UNSIGNED,
  destruction_bp SMALLINT UNSIGNED,
  town_hall_destroyed BOOLEAN,
  loot_gold INT UNSIGNED NOT NULL DEFAULT 0,
  loot_elixir INT UNSIGNED NOT NULL DEFAULT 0,
  loot_dark_elixir INT UNSIGNED NOT NULL DEFAULT 0,
  attacker_trophy_delta INT NOT NULL DEFAULT 0,
  defender_trophy_delta INT NOT NULL DEFAULT 0,
  FOREIGN KEY (attacker_base_id) REFERENCES bases(id),
  FOREIGN KEY (defender_base_id) REFERENCES bases(id),
  INDEX (attacker_base_id, started_at),
  INDEX (defender_base_id, started_at),
  CHECK ((mode = 'campaign' AND stage_code IS NOT NULL AND defender_base_id IS NULL)
      OR (mode = 'raid' AND stage_code IS NULL AND defender_base_id IS NOT NULL AND attacker_base_id <> defender_base_id)),
  CHECK ((ended_at IS NULL AND stars IS NULL AND destruction_bp IS NULL AND town_hall_destroyed IS NULL)
      OR (ended_at IS NOT NULL AND ended_at >= started_at AND stars IS NOT NULL AND stars <= 3
          AND destruction_bp IS NOT NULL AND destruction_bp <= 10000 AND town_hall_destroyed IN (0,1)
          AND town_hall_destroyed IS NOT NULL))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS battle_commands (
  battle_id BIGINT UNSIGNED NOT NULL,
  sequence_no INT UNSIGNED NOT NULL,
  elapsed_ms INT UNSIGNED NOT NULL,
  action ENUM('deploy_troop','cast_spell','end') NOT NULL,
  payload JSON NOT NULL,
  PRIMARY KEY (battle_id, sequence_no),
  FOREIGN KEY (battle_id) REFERENCES battles(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS resource_ledger (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  base_id BIGINT UNSIGNED NOT NULL,
  operation_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  resource ENUM('gold','elixir','dark_elixir','premium_g') NOT NULL,
  delta BIGINT NOT NULL,
  balance_after INT UNSIGNED NOT NULL,
  reason VARCHAR(40) CHARACTER SET ascii NOT NULL,
  recorded_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE (base_id, operation_key, resource),
  FOREIGN KEY (base_id) REFERENCES bases(id),
  CHECK (delta <> 0)
) ENGINE=InnoDB;
