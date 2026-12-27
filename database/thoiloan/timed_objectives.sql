USE thoiloan_server;

ALTER TABLE objective_events
  ADD COLUMN IF NOT EXISTS occurred_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3);

CREATE INDEX IF NOT EXISTS event_run_window ON event_runs (status, starts_at, ends_at);
CREATE INDEX IF NOT EXISTS objective_event_kind ON objective_events (base_id, kind, occurred_at);

CREATE TABLE IF NOT EXISTS timed_objectives (
  objective_id BIGINT UNSIGNED PRIMARY KEY,
  period ENUM('daily','event') NOT NULL,
  cycle_code VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  event_kind ENUM('mine_collected','building_completed','troop_completed','pve_completed') NOT NULL,
  title VARCHAR(100) NOT NULL,
  starts_at DATETIME(3) NOT NULL,
  ends_at DATETIME(3) NOT NULL,
  reward JSON NOT NULL,
  FOREIGN KEY (objective_id) REFERENCES player_objectives(id) ON DELETE CASCADE,
  INDEX (period, starts_at, ends_at),
  CHECK (ends_at > starts_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS event_operators (
  account_id BIGINT UNSIGNED PRIMARY KEY,
  granted_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS event_admin_actions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_run_id BIGINT UNSIGNED NOT NULL,
  account_id BIGINT UNSIGNED NOT NULL,
  action ENUM('save_draft','schedule','cancel') NOT NULL,
  snapshot JSON NOT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  FOREIGN KEY (event_run_id) REFERENCES event_runs(id),
  FOREIGN KEY (account_id) REFERENCES accounts(id),
  INDEX (event_run_id, id)
) ENGINE=InnoDB;

INSERT INTO catalog_rules (code, attributes) VALUES
('DailyScheduleV1', '{"timezone":"Asia/Ho_Chi_Minh","rotation":[
  [{"code":"collect","kind":"mine_collected","title":"Thu mỏ hai lượt","target":2,"reward":{"elixir":45}},
   {"code":"train","kind":"troop_completed","title":"Hoàn thành một lô huấn luyện","target":1,"reward":{"gold":50}}],
  [{"code":"build","kind":"building_completed","title":"Xây xong một công trình","target":1,"reward":{"premium_g":5}},
   {"code":"pve","kind":"pve_completed","title":"Kết thúc một trận PvE có thả quân","target":1,"reward":{"gold":55,"elixir":55}}],
  [{"code":"collect","kind":"mine_collected","title":"Thu mỏ một lượt","target":1,"reward":{"gold":40}},
   {"code":"pve","kind":"pve_completed","title":"Thả quân và kết thúc một trận PvE","target":1,"reward":{"elixir":60}}]
]}'),
('TimedChallengeV1', '{"templates":{
  "harvest":{"kind":"mine_collected","label":"Thu mỏ","reward":{"gold":75,"elixir":60}},
  "construction":{"kind":"building_completed","label":"Hoàn thành xây dựng","reward":{"gold":80,"premium_g":5}},
  "training":{"kind":"troop_completed","label":"Hoàn thành lô huấn luyện","reward":{"elixir":90}},
  "campaign":{"kind":"pve_completed","label":"Kết thúc PvE có thả quân","reward":{"gold":90,"elixir":90}}
}}')
ON DUPLICATE KEY UPDATE code = VALUES(code);
