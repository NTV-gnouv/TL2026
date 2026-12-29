<?php
declare(strict_types=1);

const PRACTICE_STAGE = 1001;

function pveNow(): int
{
    return (int) floor(microtime(true) * 1000);
}

function pveDate(int $milliseconds): string
{
    return gmdate('Y-m-d H:i:s', intdiv($milliseconds, 1000)) . sprintf('.%03d', $milliseconds % 1000);
}

function practiceStage(PDO $db): array
{
    $stage = dbQuery($db, 'SELECT * FROM campaign_stages WHERE id = ? AND defense_layout IS NOT NULL',
        [PRACTICE_STAGE])->fetch();
    if (!$stage) {
        throw new ApiError(503, 'Chưa có màn tập trận.');
    }
    return $stage;
}

function battleArmy(PDO $db, int $baseId, string $mode, array $stage): array
{
    $rules = productionRules($db)['troop'];
    $levels = productionLevels($db)['troop'];
    if ($mode === 'trial') {
        $rows = [];
        foreach (json_decode($stage['trial_army'], true, 512, JSON_THROW_ON_ERROR) as $code => $quantity) {
            $rows[] = ['code' => $code, 'level' => 1, 'quantity' => $quantity];
        }
    } else {
        $rows = dbQuery($db, "SELECT code, level, quantity FROM army_inventory
            WHERE base_id = ? AND category = 'troop' AND quantity > 0 ORDER BY code, level", [$baseId])->fetchAll();
        $rows = array_merge($rows, reinforcementRows($db, $baseId, 'attack'));
    }

    $army = [];
    foreach ($rows as $row) {
        $code = $row['code'];
        $level = (int) $row['level'];
        if (!isset($rules[$code], $levels[$code][$level]) || $row['quantity'] < 1) {
            continue;
        }
        $rule = $rules[$code];
        $stats = $levels[$code][$level];
        $quantity = (int) $row['quantity'];
        $army[] = battleUnit($row, $rule, $stats, $quantity);
    }
    return $army;
}

function battleUnit(array $row, array $rule, array $stats, int $quantity): array
{
    $code = $row['code'];
    $level = (int) $row['level'];
    $donation = isset($row['donation_id']) ? (int) $row['donation_id'] : null;
    return [
        'key' => $donation === null ? "$code:$level" : "aid:$donation",
        'code' => $code, 'level' => $level, 'quantity' => $quantity, 'donation_id' => $donation,
        'hp' => (int) $stats['hitpoints'], 'damage' => (int) $stats['damagePerAttack'],
        'range' => max(1, (int) floor($rule['attackRange'])),
        'attack_ticks' => max(1, (int) round($rule['attackSpeed'] * 1000 / PVE_TICK_MS)),
        'move_ticks' => max(1, (int) ceil(24 / $rule['moveSpeed'])),
        'favorite' => $rule['favoriteTarget'],
        'scale' => $rule['dmgScale'] ?? 1, 'wall_damage' => $stats['damageVsWalls'] ?? 0,
        'heal' => $stats['healsPerAttack'] ?? 0,
        'prefer_defense' => $rule['favoriteTarget'] === 'DEF',
    ];
}

function pveBattle(PDO $db, int $baseId, ?int $id = null): ?array
{
    $query = "SELECT b.*, s.attacker_snapshot, s.ruleset_code,
        TIMESTAMPDIFF(MICROSECOND, '1970-01-01 00:00:00', b.started_at) DIV 1000 AS started_ms,
        TIMESTAMPDIFF(MICROSECOND, '1970-01-01 00:00:00', b.ended_at) DIV 1000 AS ended_ms
        FROM battles b JOIN battle_setup s ON s.battle_id = b.id
        WHERE b.mode = 'campaign' AND b.attacker_base_id = ? AND b.stage_code = ?";
    $parameters = [$baseId, (string) PRACTICE_STAGE];
    if ($id !== null) {
        $query .= ' AND b.id = ?';
        $parameters[] = $id;
    }
    $row = dbQuery($db, $query . ' ORDER BY b.id DESC LIMIT 1', $parameters)->fetch();
    return $row ?: null;
}

function pveCommands(PDO $db, int $battleId): array
{
    $commands = dbQuery($db, 'SELECT sequence_no, elapsed_ms, action, payload FROM battle_commands
        WHERE battle_id = ? ORDER BY sequence_no', [$battleId])->fetchAll();
    foreach ($commands as &$command) {
        $command['payload'] = json_decode($command['payload'], true, 512, JSON_THROW_ON_ERROR);
    }
    unset($command);
    return $commands;
}

function simulatePve(array $battle, array $commands, int $now): array
{
    if ($battle['engine_version'] !== PVE_ENGINE) {
        throw new ApiError(409, 'Phiên bản mô phỏng trận này chưa sẵn sàng.');
    }
    return simulateBattle(
        json_decode($battle['defense_snapshot'], true, 512, JSON_THROW_ON_ERROR),
        json_decode($battle['attacker_snapshot'], true, 512, JSON_THROW_ON_ERROR),
        $commands,
        ($battle['ended_ms'] ?? $now) - $battle['started_ms'],
    );
}

function finalizePve(PDO $db, array &$village, array &$battle, array $state): void
{
    if ($battle['ended_at'] !== null || $state['end_reason'] === null) {
        return;
    }
    $score = $state['score'];
    $baseId = (int) $village['id'];
    $stage = practiceStage($db);
    $alreadyPaid = dbQuery($db, 'SELECT reward_claimed_at FROM campaign_progress WHERE base_id = ? AND stage_id = ?',
        [$baseId, PRACTICE_STAGE])->fetch();
    $claim = $score['stars'] > 0 && ($alreadyPaid['reward_claimed_at'] ?? null) === null;
    $loot = ['gold' => 0, 'elixir' => 0];
    if ($claim) {
        $capacity = storageCapacity($db, $baseId);
        foreach ($loot as $resource => &$amount) {
            $amount = max(0, min((int) $stage[$resource . '_reward'], $capacity[$resource] - $village[$resource]));
            if ($amount > 0) {
                applyResource($db, $village, $resource, $amount, 'battle-reward:' . $battle['id'], 'pve_reward');
            }
        }
        unset($amount);
    }
    $endedMs = $battle['started_ms'] + $state['elapsed_ms'];
    dbQuery($db, 'INSERT INTO campaign_progress
        (base_id, stage_id, best_stars, best_destruction_bp, reward_claimed_at)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE best_stars = GREATEST(best_stars, VALUES(best_stars)),
        best_destruction_bp = GREATEST(best_destruction_bp, VALUES(best_destruction_bp)),
        reward_claimed_at = COALESCE(reward_claimed_at, VALUES(reward_claimed_at))',
        [$baseId, PRACTICE_STAGE, $score['stars'], $score['destruction_bp'], $claim ? pveDate($endedMs) : null]);
    dbQuery($db, 'UPDATE battles SET ended_at = ?, stars = ?, destruction_bp = ?,
        town_hall_destroyed = ?, loot_gold = ?, loot_elixir = ? WHERE id = ? AND ended_at IS NULL',
        [pveDate($endedMs), $score['stars'], $score['destruction_bp'], (int) $score['hall_destroyed'], $loot['gold'], $loot['elixir'], $battle['id']]);
    if (dbQuery($db, "SELECT 1 FROM battle_commands WHERE battle_id = ? AND action = 'deploy_troop' LIMIT 1",
        [$battle['id']])->fetchColumn() !== false) {
        if (json_decode($battle['attacker_snapshot'], true)['mode'] === 'owned') {
            dbQuery($db, "UPDATE starter_tutorials SET post_stage='name_village'
                WHERE base_id=? AND stage='complete' AND post_stage='second_attack'", [$baseId]);
        }
        recordGameplayEvent($db, $baseId, 'pve_completed', 'pve:' . $battle['id'], intdiv($endedMs, 1000));
    }
    tutorialCounterattackWon($db, $village, (int) $battle['id'], $score['stars']);
    $battle['ended_at'] = true;
    $battle['ended_ms'] = $endedMs;
    $battle['loot_gold'] = $loot['gold'];
    $battle['loot_elixir'] = $loot['elixir'];
}

function pveView(?array $battle, ?array $state): ?array
{
    if (!$battle || !$state) {
        return null;
    }
    $setup = json_decode($battle['attacker_snapshot'], true, 512, JSON_THROW_ON_ERROR);
    $map = json_decode($battle['defense_snapshot'], true, 512, JSON_THROW_ON_ERROR);
    $map['buildings'] = $state['buildings'];
    return $state + [
        'deployment_blocked' => deploymentRows($map),
        'id' => $battle['id'], 'status' => $battle['ended_at'] === null ? 'active' : 'finished',
        'army_mode' => $setup['mode'], 'army' => $setup['army'],
        'width' => $map['width'], 'height' => $map['height'], 'duration_ms' => PVE_DURATION_MS,
        'rewards' => ['gold' => $battle['loot_gold'], 'elixir' => $battle['loot_elixir']],
    ];
}

function pveStatus(PDO $db, int $accountId): array
{
    $db->beginTransaction();
    $village = lockVillage($db, $accountId);
    $baseId = (int) $village['id'];
    $now = pveNow();
    settleVillage($db, $baseId, intdiv($now, 1000));
    $stage = practiceStage($db);
    $battle = pveBattle($db, $baseId);
    $state = null;
    if ($battle) {
        $state = simulatePve($battle, pveCommands($db, (int) $battle['id']), $now);
        finalizePve($db, $village, $battle, $state);
    }
    $progress = dbQuery($db, 'SELECT best_stars, best_destruction_bp, reward_claimed_at
        FROM campaign_progress WHERE base_id = ? AND stage_id = ?', [$baseId, PRACTICE_STAGE])->fetch();
    $layout = json_decode($stage['defense_layout'], true, 512, JSON_THROW_ON_ERROR);
    $preview = ['deployment_blocked' => deploymentRows($layout), 'width' => $layout['width'], 'height' => $layout['height'], 'buildings' => $layout['buildings'],
        'trial' => battleArmy($db, $baseId, 'trial', $stage), 'owned' => battleArmy($db, $baseId, 'owned', $stage)];
    $db->commit();
    return [
        'preview' => $preview,
        'stage' => array_intersect_key($stage, array_flip(['id', 'display_code', 'gold_reward', 'elixir_reward'])),
        'battle' => pveView($battle, $state),
        'progress' => $progress ?: null,
    ];
}

function startPractice(PDO $db, array &$village, array $body, int $now): int
{
    $mode = $body['army_mode'] ?? 'trial';
    requireEconomy(in_array($mode, ['trial', 'owned'], true), 'Chọn đội quân tập trận hoặc quân trong làng.', 422);
    $baseId = (int) $village['id'];
    tutorialCounterattackOpened($db, $baseId, $mode);
    $previous = pveBattle($db, $baseId);
    if ($previous && $previous['ended_at'] === null) {
        $state = simulatePve($previous, pveCommands($db, (int) $previous['id']), $now);
        finalizePve($db, $village, $previous, $state);
        requireEconomy($previous['ended_at'] !== null, 'Bạn đang có một trận chưa kết thúc.');
    }

    requireEconomy(!activeOutgoing($db, $baseId), 'Hãy kết thúc trận đang đánh trước khi bắt đầu.');
    $stage = practiceStage($db);
    $army = battleArmy($db, $baseId, $mode, $stage);
    if (array_key_exists('selection', $body)) {
        $selection = $body['selection'] instanceof stdClass ? (array) $body['selection'] : $body['selection'];
        requireEconomy(is_array($selection) && $selection, 'Chọn quân trước khi vào trận.', 422);
        $chosen = [];
        foreach ($army as $row) {
            $key = $row['key'];
            if (!array_key_exists($key, $selection)) continue;
            $n = $selection[$key];
            requireEconomy(is_int($n) && $n > 0 && $n <= $row['quantity'], 'Số quân không hợp lệ.', 422);
            $row['quantity'] = $n;
            $chosen[] = $row;
        }
        requireEconomy(count($chosen) === count($selection), 'Đội hình không còn hợp lệ.', 422);
        $army = $chosen;
    }
    requireEconomy($army !== [], 'Chưa có quân sẵn sàng. Hãy luyện quân trước khi tấn công.');
    dbQuery($db, "INSERT INTO battles (attacker_base_id, mode, stage_code, defense_snapshot, engine_version, started_at)
        VALUES (?, 'campaign', ?, ?, ?, ?)",
        [$baseId, (string) PRACTICE_STAGE, $stage['defense_layout'], PVE_ENGINE, pveDate($now)]);
    $id = (int) $db->lastInsertId();
    dbQuery($db, 'INSERT INTO battle_setup (battle_id, attacker_snapshot, ruleset_code) VALUES (?, ?, ?)',
        [$id, json_encode(['mode' => $mode, 'army' => $army], JSON_THROW_ON_ERROR), PVE_ENGINE]);
    dbQuery($db, "UPDATE starter_tutorials SET counterattack_id = ? WHERE base_id = ? AND stage = 'counterattack'",
        [$id, $baseId]);
    return $id;
}

function writePveCommand(PDO $db, array $battle, array $state, array $body, int $sequence): void
{
    requireEconomy($battle['ended_at'] === null && $state['end_reason'] === null, 'Trận đã kết thúc.');
    $action = $body['action'];
    $payload = [];
    if ($action === 'deploy_troop') {
        $unitKey = $body['unit_key'] ?? null;
        $x = $body['x'] ?? null;
        $y = $body['y'] ?? null;
        $map = json_decode($battle['defense_snapshot'], true, 512, JSON_THROW_ON_ERROR);
        $map['buildings'] = $state['buildings'];
        requireEconomy(is_int($x) && is_int($y) && isDeploymentTile($map, $x, $y),
            'Hãy thả quân bên ngoài vùng bảo vệ công trình.', 422);
        requireEconomy(is_string($unitKey) && ($state['remaining'][$unitKey] ?? 0) > 0, 'Loại quân này đã hết.');
        $payload = ['unit_key' => $unitKey, 'x' => $x, 'y' => $y];
        $setup = json_decode($battle['attacker_snapshot'], true, 512, JSON_THROW_ON_ERROR);
        if ($setup['mode'] === 'owned') {
            $unit = array_column($setup['army'], null, 'key')[$unitKey];
            if (isset($unit['donation_id'])) {
                $used = dbQuery($db, 'UPDATE reinforcement_inventory SET quantity_remaining = quantity_remaining - 1
                    WHERE base_id = ? AND donation_id = ? AND quantity_remaining > 0',
                    [$battle['attacker_base_id'], $unit['donation_id']])->rowCount();
            } else {
                $used = dbQuery($db, "UPDATE army_inventory SET quantity = quantity - 1
                    WHERE base_id = ? AND category = 'troop' AND code = ? AND level >= ? AND quantity > 0 ORDER BY level LIMIT 1",
                    [$battle['attacker_base_id'], $unit['code'], $unit['level']])->rowCount();
            }
            requireEconomy($used === 1, 'Kho quân hiện không đủ quân để thả.');
        }
    }
    dbQuery($db, 'INSERT INTO battle_commands (battle_id, sequence_no, elapsed_ms, action, payload)
        VALUES (?, ?, ?, ?, ?)', [$battle['id'], $sequence, $state['elapsed_ms'], $action, json_encode($payload, JSON_THROW_ON_ERROR)]);
}

function pveAction(PDO $db, int $accountId, array $body): array
{
    $action = $body['action'] ?? null;
    requireEconomy(in_array($action, ['start', 'deploy_troop', 'end'], true), 'Lệnh trận đấu không hợp lệ.', 422);
    $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
    requireEconomy(preg_match('/^[a-zA-Z0-9_-]{8,64}$/D', $key) === 1, 'Thiếu mã thao tác hợp lệ.', 422);
    $key = 'pve:' . $key;
    ksort($body);
    $hash = hash('sha256', json_encode($body, JSON_THROW_ON_ERROR));
    $db->beginTransaction();
    $village = lockVillage($db, $accountId);
    $baseId = (int) $village['id'];
    $now = pveNow();
    settleVillage($db, $baseId, intdiv($now, 1000));
    settleProduction($db, $baseId, intdiv($now, 1000));
    $prior = dbQuery($db, 'SELECT HEX(command_hash) AS command_hash, result FROM village_operations
        WHERE base_id = ? AND operation_key = ?', [$baseId, $key])->fetch();
    if ($prior) {
        requireEconomy(strtolower($prior['command_hash']) === $hash, 'Mã thao tác đã được dùng cho yêu cầu khác.');
        $result = json_decode($prior['result'], true, 512, JSON_THROW_ON_ERROR);
        $battle = pveBattle($db, $baseId, $result['battle_id']);
    } elseif ($action === 'start') {
        $battle = pveBattle($db, $baseId, startPractice($db, $village, $body, $now));
    } else {
        $id = $body['battle_id'] ?? null;
        requireEconomy(is_int($id) && $id > 0, 'Mã trận không hợp lệ.', 422);
        $battle = pveBattle($db, $baseId, $id);
        requireEconomy($battle !== null, 'Không tìm thấy trận.', 404);
        $commands = pveCommands($db, (int) $battle['id']);
        $state = simulatePve($battle, $commands, $now);
        finalizePve($db, $village, $battle, $state);
        if ($battle['ended_at'] !== null && $action === 'deploy_troop') {
            // Persist a naturally completed match even if a late deployment was rejected.
            $db->commit();
            throw new ApiError(409, 'Trận đã kết thúc.');
        }
        if ($battle['ended_at'] === null) {
            writePveCommand($db, $battle, $state, $body, count($commands) + 1);
        }
    }
    $state = simulatePve($battle, pveCommands($db, (int) $battle['id']), $now);
    finalizePve($db, $village, $battle, $state);
    if (!$prior) {
        dbQuery($db, 'INSERT INTO village_operations (base_id, operation_key, command_hash, result)
            VALUES (?, ?, UNHEX(?), ?)', [$baseId, $key, $hash, json_encode(['battle_id' => $battle['id']], JSON_THROW_ON_ERROR)]);
    }
    $db->commit();
    return ['battle' => pveView($battle, $state)];
}
