<?php
declare(strict_types=1);

function arenaTeamContext(PDO $db, int $baseId): array
{
    $config = expansionRules($db, 'arena')['rules']['Arena2']['config'];
    $hall = (int) dbQuery($db, "SELECT level FROM base_objects WHERE base_id = ? AND code = 'TOW_1'", [$baseId])->fetchColumn();
    return [
        'hall_level' => $hall, 'required_hall_level' => (int) $config['townhallLevelRequired'],
        'slots' => (int) $config['maxSlot'], 'unlocked' => $hall >= $config['townhallLevelRequired'],
    ];
}

function arenaTeamStatus(PDO $db, int $accountId): array
{
    $baseId = raidBaseId($db, $accountId);
    $teams = dbQuery($db, 'SELECT slot, troops, spells FROM arena_teams WHERE base_id = ? ORDER BY slot', [$baseId])->fetchAll();
    foreach ($teams as &$team) {
        $team['troops'] = json_decode($team['troops'], true, 512, JSON_THROW_ON_ERROR);
        $team['spells'] = json_decode($team['spells'], true, 512, JSON_THROW_ON_ERROR);
    }
    $active = dbQuery($db, 'SELECT slot FROM arena_active_team WHERE base_id = ?', [$baseId])->fetchColumn();
    return arenaTeamContext($db, $baseId) + ['teams' => $teams, 'active_slot' => $active === false ? null : (int) $active];
}

function arenaNormalizeTeam(mixed $entries, array $production, string $category): array
{
    requireEconomy(is_array($entries) && array_is_list($entries), 'Danh sách đội hình không hợp lệ.', 422);
    $team = [];
    $space = 0;
    foreach ($entries as $entry) {
        $code = $entry instanceof stdClass ? ($entry->code ?? null) : null;
        $quantity = $entry instanceof stdClass ? ($entry->quantity ?? null) : null;
        requireEconomy(is_string($code) && is_int($quantity) && $quantity > 0
            && $quantity <= $production['capacity'][$category] && !isset($team[$code]),
            'Mã hoặc số lượng trong đội hình không hợp lệ.', 422);
        $spaceEach = (int) ($production['rules'][$category][$code]['housingSpace'] ?? 0);
        requireEconomy($spaceEach > 0 && isset($production['levels'][$category][$code]),
            'Loại quân hoặc phép không có trong dữ liệu đội hình.', 422);
        $space += $quantity * $spaceEach;
        $team[$code] = ['code' => $code, 'quantity' => $quantity];
    }
    requireEconomy($space <= $production['capacity'][$category], 'Đội hình vượt sức chứa.', 422);
    return array_values($team);
}

function arenaTeamAction(PDO $db, int $accountId, array $body): array
{
    $action = $body['action'] ?? null;
    requireEconomy(in_array($action, ['save', 'select'], true), 'Thao tác đội hình không hợp lệ.', 422);
    $slot = $body['slot'] ?? null;
    [$key, $hash] = namespacedOperationKey('arena2-team', $body);
    $db->beginTransaction();
    $base = lockVillage($db, $accountId);
    $baseId = (int) $base['id'];
    $prior = readOperationResult($db, $baseId, $key, $hash);
    if ($prior !== null) {
        $db->commit();
        return ['result' => $prior];
    }
    settleVillage($db, $baseId, time());
    $context = arenaTeamContext($db, $baseId);
    requireEconomy($context['unlocked'], 'Nhà Chính chưa đủ cấp mở Đấu trường 2.', 403);
    requireEconomy(is_int($slot) && $slot >= 1 && $slot <= $context['slots'], 'Ô đội hình không hợp lệ.', 422);
    $result = ['action' => $action, 'slot' => $slot];
    if ($action === 'save') {
        $state = productionState($db, $baseId);
        $troops = arenaNormalizeTeam($body['troops'] ?? null, $state, 'troop');
        $spells = arenaNormalizeTeam($body['spells'] ?? [], $state, 'spell');
        requireEconomy($troops !== [], 'Cần chọn quân cho đội hình.', 422);
        dbQuery($db, 'INSERT INTO arena_teams (base_id, slot, troops, spells) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE troops = VALUES(troops), spells = VALUES(spells)', [
            $baseId, $slot, json_encode($troops, JSON_THROW_ON_ERROR), json_encode($spells, JSON_THROW_ON_ERROR),
        ]);
    } else {
        requireEconomy(dbQuery($db, 'SELECT 1 FROM arena_teams WHERE base_id = ? AND slot = ?', [$baseId, $slot])->fetchColumn() !== false,
            'Chưa lưu đội hình ở ô này.', 404);
        dbQuery($db, 'INSERT INTO arena_active_team (base_id, slot) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE slot = VALUES(slot)', [$baseId, $slot]);
    }
    recordOperationResult($db, $baseId, $key, $hash, $result);
    $db->commit();
    return ['result' => $result];
}
