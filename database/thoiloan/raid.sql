USE thoiloan_server;

CREATE INDEX IF NOT EXISTS raid_open_attacker ON battles (attacker_base_id, mode, ended_at, id);
CREATE INDEX IF NOT EXISTS raid_open_defender ON battles (defender_base_id, mode, ended_at, id);
CREATE INDEX IF NOT EXISTS raid_timeout ON battles (mode, ended_at, started_at, id);
