USE thoiloan_server;

CREATE TABLE IF NOT EXISTS clan_chat (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  clan_id BIGINT UNSIGNED NOT NULL,
  sender_base_id BIGINT UNSIGNED NOT NULL,
  message VARCHAR(300),
  battle_id BIGINT UNSIGNED,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  CHECK ((message IS NULL) <> (battle_id IS NULL)),
  KEY clan_chat_recent (clan_id, id),
  FOREIGN KEY (clan_id) REFERENCES clans(id),
  FOREIGN KEY (sender_base_id) REFERENCES bases(id),
  FOREIGN KEY (battle_id) REFERENCES battles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
