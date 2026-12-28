<?php
declare(strict_types=1);

const TUTORIAL_DEFENSE_MS = 18000;
const TUTORIAL_LAST_SPAWN_MS = 3500;
const TUTORIAL_REWARD_G = 50;
const TUTORIAL_VILLAGE_REWARD_G = 50;

function tutorialState(PDO $db, int $baseId): ?array
{
    $row = dbQuery($db, "SELECT stage, cannon_id, defense_finished_ms, counterattack_id,
        TIMESTAMPDIFF(MICROSECOND, '1970-01-01 00:00:00', defense_started_at) DIV 1000 AS started_ms,
        completed_at, post_stage, post_supply_gold, post_completed_at FROM starter_tutorials WHERE base_id = ?", [$baseId])->fetch();
    return $row ? $row + ['reward_g' => TUTORIAL_REWARD_G, 'village_reward_g' => TUTORIAL_VILLAGE_REWARD_G] : null;
}

function tutorialCannonPlaced(PDO $db, int $baseId, int $cannonId): void
{
    dbQuery($db, "UPDATE starter_tutorials SET stage = 'build_cannon', cannon_id = ?
        WHERE base_id = ? AND stage = 'place_cannon'", [$cannonId, $baseId]);
}

function tutorialCannonBuilt(PDO $db, int $baseId, int $cannonId): void
{
    dbQuery($db, "UPDATE starter_tutorials SET stage = 'defense_ready'
        WHERE base_id = ? AND stage = 'build_cannon' AND cannon_id = ?", [$baseId, $cannonId]);
}

function tutorialDefenseSnapshot(PDO $db, array $base, int $cannonId): array
{
    $map = raidSnapshot($db, $base);
    $buildings = array_column($map['buildings'], null, 'id');
    $cannon = $buildings[$cannonId] ?? null;
    requireEconomy($cannon !== null && $cannon['code'] === 'DEF_1', 'Cần hoàn thành Pháo trước.');
    // Keep the practice wave in range so the new defense participates at every legal placement.
    $blocked = blockedBattleTiles($buildings, $map['width']);
    $cells = [];
    for ($y = max(0, $cannon['y'] - 3); $y < min($map['height'], $cannon['y'] + $cannon['h'] + 3); $y++) {
        for ($x = max(0, $cannon['x'] - 3); $x < min($map['width'], $cannon['x'] + $cannon['w'] + 3); $x++) {
            if (!isset($blocked[$y * $map['width'] + $x]) && gridDistance($x, $y, $cannon) <= 3) {
                $cells[] = ['x' => $x, 'y' => $y, 'distance' => gridDistance($x, $y, $cannon)];
            }
        }
    }
    // Buildings can surround the cannon later in onboarding. Use another open tile if needed.
    if (!$cells) {
        for ($y = 0; $y < $map['height'] && !$cells; $y++) {
            for ($x = 0; $x < $map['width']; $x++) {
                if (!isset($blocked[$y * $map['width'] + $x])) {
                    $cells[] = ['x' => $x, 'y' => $y, 'distance' => gridDistance($x, $y, $cannon)];
                    break;
                }
            }
        }
    }
    requireEconomy((bool) $cells, 'Cần một ô trống để chạy trận thủ làng.');
    usort($cells, static fn (array $a, array $b): int => abs($a['distance'] - 2) <=> abs($b['distance'] - 2));
    $army = [[
        'key' => 'tutorial_bot', 'code' => 'BOT', 'quantity' => 4, 'hp' => 18, 'range' => 1, 'damage' => 5,
        'attack_ticks' => 4, 'move_ticks' => 2, 'prefer_defense' => true,
    ]];
    $commands = [];
    foreach ([500, 1500, 2500, TUTORIAL_LAST_SPAWN_MS] as $i => $elapsed) {
        $cell = $cells[$i % count($cells)];
        $commands[] = [
            'action' => 'deploy_troop', 'sequence_no' => $i + 1,
            'elapsed_ms' => $elapsed, 'payload' => ['unit_key' => 'tutorial_bot', 'x' => $cell['x'], 'y' => $cell['y']],
        ];
    }
    $commands[] = ['action' => 'end', 'sequence_no' => 5, 'elapsed_ms' => TUTORIAL_DEFENSE_MS, 'payload' => []];
    return ['map' => $map, 'setup' => ['army' => $army], 'commands' => $commands];
}

function tutorialDefenseView(PDO $db, int $baseId, array &$tutorial, int $now): ?array
{
    if ($tutorial['started_ms'] === null) {
        return null;
    }
    $raw = dbQuery($db, 'SELECT defense_snapshot FROM starter_tutorials WHERE base_id = ?', [$baseId])->fetchColumn();
    $snapshot = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $map = $snapshot['map'];
    $elapsed = $tutorial['defense_finished_ms'] ?? min(TUTORIAL_DEFENSE_MS, max(0, $now - $tutorial['started_ms']));
    $state = simulateBattle($map, $snapshot['setup'], $snapshot['commands'], $elapsed);
    $repelled = $state['elapsed_ms'] >= TUTORIAL_LAST_SPAWN_MS && $state['units'] === [];
    $finished = $state['end_reason'] !== null || $repelled || $tutorial['defense_finished_ms'] !== null;
    if ($finished && $tutorial['stage'] === 'defending') {
        dbQuery($db, "UPDATE starter_tutorials SET stage = 'counterattack', defense_finished_ms = ?
            WHERE base_id = ? AND stage = 'defending'", [$state['elapsed_ms'], $baseId]);
        $tutorial['stage'] = 'counterattack';
        $tutorial['defense_finished_ms'] = $state['elapsed_ms'];
    }
    return $state + [
        'width' => $map['width'], 'height' => $map['height'], 'duration_ms' => TUTORIAL_DEFENSE_MS,
        'finished' => $finished, 'repelled' => $repelled,
    ];
}

function tutorialRequest(PDO $db, int $accountId, bool $start): array
{
    $db->beginTransaction();
    $base = lockVillage($db, $accountId);
    $baseId = (int) $base['id'];
    $now = pveNow();
    settleVillage($db, $baseId, intdiv($now, 1000));
    $tutorial = tutorialState($db, $baseId);
    if ($start) {
        requireEconomy($tutorial !== null, 'Tài khoản này không có hướng dẫn tân thủ.', 404);
        // A retry resumes the current wave or returns its already saved result.
        if ($tutorial['started_ms'] === null) {
            requireEconomy($tutorial['stage'] === 'defense_ready', 'Hãy hoàn thành Pháo trước khi thủ làng.');
            $snapshot = tutorialDefenseSnapshot($db, $base, (int) $tutorial['cannon_id']);
            dbQuery($db, "UPDATE starter_tutorials SET stage = 'defending', defense_started_at = ?, defense_snapshot = ?
                WHERE base_id = ?", [pveDate($now), json_encode($snapshot, JSON_THROW_ON_ERROR), $baseId]);
            $tutorial = tutorialState($db, $baseId);
        }
    }
    $defense = $tutorial ? tutorialDefenseView($db, $baseId, $tutorial, $now) : null;
    $db->commit();
    return ['tutorial' => $tutorial, 'defense' => $defense];
}

function tutorialCounterattackOpened(PDO $db, int $baseId, string $mode): void
{
    $tutorial = tutorialState($db, $baseId);
    $step = guidedStep($tutorial);
    if ($step && $tutorial['stage'] === 'complete') {
        requireEconomy($step === 'second_attack' && $mode === 'owned', 'Hãy thực hiện nhiệm vụ tân thủ trước.');
    }
    if (!$tutorial || $tutorial['stage'] === 'complete') {
        return;
    }
    requireEconomy($tutorial['stage'] === 'counterattack', 'Hãy đặt Pháo và hoàn thành đợt thủ làng trước.');
    requireEconomy($mode === 'trial', 'Dùng quân tập trận cho lượt phản công tân thủ.', 422);
}

function tutorialCounterattackWon(PDO $db, array &$village, int $battleId, int $stars): void
{
    if ($stars < 1) {
        return;
    }
    $changed = dbQuery($db, "UPDATE starter_tutorials SET stage = 'complete', completed_at = UTC_TIMESTAMP(3)
        WHERE base_id = ? AND stage = 'counterattack' AND counterattack_id = ?",
        [$village['id'], $battleId])->rowCount();
    if ($changed === 1) {
        applyResource($db, $village, 'premium_g', TUTORIAL_REWARD_G, 'tutorial-reward:v1', 'tutorial_reward');
    }
}

/** Advance from confirmed village state while the caller holds the base lock. */
function advanceVillageTutorial(PDO $db, array &$village, ?array $tutorial): ?array
{
    if (!$tutorial || $tutorial['stage'] !== 'complete' || $tutorial['post_stage'] === 'done') {
        return $tutorial;
    }
    $baseId = (int) $village['id'];
    $initial = $tutorial['post_stage'];
    $stage = $initial;
    $completed = [];
    $hallUnderUpgrade = false;
    foreach ($village['objects'] as $object) {
        if ($object['category'] === 'building' && $object['job_action'] !== 'build') {
            $code = $object['code'];
            $completed[$code] = max($completed[$code] ?? 0, (int) $object['level']);
            if ($code === 'TOW_1' && $object['job_action'] === 'upgrade') {
                $hallUnderUpgrade = true;
            }
        }
    }
    $trained = null;
    $supply = $tutorial['post_supply_gold'];
    while (true) {
        $next = match ($stage) {
            'guided_builder' => count($village['builders']) >= 2 ? 'build_pump' : null,
            'build_pump' => isset($completed['RES_2']) ? 'oil_store' : null,
            'oil_store' => isset($completed['STO_2']) ? 'gold_store' : null,
            'gold_store' => isset($completed['STO_1']) ? 'barracks' : null,
            'barracks' => isset($completed['BAR_1']) ? 'muster' : null,
            'muster' => array_sum(array_column(array_filter($village['production']['inventory'],
                static fn($a) => $a['code'] === 'ARM_1'), 'quantity')) >= 20 ? 'second_attack' : null,
            'guided_hall' => ($completed['TOW_1'] ?? 0) >= 2 ? 'done' : null,
            'buy_builder' => count($village['builders']) >= 2 ? 'build_gold_storage' : null,
            'build_gold_storage' => isset($completed['STO_1']) ? 'build_elixir_storage' : null,
            'build_elixir_storage' => isset($completed['STO_2']) ? 'train_troops' : null,
            'train_troops' => ($trained ??= hasTrainedForTutorial($db, $baseId)) ? 'upgrade_hall' : null,
            'upgrade_hall' => ($completed['TOW_1'] ?? 0) >= 2 ? 'done' : null,
            default => null,
        };
        if ($next === null) {
            break;
        }
        if ($next === 'upgrade_hall' && ($completed['TOW_1'] ?? 0) < 2 && !$hallUnderUpgrade) {
            $cost = (int) (catalogAttributes($db, 'TOW_1', 2)['gold'] ?? 0);
            $supply = max(0, min($cost, $village['capacity']['gold']) - $village['gold']);
            if ($supply > 0) {
                applyResource($db, $village, 'gold', $supply, 'tutorial-upgrade-supply:v1', 'tutorial_upgrade_supply');
            }
        }
        if ($next === 'done') {
            applyResource($db, $village, 'premium_g', TUTORIAL_VILLAGE_REWARD_G,
                'tutorial-village-reward:v1', 'tutorial_village_reward');
        }
        $stage = $next;
    }
    if ($stage === 'guided_hall' && !$hallUnderUpgrade && !$tutorial['post_supply_gold']) {
        $cost = (int) catalogAttributes($db, 'TOW_1', 2)['gold'];
        $supply = max(0, min($cost, $village['capacity']['gold']) - $village['gold']);
        if ($supply > 0) {
            applyResource($db, $village, 'gold', $supply, 'tutorial-upgrade-supply:v1', 'tutorial_upgrade_supply');
        }
    }
    if ($stage === $initial && $supply === $tutorial['post_supply_gold']) {
        return $tutorial;
    }
    dbQuery($db, "UPDATE starter_tutorials SET post_stage = ?, post_supply_gold = ?,
        post_completed_at = CASE WHEN ? = 'done' THEN UTC_TIMESTAMP(3) ELSE NULL END
        WHERE base_id = ?", [$stage, $supply, $stage, $baseId]);
    return tutorialState($db, $baseId);
}

function hasTrainedForTutorial(PDO $db, int $baseId): bool
{
    return dbQuery($db, "SELECT 1 FROM objective_events WHERE base_id = ? AND kind = 'troop_completed' LIMIT 1",
        [$baseId])->fetchColumn() !== false;
}

function guidedStep(?array $tutorial): ?string
{
    if (!$tutorial || !in_array($tutorial['post_stage'], ['guided_builder','build_pump','oil_store','gold_store',
        'barracks','muster','second_attack','name_village','guided_hall'], true)) {
        return null;
    }
    return $tutorial['stage'] === 'complete' ? $tutorial['post_stage'] : $tutorial['stage'];
}

function checkGuidedAction(?string $step, array $body): void
{
    if (!$step) return;
    $action = $body['action'] ?? '';
    if (in_array($action, ['quote_finish','quick_finish','collect'], true)) return;
    $allowed = match ($step) {
        'guided_builder' => $action === 'buy_builder',
        'muster' => $action === 'train' && ($body['code'] ?? '') === 'ARM_1',
        'guided_hall' => $action === 'upgrade',
        'name_village' => $action === 'name_village',
        default => $action === 'build' && ($body['code'] ?? '') === ([
            'place_cannon'=>'DEF_1','build_pump'=>'RES_2','oil_store'=>'STO_2',
            'gold_store'=>'STO_1','barracks'=>'BAR_1',
        ][$step] ?? null),
    };
    requireEconomy($allowed, 'Hãy hoàn thành bước hướng dẫn hiện tại.');
}

function nameVillage(PDO $db, array &$village, array $body): array
{
    requireEconomy(guidedStep(tutorialState($db, $village['id'])) === 'name_village', 'Chưa đến bước đặt tên.');
    $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
    requireEconomy((bool) preg_match('/\A[\p{L}\p{M}\p{N} _.-]{1,80}\z/u', $name), 'Tên làng không hợp lệ.', 422);
    dbQuery($db, 'UPDATE bases SET name = ? WHERE id = ?', [$name, $village['id']]);
    $village['name'] = $name;
    dbQuery($db, "UPDATE starter_tutorials SET post_stage='guided_hall' WHERE base_id=?", [$village['id']]);
    return ['action'=>'name_village','name'=>$name];
}
