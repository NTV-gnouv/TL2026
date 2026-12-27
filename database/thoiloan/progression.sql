USE thoiloan_server;

CREATE TABLE IF NOT EXISTS starter_templates (
  code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  map_width TINYINT UNSIGNED NOT NULL,
  map_height TINYINT UNSIGNED NOT NULL,
  gold INT UNSIGNED NOT NULL,
  elixir INT UNSIGNED NOT NULL,
  dark_elixir INT UNSIGNED NOT NULL,
  premium_g INT UNSIGNED NOT NULL,
  builder_count TINYINT UNSIGNED NOT NULL,
  CHECK (map_width > 0 AND map_height > 0 AND builder_count BETWEEN 1 AND 5)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS starter_objects (
  template_code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  category ENUM('building','troop','spell','obstacle') NOT NULL,
  code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  level SMALLINT UNSIGNED NOT NULL,
  tile_x TINYINT UNSIGNED NOT NULL,
  tile_y TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (template_code, tile_x, tile_y),
  FOREIGN KEY (template_code) REFERENCES starter_templates(code),
  FOREIGN KEY (category, code, level) REFERENCES catalog_entries(category, code, level),
  CHECK (category IN ('building','obstacle'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS campaign_stages (
  id SMALLINT UNSIGNED PRIMARY KEY,
  gold_reward INT UNSIGNED NOT NULL,
  elixir_reward INT UNSIGNED NOT NULL,
  display_code VARCHAR(80) NOT NULL,
  trial_army JSON,
  defense_layout JSON
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS campaign_progress (
  base_id BIGINT UNSIGNED NOT NULL,
  stage_id SMALLINT UNSIGNED NOT NULL,
  best_stars TINYINT UNSIGNED NOT NULL DEFAULT 0,
  best_destruction_bp SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  reward_claimed_at DATETIME(3),
  PRIMARY KEY (base_id, stage_id),
  FOREIGN KEY (base_id) REFERENCES bases(id),
  FOREIGN KEY (stage_id) REFERENCES campaign_stages(id),
  CHECK (best_stars <= 3 AND best_destruction_bp <= 10000)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS battle_setup (
  battle_id BIGINT UNSIGNED PRIMARY KEY,
  attacker_snapshot JSON NOT NULL,
  ruleset_code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  simulation_seed BIGINT UNSIGNED,
  FOREIGN KEY (battle_id) REFERENCES battles(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS base_protection (
  base_id BIGINT UNSIGNED PRIMARY KEY,
  shield_until DATETIME(3),
  guard_until DATETIME(3),
  FOREIGN KEY (base_id) REFERENCES bases(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS clans (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  description VARCHAR(512) NOT NULL DEFAULT '',
  min_trophies INT UNSIGNED NOT NULL DEFAULT 0,
  join_policy ENUM('open','approval','closed') NOT NULL DEFAULT 'approval',
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS clan_members (
  base_id BIGINT UNSIGNED PRIMARY KEY,
  clan_id BIGINT UNSIGNED NOT NULL,
  role ENUM('leader','officer','member') NOT NULL DEFAULT 'member',
  joined_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  INDEX (clan_id, joined_at),
  FOREIGN KEY (base_id) REFERENCES bases(id),
  FOREIGN KEY (clan_id) REFERENCES clans(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS reinforcement_requests (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  clan_id BIGINT UNSIGNED NOT NULL,
  recipient_base_id BIGINT UNSIGNED NOT NULL,
  requested_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  closed_at DATETIME(3),
  INDEX (clan_id, closed_at),
  FOREIGN KEY (clan_id) REFERENCES clans(id),
  FOREIGN KEY (recipient_base_id) REFERENCES bases(id),
  CHECK (closed_at IS NULL OR closed_at >= requested_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS reinforcement_donations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  request_id BIGINT UNSIGNED NOT NULL,
  donor_base_id BIGINT UNSIGNED NOT NULL,
  category ENUM('building','troop','spell','obstacle') NOT NULL,
  code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  level SMALLINT UNSIGNED NOT NULL,
  quantity SMALLINT UNSIGNED NOT NULL,
  donated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  FOREIGN KEY (request_id) REFERENCES reinforcement_requests(id),
  FOREIGN KEY (donor_base_id) REFERENCES bases(id),
  FOREIGN KEY (category, code, level) REFERENCES catalog_entries(category, code, level),
  CHECK (category IN ('troop','spell') AND quantity > 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS reinforcement_inventory (
  base_id BIGINT UNSIGNED NOT NULL,
  donation_id BIGINT UNSIGNED NOT NULL,
  quantity_remaining SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY (base_id, donation_id),
  UNIQUE (donation_id),
  FOREIGN KEY (base_id) REFERENCES bases(id),
  FOREIGN KEY (donation_id) REFERENCES reinforcement_donations(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS clan_wars (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  clan_one_id BIGINT UNSIGNED NOT NULL,
  clan_two_id BIGINT UNSIGNED NOT NULL,
  preparation_at DATETIME(3) NOT NULL,
  attack_at DATETIME(3) NOT NULL,
  ends_at DATETIME(3) NOT NULL,
  finalized_at DATETIME(3),
  winner_clan_id BIGINT UNSIGNED,
  FOREIGN KEY (clan_one_id) REFERENCES clans(id),
  FOREIGN KEY (clan_two_id) REFERENCES clans(id),
  FOREIGN KEY (winner_clan_id) REFERENCES clans(id),
  CHECK (clan_one_id <> clan_two_id AND preparation_at < attack_at AND attack_at < ends_at),
  CHECK (winner_clan_id IS NULL OR
         (finalized_at IS NOT NULL AND winner_clan_id IN (clan_one_id, clan_two_id)))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS clan_war_roster (
  war_id BIGINT UNSIGNED NOT NULL,
  base_id BIGINT UNSIGNED NOT NULL,
  side TINYINT UNSIGNED NOT NULL,
  defense_snapshot JSON NOT NULL,
  PRIMARY KEY (war_id, base_id),
  FOREIGN KEY (war_id) REFERENCES clan_wars(id),
  FOREIGN KEY (base_id) REFERENCES bases(id),
  CHECK (side IN (1,2))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS clan_war_attacks (
  war_id BIGINT UNSIGNED NOT NULL,
  battle_id BIGINT UNSIGNED NOT NULL UNIQUE,
  attacker_base_id BIGINT UNSIGNED NOT NULL,
  defender_base_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (war_id, battle_id),
  FOREIGN KEY (war_id, attacker_base_id) REFERENCES clan_war_roster(war_id, base_id),
  FOREIGN KEY (war_id, defender_base_id) REFERENCES clan_war_roster(war_id, base_id),
  FOREIGN KEY (battle_id) REFERENCES battles(id),
  CHECK (attacker_base_id <> defender_base_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS event_runs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  config_code VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  starts_at DATETIME(3) NOT NULL,
  ends_at DATETIME(3) NOT NULL,
  rules_snapshot JSON NOT NULL,
  status ENUM('draft','scheduled','cancelled') NOT NULL DEFAULT 'draft',
  FOREIGN KEY (config_code) REFERENCES catalog_rules(code),
  INDEX (status, starts_at, ends_at),
  CHECK (ends_at > starts_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS player_objectives (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  base_id BIGINT UNSIGNED NOT NULL,
  event_run_id BIGINT UNSIGNED,
  config_code VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  instance_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  target_count INT UNSIGNED NOT NULL,
  current_count INT UNSIGNED NOT NULL DEFAULT 0,
  completed_at DATETIME(3),
  claimed_at DATETIME(3),
  UNIQUE (base_id, instance_key),
  FOREIGN KEY (base_id) REFERENCES bases(id),
  FOREIGN KEY (event_run_id) REFERENCES event_runs(id),
  FOREIGN KEY (config_code) REFERENCES catalog_rules(code),
  CHECK (target_count > 0 AND current_count <= target_count),
  CHECK (completed_at IS NULL OR current_count = target_count),
  CHECK (claimed_at IS NULL OR (completed_at IS NOT NULL AND claimed_at >= completed_at))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS player_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  base_id BIGINT UNSIGNED NOT NULL,
  config_code VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  item_code VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  level SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  quantity INT UNSIGNED NOT NULL DEFAULT 1,
  properties JSON NOT NULL,
  expires_at DATETIME(3),
  INDEX (base_id, config_code, item_code),
  FOREIGN KEY (base_id) REFERENCES bases(id),
  FOREIGN KEY (config_code) REFERENCES catalog_rules(code),
  CHECK (level > 0 AND quantity > 0)
) ENGINE=InnoDB;
