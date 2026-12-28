<?php
declare(strict_types=1);

const CLAN_MEMBER_LIMIT = 50;

function clanMembership(PDO $db, int $baseId): ?array
{
    $row = dbQuery($db, 'SELECT c.*, m.role FROM clan_members m JOIN clans c ON c.id = m.clan_id
        WHERE m.base_id = ?', [$baseId])->fetch();
    return $row ?: null;
}

function lockClan(PDO $db, int $id): array
{
    $clan = dbQuery($db, 'SELECT * FROM clans WHERE id = ? FOR UPDATE', [$id])->fetch();
    requireEconomy($clan !== false, 'Không tìm thấy bang.', 404);
    return $clan;
}

function clanTargetId(mixed $value): int
{
    requireEconomy(is_int($value) && $value > 0, 'Mã bang hoặc thành viên không hợp lệ.', 422);
    return $value;
}

function requiresClanRole(array $membership): void
{
    requireEconomy(in_array($membership['role'], ['leader', 'officer'], true), 'Cần quyền bang chủ hoặc phó bang.', 403);
}

function addClanMember(PDO $db, array $clan, array $base): void
{
    requireEconomy(clanMembership($db, (int) $base['id']) === null, 'Làng đã thuộc một bang.');
    requireEconomy($base['trophies'] >= $clan['min_trophies'], 'Chưa đủ Cúp để vào bang.');
    $count = dbQuery($db, 'SELECT COUNT(*) FROM clan_members WHERE clan_id = ?', [$clan['id']])->fetchColumn();
    requireEconomy((int) $count < CLAN_MEMBER_LIMIT, 'Bang đã đủ thành viên.');
    dbQuery($db, 'INSERT INTO clan_members (base_id, clan_id, role) VALUES (?, ?, ?)', [$base['id'], $clan['id'], 'member']);
    dbQuery($db, 'DELETE FROM clan_join_requests WHERE base_id = ?', [$base['id']]);
}

function reinforcementRows(PDO $db, int $baseId, ?string $purpose = null): array
{
    $sql = 'SELECT i.donation_id, i.quantity_remaining AS quantity, d.code, d.level, r.purpose
        FROM reinforcement_inventory i JOIN reinforcement_donations d ON d.id = i.donation_id
        JOIN reinforcement_requests r ON r.id = d.request_id
        WHERE i.base_id = ? AND i.quantity_remaining > 0 AND d.category = "troop"';
    $params = [$baseId];
    if ($purpose !== null) {
        $sql .= ' AND r.purpose = ?';
        $params[] = $purpose;
    }
    return dbQuery($db, $sql . ' ORDER BY i.donation_id', $params)->fetchAll();
}

function reinforcementCapacity(PDO $db, int $baseId): int
{
    $value = dbQuery($db, "SELECT JSON_VALUE(c.attributes, '$.troopCapacity')
        FROM base_objects o JOIN catalog_entries c USING (category, code, level)
        LEFT JOIN builder_jobs j ON j.object_id = o.id AND j.action = 'build'
        WHERE o.base_id = ? AND o.code = 'CLC_1' AND j.object_id IS NULL LIMIT 1", [$baseId])->fetchColumn();
    return (int) $value;
}

function reinforcementSpace(array $rows, array $rules): int
{
    $used = 0;
    foreach ($rows as $row) {
        $used += $row['quantity'] * (int) ($rules[$row['code']]['housingSpace'] ?? 0);
    }
    return $used;
}

function clanStatus(PDO $db, int $accountId): array
{
    $baseId = raidBaseId($db, $accountId);
    $member = clanMembership($db, $baseId);
    $directory = $db->query('SELECT c.id,c.name,c.description,c.min_trophies,c.join_policy,COUNT(m.base_id) AS member_count
        FROM clans c LEFT JOIN clan_members m ON m.clan_id = c.id GROUP BY c.id ORDER BY c.id LIMIT 50')->fetchAll();
    $requests = [];
    $applications = [];
    $members = [];
    $chat = [];
    if ($member) {
        $chat = dbQuery($db, 'SELECT m.id, b.name AS sender, m.message, m.battle_id, m.created_at
            FROM clan_chat m JOIN bases b ON b.id = m.sender_base_id
            WHERE m.clan_id = ? ORDER BY m.id DESC LIMIT 50', [$member['id']])->fetchAll();
        $members = dbQuery($db, 'SELECT m.base_id, m.role, b.name, b.trophies FROM clan_members m
            JOIN bases b ON b.id = m.base_id WHERE m.clan_id = ? ORDER BY m.joined_at, m.base_id', [$member['id']])->fetchAll();
        $requests = dbQuery($db, 'SELECT r.id, r.recipient_base_id, r.purpose, b.name
            FROM reinforcement_requests r JOIN bases b ON b.id = r.recipient_base_id
            WHERE r.clan_id = ? AND r.closed_at IS NULL ORDER BY r.id DESC', [$member['id']])->fetchAll();
        if ($member['role'] !== 'member') {
            $applications = dbQuery($db, 'SELECT r.base_id, b.name, b.trophies FROM clan_join_requests r
                JOIN bases b ON b.id = r.base_id WHERE r.clan_id = ? ORDER BY r.requested_at', [$member['id']])->fetchAll();
        }
    }
    $reinforcements = reinforcementRows($db, $baseId);
    $donatable = dbQuery($db, "SELECT code, level, quantity FROM army_inventory
        WHERE base_id = ? AND category = 'troop' AND quantity > 0 AND code IN ('ARM_1','ARM_2','ARM_4')
        ORDER BY code, level", [$baseId])->fetchAll();
    return [
        'base_id' => $baseId, 'clan' => $member, 'directory' => $directory, 'members' => $members,
        'chat' => array_reverse($chat),
        'requests' => $requests, 'applications' => $applications, 'reinforcements' => $reinforcements,
        'capacity' => reinforcementCapacity($db, $baseId),
        'used_space' => reinforcementSpace($reinforcements, productionRules($db)['troop']), 'donatable' => $donatable,
    ];
}

function donateClanTroops(PDO $db, array $clan, int $donor, array $body): array
{
    $request = dbQuery($db, 'SELECT * FROM reinforcement_requests WHERE id = ? AND clan_id = ? AND closed_at IS NULL',
        [clanTargetId($body['request_id'] ?? null), $clan['id']])->fetch();
    requireEconomy((bool) $request, 'Yêu cầu viện binh đã đóng hoặc thuộc bang khác.', 404);
    $recipient = (int) $request['recipient_base_id'];
    requireEconomy($donor !== $recipient, 'Bạn cần gửi quân cho một thành viên khác.', 422);
    requireEconomy((clanMembership($db, $donor)['id'] ?? null) === $clan['id']
        && (clanMembership($db, $recipient)['id'] ?? null) === $clan['id'], 'Hai làng phải cùng bang.');
    $now = time();
    settleVillage($db, $recipient, $now);
    settleProduction($db, $donor, $now);
    $code = $body['code'] ?? null;
    $level = $body['level'] ?? null;
    $quantity = $body['quantity'] ?? null;
    requireEconomy(in_array($code, PVE_UNIT_CODES, true) && is_int($level) && $level > 0
        && is_int($quantity) && $quantity > 0 && $quantity <= 50, 'Thông tin quân viện không hợp lệ.', 422);
    $rules = productionRules($db)['troop'];
    $used = reinforcementSpace(reinforcementRows($db, $recipient), $rules);
    $capacity = reinforcementCapacity($db, $recipient);
    $space = $quantity * (int) $rules[$code]['housingSpace'];
    requireEconomy($used + $space <= $capacity, 'Nhà Bang của người nhận không còn đủ chỗ.');
    $removed = dbQuery($db, "UPDATE army_inventory SET quantity = quantity - ?
        WHERE base_id = ? AND category = 'troop' AND code = ? AND level = ? AND quantity >= ?",
        [$quantity, $donor, $code, $level, $quantity])->rowCount();
    requireEconomy($removed === 1, 'Kho quân không đủ số lượng gửi.');
    dbQuery($db, "INSERT INTO reinforcement_donations (request_id, donor_base_id, category, code, level, quantity)
        VALUES (?, ?, 'troop', ?, ?, ?)", [$request['id'], $donor, $code, $level, $quantity]);
    $donationId = (int) $db->lastInsertId();
    dbQuery($db, 'INSERT INTO reinforcement_inventory (base_id, donation_id, quantity_remaining) VALUES (?, ?, ?)',
        [$recipient, $donationId, $quantity]);
    if ($used + $space >= $capacity) {
        dbQuery($db, 'UPDATE reinforcement_requests SET closed_at = UTC_TIMESTAMP(3)
            WHERE recipient_base_id = ? AND closed_at IS NULL', [$recipient]);
    }
    return ['action' => 'donate', 'donation_id' => $donationId];
}

function defenseGarrison(PDO $db, int $baseId, array $buildings): array
{
    $castle = null;
    foreach ($buildings as $building) {
        if ($building['code'] === 'CLC_1') {
            $castle = $building;
            break;
        }
    }
    if ($castle === null) {
        return [];
    }
    $rows = reinforcementRows($db, $baseId, 'defense');
    if ($rows === []) {
        return [];
    }
    $rules = productionRules($db)['troop'];
    $levels = productionLevels($db)['troop'];
    $army = [];
    foreach ($rows as $row) {
        $code = $row['code'];
        if (!in_array($code, PVE_UNIT_CODES, true) || !isset($levels[$code][$row['level']])) {
            continue;
        }
        $unit = battleUnit($row, $rules[$code], $levels[$code][$row['level']], (int) $row['quantity']);
        $army[] = $unit;
    }
    $config = catalogAttributes($db, 'CLC_1', $castle['level']);
    return ['castle_id' => $castle['id'], 'trigger_range' => (int) ($config['range'] ?? 8), 'army' => $army];
}

function clanAction(PDO $db, int $accountId, array $body): array
{
    $action = $body['action'] ?? null;
    requireEconomy(in_array($action, ['create','join','approve','decline','leave','request','cancel_request','donate','chat','share_replay'], true),
        'Thao tác bang không hợp lệ.', 422);
    $baseId = raidBaseId($db, $accountId);
    [$key, $hash] = namespacedOperationKey('clan', $body);
    $membership = clanMembership($db, $baseId);
    $db->beginTransaction();
    $clanId = $action === 'join' ? clanTargetId($body['clan_id'] ?? null) : ($membership['id'] ?? null);
    $clan = $clanId === null ? null : lockClan($db, (int) $clanId);
    // Donation takes both base locks in numeric order after the clan lock.
    if ($action !== 'donate') {
        if (in_array($action, ['approve','decline'], true)) {
            lockRaidBases($db, $baseId, clanTargetId($body['base_id'] ?? null));
        } else {
            lockVillage($db, $accountId);
        }
    } else {
        $recipient = dbQuery($db, 'SELECT recipient_base_id FROM reinforcement_requests WHERE id = ?',
            [clanTargetId($body['request_id'] ?? null)])->fetchColumn();
        requireEconomy($recipient !== false, 'Không tìm thấy yêu cầu viện binh.', 404);
        lockRaidBases($db, $baseId, (int) $recipient);
    }
    $prior = readOperationResult($db, $baseId, $key, $hash);
    if ($prior !== null) {
        $db->commit();
        return ['result' => $prior];
    }
    $current = clanMembership($db, $baseId);
    if (!in_array($action, ['create','join'], true)) {
        requireEconomy($current !== null && $clan !== null && $current['id'] === $clan['id'], 'Bạn cần gia nhập bang.', 403);
    }
    $result = ['action' => $action];
    switch ($action) {
        case 'create':
            requireEconomy($current === null, 'Bạn đã thuộc một bang.');
            $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
            $description = $body['description'] ?? '';
            $policy = $body['join_policy'] ?? 'open';
            $minimum = $body['min_trophies'] ?? 0;
            requireEconomy(mb_strlen($name) >= 3 && mb_strlen($name) <= 80 && is_string($description)
                && mb_strlen($description) <= 512 && in_array($policy, ['open','approval','closed'], true)
                && is_int($minimum) && $minimum >= 0 && $minimum <= 100000, 'Thông tin bang không hợp lệ.', 422);
            try {
                dbQuery($db, 'INSERT INTO clans (name, description, min_trophies, join_policy) VALUES (?, ?, ?, ?)',
                    [$name, $description, $minimum, $policy]);
            } catch (PDOException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                    throw new ApiError(409, 'Tên bang đã tồn tại.');
                }
                throw $error;
            }
            $result['clan_id'] = (int) $db->lastInsertId();
            dbQuery($db, "INSERT INTO clan_members (base_id, clan_id, role) VALUES (?, ?, 'leader')", [$baseId, $result['clan_id']]);
            dbQuery($db, 'DELETE FROM clan_join_requests WHERE base_id = ?', [$baseId]);
            break;
        case 'join':
            requireEconomy($current === null && $clan['join_policy'] !== 'closed', 'Bạn đã có bang hoặc bang đang đóng.');
            $base = lockVillage($db, $accountId);
            requireEconomy($base['trophies'] >= $clan['min_trophies'], 'Chưa đủ Cúp để vào bang.');
            if ($clan['join_policy'] === 'open') {
                addClanMember($db, $clan, $base);
            } else {
                dbQuery($db, 'INSERT IGNORE INTO clan_join_requests (clan_id, base_id) VALUES (?, ?)', [$clan['id'], $baseId]);
                $result['pending'] = true;
            }
            $result['clan_id'] = $clan['id'];
            break;
        case 'approve':
        case 'decline':
            requiresClanRole($current);
            $applicant = $body['base_id'];
            requireEconomy(dbQuery($db, 'SELECT 1 FROM clan_join_requests WHERE clan_id = ? AND base_id = ?',
                [$clan['id'], $applicant])->fetchColumn() !== false, 'Không tìm thấy đơn gia nhập.', 404);
            if ($action === 'approve') {
                $base = dbQuery($db, 'SELECT id,trophies FROM bases WHERE id = ?', [$applicant])->fetch();
                addClanMember($db, $clan, $base);
            } else {
                dbQuery($db, 'DELETE FROM clan_join_requests WHERE clan_id = ? AND base_id = ?', [$clan['id'], $applicant]);
            }
            break;
        case 'leave':
            requireEconomy($current['role'] !== 'leader', 'Bang chủ cần chuyển quyền trước khi rời bang.');
            dbQuery($db, 'DELETE FROM clan_members WHERE base_id = ?', [$baseId]);
            dbQuery($db, 'UPDATE reinforcement_requests SET closed_at = UTC_TIMESTAMP(3)
                WHERE recipient_base_id = ? AND closed_at IS NULL', [$baseId]);
            break;
        case 'request':
            $purpose = $body['purpose'] ?? null;
            requireEconomy(in_array($purpose, ['attack','defense'], true), 'Chọn viện binh công hoặc thủ.', 422);
            settleVillage($db, $baseId, time());
            requireEconomy(reinforcementCapacity($db, $baseId) >
                reinforcementSpace(reinforcementRows($db, $baseId), productionRules($db)['troop']), 'Nhà Bang đã đầy hoặc đang xây.');
            requireEconomy(dbQuery($db, 'SELECT 1 FROM reinforcement_requests WHERE recipient_base_id = ?
                AND purpose = ? AND closed_at IS NULL', [$baseId, $purpose])->fetchColumn() === false,
                'Bạn đã có yêu cầu cùng mục đích.');
            dbQuery($db, 'INSERT INTO reinforcement_requests (clan_id, recipient_base_id, purpose) VALUES (?, ?, ?)',
                [$clan['id'], $baseId, $purpose]);
            $result['request_id'] = (int) $db->lastInsertId();
            break;
        case 'cancel_request':
            $changed = dbQuery($db, 'UPDATE reinforcement_requests SET closed_at = UTC_TIMESTAMP(3)
                WHERE id = ? AND recipient_base_id = ? AND closed_at IS NULL',
                [clanTargetId($body['request_id'] ?? null), $baseId])->rowCount();
            requireEconomy($changed === 1, 'Không tìm thấy yêu cầu của bạn.', 404);
            break;
        case 'donate':
            $result = donateClanTroops($db, $clan, $baseId, $body);
            break;
        case 'chat':
        case 'share_replay':
            $message = null;
            $battleId = null;
            if ($action === 'chat') {
                $message = is_string($body['message'] ?? null) ? trim($body['message']) : '';
                requireEconomy($message !== '' && mb_strlen($message) <= 300, 'Tin nhắn cần từ 1 đến 300 ký tự.', 422);
            } else {
                $battleId = clanTargetId($body['battle_id'] ?? null);
                requireEconomy(raidReplayParticipant(raidBattle($db, $battleId), $baseId), 'Không tìm thấy bản xem lại của bạn.', 404);
            }
            dbQuery($db, 'INSERT INTO clan_chat (clan_id, sender_base_id, message, battle_id) VALUES (?, ?, ?, ?)',
                [$clan['id'], $baseId, $message, $battleId]);
            $result['message_id'] = (int) $db->lastInsertId();
            break;
    }
    recordOperationResult($db, $baseId, $key, $hash, $result);
    $db->commit();
    return ['result' => $result];
}
