USE thoiloan_server;

CREATE TABLE IF NOT EXISTS onboarding_assignments (
  base_id BIGINT UNSIGNED PRIMARY KEY,
  program_code VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  rules_snapshot JSON NOT NULL,
  assigned_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  FOREIGN KEY (base_id) REFERENCES bases(id),
  FOREIGN KEY (program_code) REFERENCES catalog_rules(code)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS objective_events (
  base_id BIGINT UNSIGNED NOT NULL,
  event_key VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  kind ENUM('mine_collected','building_completed','troop_completed','pve_completed') NOT NULL,
  recorded_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (base_id, event_key),
  FOREIGN KEY (base_id) REFERENCES bases(id)
) ENGINE=InnoDB;

INSERT INTO catalog_rules (code, attributes)
VALUES ('OnboardingV1', '[
    {"code":"first_collect","event":"mine_collected","title":"Thu tài nguyên từ mỏ","detail":"Thu vàng hoặc dầu từ một mỏ đã hoàn thành.","target":1,"reward":{"elixir":50}},
    {"code":"first_build","event":"building_completed","title":"Hoàn thành một công trình mới","detail":"Đặt móng rồi đợi thợ xây hoàn thành. Xây Nhà lính để mở nhiệm vụ huấn luyện.","target":1,"reward":{"elixir":60}},
    {"code":"first_train","event":"troop_completed","title":"Huấn luyện quân đầu tiên","detail":"Đợi ít nhất một đơn vị từ Nhà lính vào kho quân.","target":1,"reward":{"gold":50}},
    {"code":"first_pve","event":"pve_completed","title":"Kết thúc trận PvE đầu tiên","detail":"Vào Đồn tiền tiêu, thả ít nhất một quân và kết thúc trận.","target":1,"reward":{"gold":80,"elixir":80,"premium_g":10}}
]')
ON DUPLICATE KEY UPDATE code = VALUES(code);
