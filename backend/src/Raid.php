<?php
declare(strict_types=1);

const RAID_ENGINE = 'raid-1';
const RAID_SHIELD_SECONDS = 1200;
const RAID_RETRY_LIMIT = 8;
const RAID_TROPHY_WIN = 24;
const RAID_TROPHY_LOSS = 12;

function raidBaseId(PDO $db, int $accountId): int
{
    $id = dbQuery($db, 'SELECT id FROM bases WHERE account_id = ?', [$accountId])->fetchColumn();
    requireEconomy($id !== false, 'Tài khoản chưa có làng.', 404);
    return (int) $id;
}

function lockRaidBases(PDO $db, int $first, int $second): array
{
    $ids = [$first, $second];
    sort($ids, SORT_NUMERIC);
    $bases = [];
    foreach ($ids as $id) {
        $bases[$id] = dbQuery($db, 'SELECT * FROM bases WHERE id = ? FOR UPDATE', [$id])->fetch();
    }
    return $bases;
}

function raidBattle(PDO $db, int $id): ?array
{
    $row = dbQuery($db, "SELECT b.*, s.attacker_snapshot,
        TIMESTAMPDIFF(MICROSECOND, '1970-01-01 00:00:00', b.started_at) DIV 1000 AS started_ms,
        TIMESTAMPDIFF(MICROSECOND, '1970-01-01 00:00:00', b.ended_at) DIV 1000 AS ended_ms
        FROM battles b JOIN battle_setup s ON s.battle_id = b.id
        WHERE b.id = ? AND b.mode = 'raid'", [$id])->fetch();
    return $row ?: null;
}

function lastRaidId(PDO $db, int $baseId): ?int
{
    $id = dbQuery($db, "SELECT id FROM battles WHERE attacker_base_id = ? AND mode = 'raid' ORDER BY id DESC LIMIT 1",
        [$baseId])->fetchColumn();
    return $id === false ? null : (int) $id;
}

function activeOutgoing(PDO $db, int $baseId): bool
{
    return dbQuery($db, 'SELECT 1 FROM battles WHERE attacker_base_id = ? AND ended_at IS NULL LIMIT 1',
        [$baseId])->fetchColumn() !== false;
}

function protectionState(PDO $db, int $baseId): array
{
    $row = dbQuery($db, 'SELECT CAST(UNIX_TIMESTAMP(shield_until) AS SIGNED) AS shield_until,
        CAST(UNIX_TIMESTAMP(guard_until) AS SIGNED) AS guard_until FROM base_protection WHERE base_id = ?',
        [$baseId])->fetch() ?: ['shield_until' => null, 'guard_until' => null];
    return $row + ['server_time' => time()];
}

function raidEligible(PDO $db, int $baseId, int $now): bool
{
    $protection = protectionState($db, $baseId);
    return !guidedStep(tutorialState($db, $baseId)) && max((int) $protection['shield_until'], (int) $protection['guard_until']) <= $now
        && dbQuery($db, "SELECT 1 FROM battles WHERE defender_base_id = ? AND mode = 'raid' AND ended_at IS NULL LIMIT 1",
            [$baseId])->fetchColumn() === false;
}

function raidCandidates(PDO $db, int $baseId): array
{
    return dbQuery($db, "SELECT candidate.id FROM bases candidate
        JOIN bases attacker ON attacker.id = ?
        LEFT JOIN base_protection p ON p.base_id = candidate.id
        LEFT JOIN starter_tutorials tutorial ON tutorial.base_id=candidate.id
        WHERE candidate.id <> attacker.id
          AND (tutorial.base_id IS NULL OR tutorial.post_stage IN ('buy_builder','build_gold_storage','build_elixir_storage','train_troops','upgrade_hall','done'))
          AND (p.shield_until IS NULL OR p.shield_until <= UTC_TIMESTAMP(3))
          AND (p.guard_until IS NULL OR p.guard_until <= UTC_TIMESTAMP(3))
          AND NOT EXISTS (
              SELECT 1 FROM battles r WHERE r.defender_base_id = candidate.id AND r.mode = 'raid' AND r.ended_at IS NULL
          )
        ORDER BY ABS(CAST(candidate.trophies AS SIGNED) - CAST(attacker.trophies AS SIGNED)), candidate.id
        LIMIT " . RAID_RETRY_LIMIT, [$baseId])->fetchAll(PDO::FETCH_COLUMN);
}

function raidSnapshot(PDO $db, array $defender): array
{
    $defs = $db->query("SELECT attributes FROM catalog_rules WHERE code = 'DefenceBase'")->fetchColumn();
    $defenses = json_decode((string) $defs, true, 512, JSON_THROW_ON_ERROR);
    $rows = dbQuery($db, "SELECT o.id, o.code, o.level, o.tile_x, o.tile_y, c.attributes
        FROM base_objects o JOIN catalog_entries c USING (category, code, level)
        LEFT JOIN builder_jobs j ON j.object_id = o.id AND j.action = 'build'
        WHERE o.base_id = ? AND o.category = 'building' AND j.object_id IS NULL
        ORDER BY o.id", [$defender['id']]);
    $buildings = [];
    foreach ($rows as $object) {
        $code = $object['code'];
        $attributes = json_decode($object['attributes'], true, 512, JSON_THROW_ON_ERROR);
        $kind = match (true) {
            $code === 'TOW_1' => 'hall',
            str_starts_with($code, 'WAL_') => 'wall',
            str_starts_with($code, 'STO_') => 'storage',
            str_starts_with($code, 'RES_') => 'mine',
            str_starts_with($code, 'AMC_') => 'camp',
            isset($defenses[$code]) => 'defense',
            default => 'building',
        };
        $building = [
            'id' => (int) $object['id'], 'code' => $code, 'kind' => $kind, 'level' => (int) $object['level'],
            'x' => (int) $object['tile_x'], 'y' => (int) $object['tile_y'],
            'w' => (int) $attributes['width'], 'h' => (int) $attributes['height'],
            'hp' => max(1, (int) ($attributes['hitpoints'] ?? 100)),
        ];
        if ($kind === 'defense') {
            $rule = $defenses[$code];
            $building += [
                'damage' => max(1, (int) ($attributes['damagePerShot'] ?? $attributes['damagePerSecond'] ?? 1)),
                'range' => max(1, (int) ($rule['maxRange'] ?? 5)),
                'min_range' => (int) ($rule['minRange'] ?? 0),
                'cooldown_ticks' => max(1, (int) round(($rule['attackSpeed'] ?? 1) * 1000 / PVE_TICK_MS)),
            ];
        }
        $buildings[] = $building;
    }
    requireEconomy(in_array('hall', array_column($buildings, 'kind'), true), 'Làng mục tiêu chưa sẵn sàng.');
    return [
        'width' => $defender['map_width'], 'height' => $defender['map_height'], 'buildings' => $buildings,
        'garrison' => defenseGarrison($db, (int) $defender['id'], $buildings),
        'opponent' => ['name' => $defender['name'], 'trophies' => $defender['trophies']],
        'loot_caps' => [
            'gold' => intdiv($defender['gold'], 5), 'elixir' => intdiv($defender['elixir'], 5),
            'dark_elixir' => intdiv($defender['dark_elixir'], 10),
        ],
    ];
}

function raidFee(PDO $db, int $baseId): int
{
    $hall = dbQuery($db, "SELECT level FROM base_objects WHERE base_id = ? AND code = 'TOW_1'", [$baseId])->fetchColumn();
    $json = $db->query("SELECT attributes FROM catalog_rules WHERE code = 'FindPrice'")->fetchColumn();
    $prices = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
    return (int) ($prices[$hall]['gold'] ?? 0);
}

function raidCommandKey(array $body): array
{
    $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
    requireEconomy(preg_match('/^[a-zA-Z0-9_-]{8,64}$/D', $key) === 1, 'Thiếu mã thao tác hợp lệ.', 422);
    ksort($body);
    return ['raid:' . $key, hash('sha256', json_encode($body, JSON_THROW_ON_ERROR))];
}

function raidPrior(PDO $db, int $baseId, string $key, string $hash): ?int
{
    $row = dbQuery($db, 'SELECT HEX(command_hash) AS command_hash, result FROM village_operations
        WHERE base_id = ? AND operation_key = ?', [$baseId, $key])->fetch();
    if (!$row) {
        return null;
    }
    requireEconomy(strtolower($row['command_hash']) === $hash, 'Mã thao tác đã được dùng cho yêu cầu khác.');
    return (int) json_decode($row['result'], true, 512, JSON_THROW_ON_ERROR)['battle_id'];
}

function rememberRaid(PDO $db, int $baseId, string $key, string $hash, int $id): void
{
    dbQuery($db, 'INSERT INTO village_operations (base_id, operation_key, command_hash, result)
        VALUES (?, ?, UNHEX(?), ?)', [$baseId, $key, $hash, json_encode(['battle_id' => $id], JSON_THROW_ON_ERROR)]);
}

function openRaid(PDO $db, int $baseId, string $key, string $hash): array
{
    // Fast path for a retry when no opponent is currently eligible.
    $prior = raidPrior($db, $baseId, $key, $hash);
    if ($prior !== null) {
        return raidState($db, $prior, $baseId);
    }
    reapExpiredRaids($db, $baseId);
    foreach (raidCandidates($db, $baseId) as $opponentId) {
        $defenderId = (int) $opponentId;
        $db->beginTransaction();
        $bases = lockRaidBases($db, $baseId, $defenderId);
        $prior = raidPrior($db, $baseId, $key, $hash);
        if ($prior !== null) {
            $db->commit();
            return raidState($db, $prior, $baseId);
        }
        $now = pveNow();
        $seconds = intdiv($now, 1000);
        if (!$bases[$defenderId] || !raidEligible($db, $defenderId, $seconds)) {
            $db->rollBack();
            continue;
        }

        $attacker = $bases[$baseId];
        settleVillage($db, $baseId, $seconds);
        settleVillage($db, $defenderId, $seconds);
        settleProduction($db, $baseId, $seconds);
        $practice = pveBattle($db, $baseId);
        if ($practice && $practice['ended_at'] === null) {
            $state = simulatePve($practice, pveCommands($db, (int) $practice['id']), $now);
            finalizePve($db, $attacker, $practice, $state);
        }
        requireEconomy(!activeOutgoing($db, $baseId), 'Hãy kết thúc trận đang đánh trước khi tìm đối thủ.');
        $army = battleArmy($db, $baseId, 'owned', []);
        requireEconomy($army !== [], 'Cần huấn luyện Chiến binh, Cung thủ hoặc Gã khổng lồ trước khi tìm trận.');
        $map = raidSnapshot($db, $bases[$defenderId]);
        $fee = raidFee($db, $baseId);
        if ($fee > 0) {
            applyResource($db, $attacker, 'gold', -$fee, $key, 'raid_search');
        }
        dbQuery($db, 'UPDATE base_protection SET shield_until = NULL, guard_until = NULL WHERE base_id = ?', [$baseId]);
        dbQuery($db, "INSERT INTO battles (attacker_base_id, defender_base_id, mode, defense_snapshot, engine_version, started_at)
            VALUES (?, ?, 'raid', ?, ?, ?)", [$baseId, $defenderId, json_encode($map, JSON_THROW_ON_ERROR), RAID_ENGINE, pveDate($now)]);
        $id = (int) $db->lastInsertId();
        dbQuery($db, 'INSERT INTO battle_setup (battle_id, attacker_snapshot, ruleset_code) VALUES (?, ?, ?)', [
            $id, json_encode(['mode' => 'owned', 'army' => $army, 'fee_gold' => $fee], JSON_THROW_ON_ERROR), RAID_ENGINE,
        ]);
        rememberRaid($db, $baseId, $key, $hash, $id);
        $db->commit();
        return raidState($db, $id, $baseId);
    }
    $prior = raidPrior($db, $baseId, $key, $hash);
    if ($prior !== null) {
        return raidState($db, $prior, $baseId);
    }
    throw new ApiError(409, 'Chưa có làng đối thủ phù hợp. Hãy thử lại khi có thêm người chơi.');
}

function simulateRaid(array $battle, array $commands, int $now, ?callable $capture = null): array
{
    requireEconomy($battle['engine_version'] === RAID_ENGINE, 'Phiên bản mô phỏng trận này chưa sẵn sàng.');
    return simulateBattle(
        json_decode($battle['defense_snapshot'], true, 512, JSON_THROW_ON_ERROR),
        json_decode($battle['attacker_snapshot'], true, 512, JSON_THROW_ON_ERROR), $commands,
        ($battle['ended_ms'] ?? $now) - $battle['started_ms'],
        $capture,
    );
}

function raidReplayParticipant(?array $battle, int $baseId): bool
{
    return $battle !== null && $battle['ended_at'] !== null
        && in_array($baseId, [(int) $battle['attacker_base_id'], (int) $battle['defender_base_id']], true);
}

function raidReplay(PDO $db, int $accountId, mixed $input, bool $shared = false): array
{
    $id = is_string($input) ? filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
    requireEconomy($id !== false, 'Mã trận không hợp lệ.', 422);
    $baseId = raidBaseId($db, $accountId);
    if ($shared) {
        $id = dbQuery($db, 'SELECT c.battle_id FROM clan_chat c
            JOIN clan_members m ON m.clan_id = c.clan_id
            WHERE c.id = ? AND m.base_id = ? AND c.battle_id IS NOT NULL', [$id, $baseId])->fetchColumn();
        requireEconomy($id !== false, 'Không tìm thấy bản xem lại đã chia sẻ.', 404);
    }
    $battle = raidBattle($db, (int) $id);
    requireEconomy($shared ? $battle !== null && $battle['ended_at'] !== null : raidReplayParticipant($battle, $baseId),
        'Không tìm thấy bản xem lại.', 404);
    $frames = [];
    $capture = static function (int $elapsed, array $score, array $buildings, array $units, array $defenders) use (&$frames): void {
        $buildingFields = array_flip(['x', 'y', 'w', 'h', 'kind', 'code', 'level', 'hp', 'max_hp']);
        $unitFields = array_flip(['id', 'x', 'y', 'code', 'hp', 'max_hp']);
        $visibleUnits = static fn (array $units): array => array_values(array_map(
            static fn (array $unit): array => array_intersect_key($unit, $unitFields),
            array_filter($units, static fn (array $unit): bool => $unit['hp'] > 0),
        ));
        $frames[] = [
            'elapsed_ms' => $elapsed, 'score' => $score,
            'buildings' => array_map(static fn (array $object): array => array_intersect_key($object, $buildingFields), array_values($buildings)),
            'units' => $visibleUnits($units), 'defenders' => $visibleUnits($defenders),
        ];
    };
    $final = simulateRaid($battle, pveCommands($db, $id), (int) $battle['ended_ms'], $capture);
    $capture($final['elapsed_ms'], $final['score'], $final['buildings'], $final['units'], $final['defenders']);
    $map = json_decode($battle['defense_snapshot'], true, 512, JSON_THROW_ON_ERROR);
    return ['width' => $map['width'], 'height' => $map['height'], 'frames' => $frames];
}

function finalizeRaid(PDO $db, array &$battle, array $state, array $attacker, array $defender, int $now): void
{
    if ($battle['ended_at'] !== null || $state['end_reason'] === null) {
        return;
    }
    $attackerId = (int) $attacker['id'];
    $defenderId = (int) $defender['id'];
    $score = $state['score'];
    $won = $score['stars'] > 0;
    $loot = ['gold' => 0, 'elixir' => 0, 'dark_elixir' => 0];
    $attackerDelta = $won ? RAID_TROPHY_WIN : -min(RAID_TROPHY_LOSS, $attacker['trophies']);
    $defenderDelta = $won ? -min(RAID_TROPHY_WIN, $defender['trophies']) : RAID_TROPHY_LOSS;
    if ($won) {
        $caps = json_decode($battle['defense_snapshot'], true, 512, JSON_THROW_ON_ERROR)['loot_caps'];
        $capacity = storageCapacity($db, $attackerId);
        $key = 'raid-loot:' . $battle['id'];
        foreach ($loot as $resource => &$amount) {
            $amount = max(0, min($caps[$resource], $defender[$resource], $capacity[$resource] - $attacker[$resource]));
            if ($amount > 0) {
                applyResource($db, $attacker, $resource, $amount, $key, 'raid_loot');
                applyResource($db, $defender, $resource, -$amount, $key, 'raid_loss');
            }
        }
        unset($amount);
        $shield = pveDate($now + RAID_SHIELD_SECONDS * 1000);
        dbQuery($db, "INSERT INTO base_protection (base_id, shield_until) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE shield_until = GREATEST(COALESCE(shield_until, VALUES(shield_until)), VALUES(shield_until))",
            [$defenderId, $shield]);
    }
    dbQuery($db, 'UPDATE bases SET trophies = ? WHERE id = ?', [$attacker['trophies'] + $attackerDelta, $attackerId]);
    dbQuery($db, 'UPDATE bases SET trophies = ? WHERE id = ?', [$defender['trophies'] + $defenderDelta, $defenderId]);
    $endedMs = $battle['started_ms'] + $state['elapsed_ms'];
    dbQuery($db, 'UPDATE battles SET ended_at = ?, stars = ?, destruction_bp = ?, town_hall_destroyed = ?,
        loot_gold = ?, loot_elixir = ?, loot_dark_elixir = ?, attacker_trophy_delta = ?, defender_trophy_delta = ?
        WHERE id = ? AND ended_at IS NULL', [
        pveDate($endedMs), $score['stars'], $score['destruction_bp'], (int) $score['hall_destroyed'],
        $loot['gold'], $loot['elixir'], $loot['dark_elixir'], $attackerDelta, $defenderDelta, $battle['id'],
    ]);
    $battle['ended_at'] = true;
    $battle['ended_ms'] = $endedMs;
    $battle['loot_gold'] = $loot['gold'];
    $battle['loot_elixir'] = $loot['elixir'];
    $battle['loot_dark_elixir'] = $loot['dark_elixir'];
    $battle['attacker_trophy_delta'] = $attackerDelta;
    $battle['defender_trophy_delta'] = $defenderDelta;
}

function raidView(array $battle, array $state): array
{
    $view = pveView($battle, $state);
    $map = json_decode($battle['defense_snapshot'], true, 512, JSON_THROW_ON_ERROR);
    $setup = json_decode($battle['attacker_snapshot'], true, 512, JSON_THROW_ON_ERROR);
    $view['opponent'] = $map['opponent'];
    $view['loot_caps'] = $map['loot_caps'] ?? null;
    $view['fee_gold'] = $setup['fee_gold'];
    $view['rewards']['dark_elixir'] = $battle['loot_dark_elixir'];
    $view['trophy_delta'] = $battle['attacker_trophy_delta'];
    return $view;
}

function raidState(PDO $db, int $battleId, ?int $requester = null): array
{
    $preview = raidBattle($db, $battleId);
    requireEconomy($preview !== null && ($requester === null || $preview['attacker_base_id'] === $requester),
        'Không tìm thấy trận.', 404);
    $first = (int) $preview['attacker_base_id'];
    $second = (int) $preview['defender_base_id'];
    $db->beginTransaction();
    $bases = lockRaidBases($db, $first, $second);
    $battle = raidBattle($db, $battleId);
    $now = pveNow();
    $state = simulateRaid($battle, pveCommands($db, $battleId), $now);
    if ($state['end_reason'] !== null && $battle['ended_at'] === null) {
        settleVillage($db, $first, intdiv($now, 1000));
        finalizeRaid($db, $battle, $state, $bases[$first], $bases[$second], $now);
    }
    $db->commit();
    return raidView($battle, $state);
}

function reapExpiredRaids(PDO $db, int $baseId, bool $includeOthers = true): void
{
    $scope = $includeOthers ? '' : 'AND (attacker_base_id = ? OR defender_base_id = ?)';
    $params = [intdiv(PVE_DURATION_MS, 1000)];
    if (!$includeOthers) {
        array_push($params, $baseId, $baseId);
    }
    array_push($params, $baseId, $baseId);
    $rows = dbQuery($db, "SELECT id FROM battles WHERE mode = 'raid' AND ended_at IS NULL
        AND started_at <= TIMESTAMPADD(SECOND, -?, UTC_TIMESTAMP(3)) $scope
        ORDER BY (attacker_base_id = ? OR defender_base_id = ?) DESC, started_at LIMIT 8", $params);
    foreach ($rows->fetchAll(PDO::FETCH_COLUMN) as $id) {
        raidState($db, (int) $id);
    }
}

function raidAction(PDO $db, int $accountId, array $body): array
{
    $action = $body['action'] ?? null;
    requireEconomy(in_array($action, ['start', 'deploy_troop', 'end'], true), 'Lệnh PvP không hợp lệ.', 422);
    $baseId = raidBaseId($db, $accountId);
    [$key, $hash] = raidCommandKey($body);
    if ($action === 'start') {
        requireEconomy(!guidedStep(tutorialState($db, $baseId)), 'Hãy hoàn thành hướng dẫn trước.');
        return ['battle' => openRaid($db, $baseId, $key, $hash)];
    }

    $id = $body['battle_id'] ?? null;
    requireEconomy(is_int($id) && $id > 0, 'Mã trận không hợp lệ.', 422);
    $preview = raidBattle($db, $id);
    requireEconomy($preview !== null && $preview['attacker_base_id'] === $baseId, 'Không tìm thấy trận.', 404);
    $defenderId = (int) $preview['defender_base_id'];
    $db->beginTransaction();
    $bases = lockRaidBases($db, $baseId, $defenderId);
    $prior = raidPrior($db, $baseId, $key, $hash);
    $battle = raidBattle($db, $id);
    $commands = pveCommands($db, $id);
    $now = pveNow();
    $state = simulateRaid($battle, $commands, $now);
    $accepted = $prior !== null || $state['end_reason'] === null;
    if ($prior === null && $accepted) {
        writePveCommand($db, $battle, $state, $body, count($commands) + 1);
        $state = simulateRaid($battle, pveCommands($db, $id), $now);
    }
    if ($state['end_reason'] !== null && $battle['ended_at'] === null) {
        settleVillage($db, $baseId, intdiv($now, 1000));
        finalizeRaid($db, $battle, $state, $bases[$baseId], $bases[$defenderId], $now);
    }
    if (!$accepted && $action === 'deploy_troop') {
        $db->commit();
        throw new ApiError(409, 'Trận đã kết thúc.');
    }
    if ($prior === null) {
        rememberRaid($db, $baseId, $key, $hash, $id);
    }
    $db->commit();
    return ['battle' => raidView($battle, $state)];
}

function raidStatus(PDO $db, int $accountId): array
{
    $baseId = raidBaseId($db, $accountId);
    reapExpiredRaids($db, $baseId, false);
    $id = lastRaidId($db, $baseId);
    $battle = $id === null ? null : raidState($db, $id, $baseId);
    $history = dbQuery($db, "SELECT r.id, r.ended_at, r.stars, r.destruction_bp,
        r.loot_gold, r.loot_elixir, r.loot_dark_elixir,
        CASE WHEN r.attacker_base_id = ? THEN 'attack' ELSE 'defense' END AS direction,
        CASE WHEN r.attacker_base_id = ? THEN r.attacker_trophy_delta ELSE r.defender_trophy_delta END AS trophy_delta,
        opponent.name AS opponent_name, opponent.trophies AS opponent_trophies, UNIX_TIMESTAMP(r.ended_at) AS ended_ts
        FROM battles r JOIN bases opponent
          ON opponent.id = CASE WHEN r.attacker_base_id = ? THEN r.defender_base_id ELSE r.attacker_base_id END
        WHERE r.mode = 'raid' AND r.ended_at IS NOT NULL AND (r.attacker_base_id = ? OR r.defender_base_id = ?)
        ORDER BY r.ended_at DESC, r.id DESC LIMIT 10", array_fill(0, 5, $baseId))->fetchAll();
    if ($history) {
        $ids = array_column($history, 'id');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $used = [];
        $armies = [];
        foreach (dbQuery($db, "SELECT battle_id,attacker_snapshot FROM battle_setup WHERE battle_id IN ($marks)", $ids)->fetchAll() as $setup) {
            $armies[$setup['battle_id']] = array_column(json_decode($setup['attacker_snapshot'], true)['army'], null, 'key');
        }
        foreach (dbQuery($db, "SELECT battle_id, JSON_VALUE(payload,'$.unit_key') AS troop, COUNT(*) AS qty
            FROM battle_commands WHERE battle_id IN ($marks) AND action='deploy_troop'
            GROUP BY battle_id, troop", $ids)->fetchAll() as $row) {
            $unit = $armies[$row['battle_id']][$row['troop']] ?? null;
            if ($unit) $used[$row['battle_id']][] = ['code'=>$unit['code'],'level'=>$unit['level'],'quantity'=>$row['qty']];
        }
        foreach ($history as &$entry) $entry['used'] = $used[$entry['id']] ?? [];
        unset($entry);
    }
    return [
        'battle' => $battle, 'protection' => protectionState($db, $baseId),
        'trophies' => (int) dbQuery($db, 'SELECT trophies FROM bases WHERE id = ?', [$baseId])->fetchColumn(),
        'search_fee' => raidFee($db, $baseId), 'history' => $history,
        'leaderboard' => $db->query('SELECT name, trophies FROM bases ORDER BY trophies DESC, id LIMIT 10')->fetchAll(),
    ];
}
