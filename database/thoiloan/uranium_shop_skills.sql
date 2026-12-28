USE thoiloan_server;

ALTER TABLE clans ADD COLUMN IF NOT EXISTS level TINYINT UNSIGNED NOT NULL DEFAULT 1;

CREATE TABLE IF NOT EXISTS uranium_purchase_weeks (
  starts_at BIGINT UNSIGNED PRIMARY KEY,
  ends_at BIGINT UNSIGNED NOT NULL,
  CHECK (ends_at > starts_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS uranium_purchases (
  base_id BIGINT UNSIGNED NOT NULL,
  operation_key VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  week_start BIGINT UNSIGNED NOT NULL,
  clan_id BIGINT UNSIGNED,
  quantity INT UNSIGNED NOT NULL,
  price_g INT UNSIGNED NOT NULL,
  clan_credit INT UNSIGNED NOT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (base_id, operation_key),
  KEY uranium_user_week (base_id, week_start),
  KEY uranium_clan_week (clan_id, week_start),
  FOREIGN KEY (base_id) REFERENCES bases(id) ON DELETE CASCADE,
  FOREIGN KEY (clan_id) REFERENCES clans(id),
  FOREIGN KEY (week_start) REFERENCES uranium_purchase_weeks(starts_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS personal_clan_skills (
  base_id BIGINT UNSIGNED NOT NULL,
  skill_id SMALLINT UNSIGNED NOT NULL,
  skill_level TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (base_id, skill_id),
  FOREIGN KEY (base_id) REFERENCES bases(id) ON DELETE CASCADE
) ENGINE=InnoDB;
