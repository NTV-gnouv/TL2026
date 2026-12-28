USE thoiloan_server;

ALTER TABLE starter_tutorials
  ADD COLUMN IF NOT EXISTS post_stage ENUM(
    'buy_builder','build_gold_storage','build_elixir_storage','train_troops','upgrade_hall','done'
  ) NOT NULL DEFAULT 'buy_builder',
  ADD COLUMN IF NOT EXISTS post_supply_gold INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS post_completed_at DATETIME(3) NULL;
