<?php
declare(strict_types=1);

function expansionRules(PDO $db, string $mode): array
{
    $keys = match ($mode) {
        'clan_challenge' => ['WarClan'],
        'arena' => ['Arena', 'Arena2'],
        'world_islands' => ['WorldMap', 'IslandMap'],
        'resource_island' => ['ResourcefulIsland'],
        'uranium' => ['Uranium', 'ClanSkill', 'WorldMap'],
        default => throw new ApiError(404, 'Không tìm thấy cấu hình chế độ.'),
    };
    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $rows = dbQuery($db, "SELECT code, attributes FROM catalog_rules WHERE code IN ($placeholders)", $keys)->fetchAll();
    requireEconomy(count($rows) === count($keys), 'Dữ liệu XAPK của chế độ chưa được nhập đầy đủ.', 503);
    $rules = [];
    foreach ($rows as $row) {
        $rules[$row['code']] = json_decode($row['attributes'], true, 512, JSON_THROW_ON_ERROR);
    }
    if ($mode === 'uranium') {
        $rules['temple'] = dbQuery($db, "SELECT level,
            CAST(JSON_VALUE(attributes, '$.townHallLevelRequired') AS UNSIGNED) AS town_hall_required,
            CAST(JSON_VALUE(attributes, '$.maxCapUranium') AS UNSIGNED) AS uranium_capacity
            FROM catalog_entries WHERE category = 'building' AND code = 'KQB_3' ORDER BY level")->fetchAll();
        requireEconomy($rules['temple'] !== [], 'Thiếu cấu hình Đền Thờ.', 503);
    }
    return ['mode' => $mode, 'rules' => $rules];
}
