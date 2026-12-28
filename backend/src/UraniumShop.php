<?php
declare(strict_types=1);

function uraniumGameplayRules(PDO $db): array
{
    return expansionRules($db, 'uranium')['rules'];
}

function uraniumPurchaseWeek(PDO $db, int $now): ?array
{
    $weeks = dbQuery($db, 'SELECT starts_at, ends_at FROM uranium_purchase_weeks
        WHERE starts_at <= ? AND ends_at > ? ORDER BY starts_at DESC LIMIT 2', [$now, $now])->fetchAll();
    return count($weeks) === 1 ? $weeks[0] : null;
}

function uraniumWeekTotals(PDO $db, int $start, int $baseId, ?int $clanId): array
{
    $personal = dbQuery($db, 'SELECT COALESCE(SUM(quantity), 0) FROM uranium_purchases WHERE base_id = ? AND week_start = ?',
        [$baseId, $start])->fetchColumn();
    $clan = $clanId === null ? 0 : dbQuery($db, 'SELECT COALESCE(SUM(clan_credit), 0) FROM uranium_purchases
        WHERE clan_id = ? AND week_start = ?', [$clanId, $start])->fetchColumn();
    return ['personal' => (int) $personal, 'clan' => (int) $clan];
}

function uraniumSkillLevels(PDO $db, int $baseId): array
{
    return dbQuery($db, 'SELECT skill_id, skill_level FROM personal_clan_skills WHERE base_id = ? ORDER BY skill_id',
        [$baseId])->fetchAll(PDO::FETCH_KEY_PAIR);
}

function uraniumHallLevel(PDO $db, int $baseId): int
{
    return (int) dbQuery($db, "SELECT level FROM base_objects WHERE base_id = ? AND code = 'TOW_1'", [$baseId])->fetchColumn();
}

function uraniumShopStatus(PDO $db, int $accountId): array
{
    $baseId = raidBaseId($db, $accountId);
    $rules = uraniumGameplayRules($db);
    $week = uraniumPurchaseWeek($db, time());
    $member = clanMembership($db, $baseId);
    $clanId = $member ? (int) $member['id'] : null;
    $levels = uraniumSkillLevels($db, $baseId);
    $skills = [];
    foreach ($rules['ClanSkill'] as $id => $skill) {
        $level = (int) ($levels[$id] ?? 0);
        $skills[] = ['id' => (int) $id, 'level' => $level, 'current' => $skill[$level] ?? null,
            'next' => $skill[$level + 1] ?? null];
    }
    return uraniumStatus($db, $baseId) + [
        'purchase_week' => $week,
        'weekly_totals' => $week ? uraniumWeekTotals($db, (int) $week['starts_at'], $baseId, $clanId) : null,
        'shop' => $rules['Uranium']['config'],
        'skills' => $skills,
        'hall_level' => uraniumHallLevel($db, $baseId),
        'clan_level' => $member ? (int) $member['level'] : null,
    ];
}

function buyUranium(PDO $db, array &$base, ?array $clan, array $body, array $rules, string $key, int $now): array
{
    $config = $rules['Uranium']['config'];
    $quantity = $body['quantity'] ?? null;
    $unit = (int) $config['unit'];
    $limit = (int) $config['maxBuy'];
    requireEconomy(is_int($quantity) && $quantity >= $unit && $quantity <= $limit && $quantity % $unit === 0,
        'Số Uranium mua phải theo nấc của cửa hàng.', 422);
    $week = uraniumPurchaseWeek($db, $now);
    requireEconomy($week !== null, 'Chưa có lịch tuần đã xác minh cho cửa hàng Uranium.', 503);
    $baseId = (int) $base['id'];
    $status = uraniumStatus($db, $baseId);
    requireEconomy($status['temple'] !== null, 'Cần hoàn thành Đền Thờ cấp 1.');
    requireEconomy($status['personal_balance'] + $quantity <= $status['temple']['capacity'], 'Kho Uranium cá nhân không đủ chỗ.');
    $clanId = $clan ? (int) $clan['id'] : null;
    $weekStart = (int) $week['starts_at'];
    $totals = uraniumWeekTotals($db, $weekStart, $baseId, $clanId);
    requireEconomy($totals['personal'] + $quantity <= $limit, 'Đã vượt giới hạn mua Uranium trong tuần.');
    $credit = $clanId === null ? 0 : intdiv($quantity * (int) $config['contributedRate'], 100);
    if ($credit > 0) {
        $capacity = $rules['WorldMap']['clan'][(int) $clan['level'] - 1]['maxCapacity'] ?? 0;
        // The recovered client does not establish how the old server clipped a contribution.
        requireEconomy($totals['clan'] + $credit <= $config['maxContribution']
            && $status['clan']['balance'] + $credit <= $capacity, 'Bang không đủ hạn mức hoặc sức chứa cho toàn bộ phần cống hiến.');
    }
    $price = (int) ($quantity * $config['price']);
    applyResource($db, $base, 'premium_g', -$price, $key, 'uranium_purchase');
    dbQuery($db, 'INSERT INTO personal_uranium (base_id, balance) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE balance = balance + VALUES(balance)', [$baseId, $quantity]);
    if ($credit > 0) {
        dbQuery($db, 'INSERT INTO clan_uranium (clan_id, balance) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE balance = balance + VALUES(balance)', [$clanId, $credit]);
    }
    dbQuery($db, 'INSERT INTO uranium_purchases (base_id, operation_key, week_start, clan_id, quantity, price_g, clan_credit)
        VALUES (?, ?, ?, ?, ?, ?, ?)', [$baseId, $key, $weekStart, $clanId, $quantity, $price, $credit]);
    return ['action' => 'buy', 'quantity' => $quantity, 'price_g' => $price, 'clan_credit' => $credit];
}

function upgradePersonalClanSkill(PDO $db, int $baseId, ?array $clan, array $body, array $rules, string $key): array
{
    requireEconomy($clan !== null, 'Cần gia nhập bang để nâng kỹ năng.', 403);
    requireEconomy(uraniumHallLevel($db, $baseId) >= 7, 'Cần Nhà Chính cấp 7 để mở kỹ năng bang.', 403);
    $id = $body['skill_id'] ?? null;
    $expected = $body['expected_level'] ?? null;
    requireEconomy(is_int($id) && isset($rules['ClanSkill'][$id]) && is_int($expected) && $expected >= 0,
        'Kỹ năng hoặc cấp hiện tại không hợp lệ.', 422);
    $level = (int) (uraniumSkillLevels($db, $baseId)[$id] ?? 0);
    requireEconomy($expected === $level, 'Cấp kỹ năng đã thay đổi, hãy tải lại.');
    $next = $rules['ClanSkill'][$id][$level + 1] ?? null;
    requireEconomy($next !== null, 'Kỹ năng đã đạt cấp tối đa.');
    requireEconomy($level + 1 <= $clan['level'], 'Cấp kỹ năng vượt cấp bang.');
    spendPersonalUranium($db, $baseId, (int) $next['uranium'], $key);
    dbQuery($db, 'INSERT INTO personal_clan_skills (base_id, skill_id, skill_level) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE skill_level = VALUES(skill_level)', [$baseId, $id, $level + 1]);
    return ['action' => 'upgrade_skill', 'skill_id' => $id, 'level' => $level + 1, 'cost' => (int) $next['uranium']];
}

function uraniumShopAction(PDO $db, int $accountId, array $body, int $now): array
{
    $action = $body['action'] ?? null;
    requireEconomy(in_array($action, ['buy', 'upgrade_skill'], true), 'Thao tác Uranium không hợp lệ.', 422);
    [$key, $hash] = namespacedOperationKey('uranium', $body);
    $baseId = raidBaseId($db, $accountId);
    $clanId = clanMembership($db, $baseId)['id'] ?? null;
    $db->beginTransaction();
    $clan = $clanId === null ? null : lockClan($db, (int) $clanId);
    $base = lockVillage($db, $accountId);
    $prior = readOperationResult($db, $baseId, $key, $hash);
    if ($prior !== null) {
        $db->commit();
        return ['result' => $prior];
    }
    requireEconomy((clanMembership($db, $baseId)['id'] ?? null) === $clanId, 'Bang đã thay đổi, hãy tải lại.');
    settleVillage($db, $baseId, $now);
    $rules = uraniumGameplayRules($db);
    $result = $action === 'buy' ? buyUranium($db, $base, $clan, $body, $rules, $key, $now)
        : upgradePersonalClanSkill($db, $baseId, $clan, $body, $rules, $key);
    recordOperationResult($db, $baseId, $key, $hash, $result);
    $db->commit();
    return ['result' => $result];
}
