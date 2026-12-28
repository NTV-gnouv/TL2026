USE thoiloan_server;
-- Preserve existing progress. New villages follow the extended sequence.
ALTER TABLE starter_tutorials MODIFY post_stage ENUM(
 'buy_builder','build_gold_storage','build_elixir_storage','train_troops','upgrade_hall','done',
 'guided_builder','build_pump','oil_store','gold_store','barracks','muster','second_attack','name_village','guided_hall'
) NOT NULL DEFAULT 'guided_builder';
