<?php
declare(strict_types=1);

const WAR_PREPARATION_SECONDS = 60;
const WAR_ATTACK_SECONDS = 1800;
const WAR_MAX_ATTACKS = 2;

function latestWar(PDO $db, int $clanId): ?array
{
    $war = dbQuery($db, 'SELECT w.*, a.name AS clan_one_name, b.name AS clan_two_name
        FROM clan_wars w JOIN clans a ON a.id = w.clan_one_id JOIN clans b ON b.id = w.clan_two_id
        WHERE w.clan_one_id = ? OR w.clan_two_id = ? ORDER BY w.id DESC LIMIT 1', [$clanId, $clanId])->fetch();
    return $war ?: null;
}

function lockWar(PDO $db, int $warId): array
{
    $row = dbQuery($db, 'SELECT * FROM clan_wars WHERE id = ? FOR UPDATE', [$warId])->fetch();
    requireEconomy((bool) $row, 'Không tìm thấy bang chiến.', 404);
    return $row;
}

function warEpoch(string $utc): int
{
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp();
}

function warPhase(array $war, int $now): string
{
    if ($war['finalized_at'] !== null || $now >= warEpoch($war['ends_at'])) {
        return 'finished';
    }
    return $now < warEpoch($war['attack_at']) ? 'preparation' : 'attack';
}

function availableRoster(PDO $db, int $clanId, int $size): array
{
    return dbQuery($db, "SELECT m.base_id FROM clan_members m JOIN bases b ON b.id = m.base_id
        WHERE m.clan_id = ? ORDER BY FIELD(m.role,'leader','officer','member'), b.trophies DESC, m.base_id LIMIT ?",
        [$clanId, $size])->fetchAll(PDO::FETCH_COLUMN);
}

function queueClanWar(PDO $db, int $baseId, array $body, string $key, string $hash): array
{
    $member = clanMembership($db, $baseId);
    requireEconomy($member !== null, 'Bạn cần gia nhập bang.', 403);
    requiresClanRole($member);
    $priorWar = latestWar($db, (int) $member['id']);
    if ($priorWar && $priorWar['finalized_at'] === null && warPhase($priorWar, time()) === 'finished') {
        finishClanWar($db, (int) $priorWar['id']);
    }
    $db->beginTransaction();
    $db->query('SELECT id FROM clan_match_gate WHERE id = 1 FOR UPDATE')->fetchColumn();
    lockClan($db, (int) $member['id']);
    $current = clanMembership($db, $baseId);
    requireEconomy($current && $current['id'] === $member['id'], 'Bạn cần gia nhập bang.', 403);
    requiresClanRole($current);
    $prior = readOperationResult($db, $baseId, $key, $hash);
    if ($prior !== null) {
        $db->commit();
        return $prior;
    }
    $clanId = (int) $member['id'];
    $result = ['action' => $body['action']];
    if ($body['action'] === 'leave_queue') {
        dbQuery($db, 'DELETE FROM clan_war_queue WHERE clan_id = ?', [$clanId]);
    } else {
        $size = $body['size'] ?? 1;
        requireEconomy(is_int($size) && $size >= 1 && $size <= 5, 'Đội bang chiến cần 1 đến 5 người.', 422);
        $war = latestWar($db, $clanId);
        requireEconomy(!$war || $war['finalized_at'] !== null, 'Bang đang có một cuộc chiến chưa kết thúc.');
        $roster = availableRoster($db, $clanId, $size);
        requireEconomy(count($roster) === $size, 'Bang chưa đủ thành viên cho đội hình này.');
        dbQuery($db, 'INSERT INTO clan_war_queue (clan_id, roster_size) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE roster_size = VALUES(roster_size), queued_at = UTC_TIMESTAMP(3)', [$clanId, $size]);
        $opponents = dbQuery($db, 'SELECT clan_id FROM clan_war_queue WHERE clan_id <> ? AND roster_size = ?
            ORDER BY queued_at, clan_id LIMIT 10', [$clanId, $size])->fetchAll(PDO::FETCH_COLUMN);
        foreach ($opponents as $candidate) {
            $opponent = (int) $candidate;
            lockClan($db, $opponent);
            $otherWar = latestWar($db, $opponent);
            $otherRoster = availableRoster($db, $opponent, $size);
            if (count($otherRoster) !== $size || ($otherWar && $otherWar['finalized_at'] === null)) {
                dbQuery($db, 'DELETE FROM clan_war_queue WHERE clan_id = ?', [$opponent]);
                continue;
            }
            $now = time();
            dbQuery($db, 'INSERT INTO clan_wars (clan_one_id, clan_two_id, preparation_at, attack_at, ends_at)
                VALUES (?, ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?), FROM_UNIXTIME(?))', [
                $clanId, $opponent, $now, $now + WAR_PREPARATION_SECONDS,
                $now + WAR_PREPARATION_SECONDS + WAR_ATTACK_SECONDS,
            ]);
            $result['war_id'] = $warId = (int) $db->lastInsertId();
            $baseIds = array_merge($roster, $otherRoster);
            sort($baseIds, SORT_NUMERIC);
            foreach ($baseIds as $id) {
                $base = dbQuery($db, 'SELECT * FROM bases WHERE id = ? FOR UPDATE', [$id])->fetch();
                settleVillage($db, (int) $id, $now);
                $map = raidSnapshot($db, $base);
                dbQuery($db, 'INSERT INTO clan_war_roster (war_id, base_id, side, defense_snapshot) VALUES (?, ?, ?, ?)',
                    [$warId, $id, in_array($id, $roster, true) ? 1 : 2, json_encode($map, JSON_THROW_ON_ERROR)]);
            }
            dbQuery($db, 'DELETE FROM clan_war_queue WHERE clan_id IN (?, ?)', [$clanId, $opponent]);
            break;
        }
        $result['queued'] = !isset($result['war_id']);
    }
    recordOperationResult($db, $baseId, $key, $hash, $result);
    $db->commit();
    return $result;
}

function warBattle(PDO $db, int $id): ?array
{
    $row = dbQuery($db, "SELECT b.*, s.attacker_snapshot, a.war_id,
        TIMESTAMPDIFF(MICROSECOND, '1970-01-01 00:00:00', b.started_at) DIV 1000 AS started_ms,
        TIMESTAMPDIFF(MICROSECOND, '1970-01-01 00:00:00', b.ended_at) DIV 1000 AS ended_ms
        FROM clan_war_attacks a JOIN battles b ON b.id = a.battle_id
        JOIN battle_setup s ON s.battle_id = b.id WHERE b.id = ? AND b.mode = 'war'", [$id])->fetch();
    return $row ?: null;
}

function finalizeWarBattle(PDO $db, array &$battle, array $state): void
{
    if ($battle['ended_at'] !== null || $state['end_reason'] === null) {
        return;
    }
    $end = $battle['started_ms'] + $state['elapsed_ms'];
    $score = $state['score'];
    dbQuery($db, 'UPDATE battles SET ended_at = ?, stars = ?, destruction_bp = ?, town_hall_destroyed = ?
        WHERE id = ? AND ended_at IS NULL', [
        pveDate($end), $score['stars'], $score['destruction_bp'], (int) $score['hall_destroyed'], $battle['id'],
    ]);
    $battle['ended_at'] = true;
    $battle['ended_ms'] = $end;
}

function warBoard(PDO $db, int $warId): array
{
    $result = [
        1 => ['stars' => 0, 'destruction_bp' => 0, 'defeated_bases' => 0],
        2 => ['stars' => 0, 'destruction_bp' => 0, 'defeated_bases' => 0],
    ];
    $best = [];
    $scores = dbQuery($db, 'SELECT a.defender_base_id, r.side, b.stars, b.destruction_bp
        FROM clan_war_attacks a JOIN battles b ON b.id = a.battle_id
        JOIN clan_war_roster r ON r.war_id = a.war_id AND r.base_id = a.attacker_base_id
        WHERE a.war_id = ? AND b.ended_at IS NOT NULL
        ORDER BY b.stars DESC, b.destruction_bp DESC, b.id', [$warId]);
    foreach ($scores as $score) {
        if (isset($best[$score['defender_base_id']])) {
            continue;
        }
        $best[$score['defender_base_id']] = $score;
        $side = $score['side'];
        $result[$side]['stars'] += $score['stars'];
        $result[$side]['destruction_bp'] += $score['destruction_bp'];
        $result[$side]['defeated_bases'] += (int) ($score['stars'] > 0);
    }
    return $result;
}

function finishClanWar(PDO $db, int $id): void
{
    $db->beginTransaction();
    $war = lockWar($db, $id);
    $now = pveNow();
    if ($war['finalized_at'] === null && warPhase($war, intdiv($now, 1000)) === 'finished') {
        $open = dbQuery($db, 'SELECT a.battle_id FROM clan_war_attacks a JOIN battles b ON b.id = a.battle_id
            WHERE a.war_id = ? AND b.ended_at IS NULL', [$id])->fetchAll(PDO::FETCH_COLUMN);
        foreach ($open as $battleId) {
            $battle = warBattle($db, (int) $battleId);
            $state = simulateRaid($battle, pveCommands($db, (int) $battleId), $now);
            finalizeWarBattle($db, $battle, $state);
        }
        $board = warBoard($db, $id);
        $compare = [$board[1]['stars'], $board[1]['destruction_bp']] <=> [$board[2]['stars'], $board[2]['destruction_bp']];
        $winner = $compare === 0 ? null : ($compare > 0 ? $war['clan_one_id'] : $war['clan_two_id']);
        $players = dbQuery($db, 'SELECT r.base_id, r.side FROM clan_war_roster r WHERE r.war_id = ?
            AND EXISTS (SELECT 1 FROM clan_war_attacks a JOIN battles b ON b.id = a.battle_id
                WHERE a.war_id = r.war_id AND a.attacker_base_id = r.base_id AND b.ended_at IS NOT NULL
                AND EXISTS (SELECT 1 FROM battle_commands cmd WHERE cmd.battle_id = b.id AND cmd.action = "deploy_troop"))
            ORDER BY r.base_id', [$id])->fetchAll();
        foreach ($players as $player) {
            $base = dbQuery($db, 'SELECT * FROM bases WHERE id = ? FOR UPDATE', [$player['base_id']])->fetch();
            $baseId = (int) $base['id'];
            settleVillage($db, $baseId, intdiv($now, 1000));
            $clanId = $player['side'] === 1 ? $war['clan_one_id'] : $war['clan_two_id'];
            $limit = $winner === null ? 100 : ($winner === $clanId ? 300 : 60);
            $capacity = storageCapacity($db, $baseId);
            $grant = [];
            foreach (['gold', 'elixir'] as $resource) {
                $grant[$resource] = max(0, min($limit, $capacity[$resource] - $base[$resource]));
                if ($grant[$resource] > 0) {
                    applyResource($db, $base, $resource, $grant[$resource], "war-reward:$id", 'clan_war_reward');
                }
            }
            dbQuery($db, 'INSERT INTO clan_war_rewards VALUES (?, ?, ?, ?)', [$id, $baseId, $grant['gold'], $grant['elixir']]);
        }
        dbQuery($db, 'UPDATE clan_wars SET finalized_at = UTC_TIMESTAMP(3), winner_clan_id = ? WHERE id = ?',
            [$winner, $id]);
    }
    $db->commit();
}

function latestWarBattle(PDO $db, int $warId, int $baseId): ?int
{
    $id = dbQuery($db, 'SELECT battle_id FROM clan_war_attacks
        WHERE war_id = ? AND attacker_base_id = ? ORDER BY battle_id DESC LIMIT 1', [$warId, $baseId])->fetchColumn();
    return $id === false ? null : (int) $id;
}

function warBattleView(PDO $db, int $id, int $baseId): array
{
    $preview = warBattle($db, $id);
    requireEconomy($preview && $preview['attacker_base_id'] === $baseId, 'Không tìm thấy trận của bạn.', 404);
    $db->beginTransaction();
    lockWar($db, (int) $preview['war_id']);
    $battle = warBattle($db, $id);
    $state = simulateRaid($battle, pveCommands($db, $id), pveNow());
    finalizeWarBattle($db, $battle, $state);
    $db->commit();
    return raidView($battle, $state);
}

function startWarBattle(PDO $db, int $baseId, array $war, array $body, int $now): int
{
    requireEconomy(warPhase($war, intdiv($now, 1000)) === 'attack', 'Bang chiến chưa ở pha tấn công.');
    requireEconomy($now + PVE_DURATION_MS <= warEpoch($war['ends_at']) * 1000, 'Không còn đủ thời gian để mở lượt đánh.');
    $target = clanTargetId($body['target_base_id'] ?? null);
    $sides = dbQuery($db, 'SELECT base_id, side, defense_snapshot FROM clan_war_roster
        WHERE war_id = ? AND base_id IN (?, ?)', [$war['id'], $baseId, $target])->fetchAll();
    $roster = array_column($sides, null, 'base_id');
    requireEconomy(isset($roster[$baseId], $roster[$target]) && $roster[$baseId]['side'] !== $roster[$target]['side'],
        'Chỉ thành viên trong đội hình được đánh làng của phe đối phương.', 403);
    $previous = latestWarBattle($db, (int) $war['id'], $baseId);
    if ($previous !== null) {
        $old = warBattle($db, $previous);
        if ($old['ended_at'] === null) {
            finalizeWarBattle($db, $old, simulateRaid($old, pveCommands($db, $previous), $now));
        }
    }
    requireEconomy(!activeOutgoing($db, $baseId), 'Hãy kết thúc trận đang đánh trước.');
    $count = (int) dbQuery($db, 'SELECT COUNT(*) FROM clan_war_attacks WHERE war_id = ? AND attacker_base_id = ?',
        [$war['id'], $baseId])->fetchColumn();
    requireEconomy($count < WAR_MAX_ATTACKS, 'Bạn đã hết lượt đánh bang chiến.');
    settleProduction($db, $baseId, intdiv($now, 1000));
    $army = battleArmy($db, $baseId, 'owned', []);
    requireEconomy($army !== [], 'Cần quân đã huấn luyện hoặc quân viện công.');
    dbQuery($db, "INSERT INTO battles (attacker_base_id, defender_base_id, mode, defense_snapshot, engine_version, started_at)
        VALUES (?, ?, 'war', ?, ?, ?)", [$baseId, $target, $roster[$target]['defense_snapshot'], RAID_ENGINE, pveDate($now)]);
    $battleId = (int) $db->lastInsertId();
    dbQuery($db, 'INSERT INTO battle_setup (battle_id, attacker_snapshot, ruleset_code) VALUES (?, ?, ?)', [
        $battleId, json_encode(['mode' => 'owned', 'army' => $army, 'fee_gold' => 0], JSON_THROW_ON_ERROR), RAID_ENGINE,
    ]);
    dbQuery($db, 'INSERT INTO clan_war_attacks VALUES (?, ?, ?, ?)', [$war['id'], $battleId, $baseId, $target]);
    return $battleId;
}

function warAction(PDO $db, int $accountId, array $body): array
{
    $action = $body['action'] ?? null;
    requireEconomy(in_array($action, ['queue','leave_queue','start','deploy_troop','end'], true),
        'Thao tác bang chiến không hợp lệ.', 422);
    $baseId = raidBaseId($db, $accountId);
    [$key, $hash] = namespacedOperationKey('war', $body);
    if ($action === 'queue' || $action === 'leave_queue') {
        return ['result' => queueClanWar($db, $baseId, $body, $key, $hash)];
    }
    $warId = clanTargetId($body['war_id'] ?? null);
    $db->beginTransaction();
    $war = lockWar($db, $warId);
    $base = lockVillage($db, $accountId);
    $prior = readOperationResult($db, $baseId, $key, $hash);
    $now = pveNow();
    $accepted = true;
    if ($prior !== null) {
        $id = $prior['battle_id'];
    } elseif ($action === 'start') {
        $membership = clanMembership($db, $baseId);
        requireEconomy($membership !== null && in_array($membership['id'], [$war['clan_one_id'], $war['clan_two_id']], true),
            'Bạn cần là thành viên của một trong hai bang.', 403);
        $id = startWarBattle($db, (int) $base['id'], $war, $body, $now);
    } else {
        $id = clanTargetId($body['battle_id'] ?? null);
        $battle = warBattle($db, $id);
        requireEconomy($battle !== null && $battle['war_id'] === $warId && $battle['attacker_base_id'] === $baseId,
            'Không tìm thấy trận của bạn.', 404);
        $commands = pveCommands($db, $id);
        $state = simulateRaid($battle, $commands, $now);
        $accepted = $state['end_reason'] === null && $battle['ended_at'] === null;
        if ($accepted) {
            writePveCommand($db, $battle, $state, $body, count($commands) + 1);
        }
    }
    $battle = warBattle($db, $id);
    $state = simulateRaid($battle, pveCommands($db, $id), $now);
    finalizeWarBattle($db, $battle, $state);
    if (!$accepted && $action === 'deploy_troop') {
        $db->commit();
        throw new ApiError(409, 'Trận đã kết thúc.');
    }
    if ($prior === null) {
        recordOperationResult($db, $baseId, $key, $hash, ['battle_id' => $id]);
    }
    $db->commit();
    return ['battle' => raidView($battle, $state)];
}

function warStatus(PDO $db, int $accountId): array
{
    $baseId = raidBaseId($db, $accountId);
    $member = clanMembership($db, $baseId);
    if (!$member) {
        return ['war' => null, 'queue' => null, 'battle' => null, 'can_queue' => false];
    }
    $clanId = (int) $member['id'];
    $queue = dbQuery($db, 'SELECT roster_size FROM clan_war_queue WHERE clan_id = ?', [$clanId])->fetch() ?: null;
    $war = latestWar($db, $clanId);
    $canQueue = $member['role'] !== 'member';
    if (!$war) {
        return ['war' => null, 'queue' => $queue, 'battle' => null, 'can_queue' => $canQueue];
    }
    $now = time();
    $phase = warPhase($war, $now);
    if ($phase === 'finished' && $war['finalized_at'] === null) {
        finishClanWar($db, (int) $war['id']);
        $war = latestWar($db, $clanId);
    }
    $id = (int) $war['id'];
    $side = $war['clan_one_id'] === $clanId ? 1 : 2;
    $roster = dbQuery($db, 'SELECT r.base_id, r.side, b.name FROM clan_war_roster r JOIN bases b ON b.id = r.base_id
        WHERE r.war_id = ? ORDER BY r.side, r.base_id', [$id])->fetchAll();
    $battleId = latestWarBattle($db, $id, $baseId);
    $battle = $battleId === null ? null : warBattleView($db, $battleId, $baseId);
    $used = (int) dbQuery($db, 'SELECT COUNT(*) FROM clan_war_attacks WHERE war_id = ? AND attacker_base_id = ?',
        [$id, $baseId])->fetchColumn();
    $reward = dbQuery($db, 'SELECT gold, elixir FROM clan_war_rewards WHERE war_id = ? AND base_id = ?',
        [$id, $baseId])->fetch() ?: null;
    $war['phase'] = $phase;
    $war['preparation_epoch'] = warEpoch($war['preparation_at']);
    $war['attack_epoch'] = warEpoch($war['attack_at']);
    $war['end_epoch'] = warEpoch($war['ends_at']);
    return [
        'war' => $war, 'queue' => $queue, 'can_queue' => $canQueue, 'side' => $side, 'base_id' => $baseId,
        'roster' => $roster, 'board' => warBoard($db, $id), 'moves_left' => WAR_MAX_ATTACKS - $used,
        'reward' => $reward, 'battle' => $battle, 'server_time' => $now,
    ];
}
