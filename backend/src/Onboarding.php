<?php
declare(strict_types=1);

const ONBOARDING_PROGRAM = 'OnboardingV1';

function onboardingInstance(string $program, string $code): string
{
    return $program . ':' . $code;
}

function onboardingAssignment(PDO $db, int $baseId): array
{
    // Callers hold the base lock so assigning rules and seeding objectives is atomic.
    $assignment = dbQuery($db, 'SELECT program_code, rules_snapshot FROM onboarding_assignments WHERE base_id = ?',
        [$baseId])->fetch();
    if ($assignment) {
        return ['program' => $assignment['program_code'], 'steps' => json_decode($assignment['rules_snapshot'], true, 512, JSON_THROW_ON_ERROR)];
    }

    $raw = dbQuery($db, 'SELECT attributes FROM catalog_rules WHERE code = ?', [ONBOARDING_PROGRAM])->fetchColumn();
    if ($raw === false) {
        throw new RuntimeException('Onboarding rules are missing.');
    }
    $steps = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    dbQuery($db, 'INSERT INTO onboarding_assignments (base_id, program_code, rules_snapshot) VALUES (?, ?, ?)',
        [$baseId, ONBOARDING_PROGRAM, $raw]);
    foreach ($steps as $step) {
        dbQuery($db, 'INSERT INTO player_objectives (base_id, config_code, instance_key, target_count)
            VALUES (?, ?, ?, ?)', [$baseId, ONBOARDING_PROGRAM, onboardingInstance(ONBOARDING_PROGRAM, $step['code']), $step['target']]);
    }
    backfillOnboarding($db, $baseId, ONBOARDING_PROGRAM, $steps);
    return ['program' => ONBOARDING_PROGRAM, 'steps' => $steps];
}

function backfillOnboarding(PDO $db, int $baseId, string $program, array $steps): void
{
    // These facts can be proven for villages created before onboarding was installed.
    $facts = [
        'mine_collected' => "SELECT 1 FROM resource_ledger WHERE base_id = ? AND reason = 'collect' AND delta > 0 LIMIT 1",
        'building_completed' => 'SELECT 1 FROM village_operations v
            JOIN base_objects o ON o.base_id = v.base_id AND o.id = CAST(JSON_VALUE(v.result, "$.object_id") AS UNSIGNED)
            LEFT JOIN builder_jobs j ON j.object_id = o.id AND j.action = "build"
            WHERE v.base_id = ? AND JSON_VALUE(v.result, "$.action") = "build" AND j.object_id IS NULL LIMIT 1',
        'troop_completed' => "SELECT 1 FROM army_inventory WHERE base_id = ? AND category = 'troop' AND quantity > 0 LIMIT 1",
        'pve_completed' => "SELECT 1 FROM battles b WHERE b.attacker_base_id = ? AND b.mode = 'campaign'
            AND b.ended_at IS NOT NULL AND EXISTS (SELECT 1 FROM battle_commands c
             WHERE c.battle_id = b.id AND c.action = 'deploy_troop') LIMIT 1",
    ];
    foreach ($steps as $step) {
        $fact = $facts[$step['event']] ?? null;
        if ($step['target'] === 1 && $fact !== null && dbQuery($db, $fact, [$baseId])->fetchColumn() !== false) {
            dbQuery($db, 'UPDATE player_objectives SET current_count = target_count, completed_at = UTC_TIMESTAMP(3)
                WHERE base_id = ? AND instance_key = ? AND completed_at IS NULL',
                [$baseId, onboardingInstance($program, $step['code'])]);
        }
    }
}

function recordGameplayEvent(PDO $db, int $baseId, string $kind, string $eventKey, int $occurredAt): void
{
    $assignment = onboardingAssignment($db, $baseId);
    $inserted = dbQuery($db, 'INSERT INTO objective_events (base_id, event_key, kind, occurred_at)
        SELECT ?, ?, ?, FROM_UNIXTIME(?) FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM objective_events WHERE base_id = ? AND event_key = ?)',
        [$baseId, $eventKey, $kind, $occurredAt, $baseId, $eventKey])->rowCount();
    if ($inserted === 0) {
        return;
    }
    foreach ($assignment['steps'] as $step) {
        if ($step['event'] === $kind) {
            dbQuery($db, 'UPDATE player_objectives
                SET completed_at = CASE WHEN current_count + 1 >= target_count THEN UTC_TIMESTAMP(3) ELSE NULL END,
                    current_count = LEAST(target_count, current_count + 1)
                WHERE base_id = ? AND instance_key = ? AND completed_at IS NULL',
                [$baseId, onboardingInstance($assignment['program'], $step['code'])]);
        }
    }
    applyTimedProgress($db, $baseId, $kind, $occurredAt);
}

function onboardingView(PDO $db, array $village, array $capacity): array
{
    $baseId = (int) $village['id'];
    $assignment = onboardingAssignment($db, $baseId);
    $rows = dbQuery($db, 'SELECT id, instance_key, current_count, target_count, completed_at, claimed_at
        FROM player_objectives WHERE base_id = ? AND config_code = ? AND event_run_id IS NULL',
        [$baseId, $assignment['program']])->fetchAll();
    $progress = array_column($rows, null, 'instance_key');
    $previousClaimed = true;
    foreach ($assignment['steps'] as &$step) {
        $key = onboardingInstance($assignment['program'], $step['code']);
        $row = $progress[$key];
        $step += $row;
        $step['unlocked'] = $previousClaimed;
        $step['missing_room'] = [];
        foreach ($step['reward'] as $resource => $amount) {
            if (isset($capacity[$resource]) && $village[$resource] + $amount > $capacity[$resource]) {
                $step['missing_room'][$resource] = $village[$resource] + $amount - $capacity[$resource];
            }
        }
        $step['claimable'] = $previousClaimed && $row['completed_at'] !== null
            && $row['claimed_at'] === null && $step['missing_room'] === [];
        $previousClaimed = $previousClaimed && $row['claimed_at'] !== null;
    }
    unset($step);
    return $assignment;
}

function claimOnboarding(PDO $db, int $accountId, array $body): array
{
    $objectiveId = $body['objective_id'] ?? null;
    requireEconomy(is_int($objectiveId) && $objectiveId > 0, 'Mã nhiệm vụ không hợp lệ.', 422);
    [$key, $hash] = namespacedOperationKey('objective', $body);
    $db->beginTransaction();
    $village = lockVillage($db, $accountId);
    $baseId = (int) $village['id'];
    $now = time();
    settleVillage($db, $baseId, $now);
    settleProduction($db, $baseId, $now);
    $prior = readOperationResult($db, $baseId, $key, $hash);
    if ($prior === null) {
        $view = onboardingView($db, $village, storageCapacity($db, $baseId));
        $step = array_column($view['steps'], null, 'id')[$objectiveId] ?? null;
        requireEconomy($step !== null, 'Không tìm thấy nhiệm vụ của bạn.', 404);
        $alreadyClaimed = $step['claimed_at'] !== null;
        if (!$alreadyClaimed) {
            requireEconomy($step['unlocked'], 'Hãy nhận thưởng nhiệm vụ trước.');
            requireEconomy($step['completed_at'] !== null, 'Nhiệm vụ chưa hoàn thành.');
            requireEconomy($step['missing_room'] === [], 'Kho chưa đủ chỗ. Hãy dùng bớt tài nguyên hoặc nâng cấp kho rồi nhận lại.');
            foreach ($step['reward'] as $resource => $amount) {
                if (!in_array($resource, ['gold', 'elixir', 'dark_elixir', 'premium_g'], true) || !is_int($amount) || $amount < 1) {
                    throw new RuntimeException('Invalid onboarding reward.');
                }
                applyResource($db, $village, $resource, $amount, "objective-reward:$objectiveId", 'onboarding_reward');
            }
            dbQuery($db, 'UPDATE player_objectives SET claimed_at = UTC_TIMESTAMP(3) WHERE id = ? AND base_id = ?',
                [$objectiveId, $baseId]);
        }
        $prior = [
            'action' => 'claim_objective', 'objective_id' => $objectiveId,
            'reward' => $step['reward'], 'already_claimed' => $alreadyClaimed,
        ];
        recordOperationResult($db, $baseId, $key, $hash, $prior);
    }
    $snapshot = villageSnapshot($db, $village, $now);
    $db->commit();
    return ['result' => $prior, 'village' => $snapshot];
}
