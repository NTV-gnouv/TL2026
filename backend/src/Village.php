<?php
declare(strict_types=1);

const STARTER_TEMPLATE = 'apk_7_6_12';

function createStarterVillage(PDO $db, int $accountId, string $handle): void
{
    $template = dbQuery($db, 'SELECT * FROM starter_templates WHERE code = ?', [STARTER_TEMPLATE])->fetch();
    if (!$template) {
        throw new RuntimeException('Starter template is missing.');
    }
    dbQuery($db, 'INSERT INTO bases
        (account_id, name, map_width, map_height, gold, elixir, dark_elixir, premium_g)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
        $accountId, "Làng $handle", $template['map_width'], $template['map_height'],
        $template['gold'], $template['elixir'], $template['dark_elixir'], $template['premium_g'],
    ]);
    $baseId = (int) $db->lastInsertId();
    dbQuery($db, 'INSERT INTO starter_tutorials (base_id) VALUES (?)', [$baseId]);

    $objects = dbQuery($db, 'SELECT o.*, JSON_VALUE(c.attributes, "$.width") AS width,
        JSON_VALUE(c.attributes, "$.height") AS height
        FROM starter_objects o JOIN catalog_entries c USING (category, code, level)
        WHERE o.template_code = ? ORDER BY o.tile_y, o.tile_x', [STARTER_TEMPLATE])->fetchAll();
    if (!$objects) {
        throw new RuntimeException('Starter object list is empty.');
    }

    $insertObject = $db->prepare('INSERT INTO base_objects
        (base_id, category, code, level, tile_x, tile_y) VALUES (?, ?, ?, ?, ?, ?)');

    foreach ($objects as $object) {
        $x = (int) $object['tile_x'];
        $y = (int) $object['tile_y'];
        $width = (int) $object['width'];
        $height = (int) $object['height'];
        if ($width < 1 || $height < 1 || $x + $width > $template['map_width'] || $y + $height > $template['map_height']) {
            throw new RuntimeException('Starter object exceeds the map footprint.');
        }
        $insertObject->execute([$baseId, $object['category'], $object['code'], $object['level'], $x, $y]);
        $objectId = (int) $db->lastInsertId();
        writeFootprint($db, $baseId, $objectId, $x, $y, $width, $height);
    }

    for ($slot = 1; $slot <= $template['builder_count']; $slot++) {
        dbQuery($db, 'INSERT INTO builders (base_id, slot) VALUES (?, ?)', [$baseId, $slot]);
    }
}

function readVillage(PDO $db, int $accountId): array
{
    $db->beginTransaction();
    $village = lockVillage($db, $accountId);
    $now = time();
    settleVillage($db, (int) $village['id'], $now);
    settleProduction($db, (int) $village['id'], $now);
    $snapshot = villageSnapshot($db, $village, $now);
    $db->commit();
    return $snapshot;
}

function lockVillage(PDO $db, int $accountId): array
{
    $village = dbQuery($db, 'SELECT id, name, map_width, map_height, gold, elixir,
        dark_elixir, premium_g, trophies FROM bases WHERE account_id = ? FOR UPDATE', [$accountId])->fetch();
    if (!$village) {
        throw new ApiError(404, 'Tài khoản chưa có làng.');
    }
    return $village;
}

// LevelUser contains the cost of entering each level, not a cumulative total.
function accountProgress(int $total, array $thresholds): array
{
    $level = 1;
    $remaining = $total;
    while (($next = (int) ($thresholds[$level + 1] ?? 0)) > 0 && $remaining >= $next) {
        $remaining -= $next;
        ++$level;
    }
    return ['level'=>$level, 'xp'=>$remaining, 'next_xp'=>$next, 'total_xp'=>$total];
}

function villageExperience(PDO $db, int $baseId, int $clearing): array
{
    // Each completed level counts once, regardless of actual wait or G spent.
    // Subtract the free starter layout so old and newly created villages use the same baseline.
    $building = (int) dbQuery($db, "SELECT COALESCE(SUM(o.units * FLOOR(SQRT(COALESCE(JSON_VALUE(c.attributes, '$.buildTime'),0)))),0)
        FROM (
            SELECT b.code,b.level,COUNT(*) AS units FROM base_objects b
            LEFT JOIN builder_jobs j ON j.object_id=b.id AND j.action='build'
            WHERE b.base_id=? AND b.category='building' AND j.object_id IS NULL GROUP BY b.code,b.level
            UNION ALL
            SELECT code,level,-COUNT(*) FROM starter_objects WHERE template_code=? AND category='building'
            GROUP BY code,level
        ) o JOIN catalog_entries c ON c.category='building' AND c.code=o.code AND c.level<=o.level",
        [$baseId, STARTER_TEMPLATE])->fetchColumn();
    $donations = dbQuery($db, "SELECT code,SUM(quantity) AS quantity FROM reinforcement_donations
        WHERE donor_base_id=? AND category='troop' GROUP BY code", [$baseId])->fetchAll();
    $donated = $donations ? reinforcementSpace($donations, villageRule($db, 'TroopBase')) : 0;
    $sources = ['buildings'=>max(0,$building), 'clearing'=>$clearing, 'donations'=>$donated];
    return accountProgress(array_sum($sources), villageRule($db, 'LevelUser')) + ['sources'=>$sources];
}

function villageSnapshot(PDO $db, array $village, int $now): array
{
    $village['objects'] = dbQuery($db, 'SELECT o.id, o.category, o.code, o.level, o.tile_x, o.tile_y,
        o.stored_resource, UNIX_TIMESTAMP(o.resource_updated_at) AS resource_epoch, c.attributes,
        CAST(JSON_VALUE(c.attributes, "$.width") AS UNSIGNED) AS width,
        CAST(JSON_VALUE(c.attributes, "$.height") AS UNSIGNED) AS height, j.action AS job_action
        FROM base_objects o JOIN catalog_entries c USING (category, code, level)
        LEFT JOIN builder_jobs j ON j.object_id = o.id
        WHERE o.base_id = ? ORDER BY o.id', [$village['id']])->fetchAll();
    $hall = [];
    $owned = [];
    foreach ($village['objects'] as &$object) {
        $code = $object['code'];
        $owned[$code] = ($owned[$code] ?? 0) + 1;
        if ($code === 'TOW_1') {
            $hall = json_decode($object['attributes'], true, 512, JSON_THROW_ON_ERROR);
        }
        if (str_starts_with($code, 'RES_') && $object['job_action'] !== 'build') {
            $object['collectible'] = mineState($object, $now);
        }
        unset($object['attributes'], $object['resource_epoch']);
    }
    unset($object);
    $village['wall_remaining'] = max(0, (int) ($hall['WAL_1'] ?? 0) - ($owned['WAL_1'] ?? 0));
    $village['buildable_codes'] = [];
    $village['building_limits'] = [];
    foreach ($hall as $code => $limit) {
        if ($code !== 'TOW_1' && preg_match(CONSTRUCTION_CODE, $code) === 1 && $limit > ($owned[$code] ?? 0)) {
            $village['buildable_codes'][] = $code;
            $village['building_limits'][$code] = (int) $limit;
        }
    }
    $village['builders'] = dbQuery($db, 'SELECT b.slot, j.object_id, j.action, j.target_level, CAST(UNIX_TIMESTAMP(j.starts_at) AS UNSIGNED) AS starts_at, CAST(UNIX_TIMESTAMP(j.finishes_at) AS UNSIGNED) AS finishes_at
        FROM builders b LEFT JOIN builder_jobs j ON j.base_id = b.base_id AND j.builder_slot = b.slot
        WHERE b.base_id = ? ORDER BY b.slot', [$village['id']])->fetchAll();
    foreach ($village['builders'] as &$worker) {
        if (!$worker['object_id']) continue;
        $worker['finish_price_g'] = builderFinishPrice($worker['finishes_at'] - $now);
        $purchase = builderPurchase($db, (int) $village['id'], $worker);
        if ($purchase !== null) $worker['job_ref'] = hash('sha256', $purchase);
    }
    unset($worker);
    $village['server_time'] = $now;
    $village['capacity'] = storageCapacity($db, (int) $village['id']);
    $village['uranium'] = uraniumStatus($db, (int) $village['id']);
    $village['production'] = productionSnapshot($db, (int) $village['id']);
    $village['tutorial'] = advanceVillageTutorial($db, $village, tutorialState($db, (int) $village['id']));
    $village['onboarding'] = onboardingView($db, $village, $village['capacity']);
    $village['items'] = itemView($db, (int) $village['id'], $now);
    $village['builder_tools'] = builderToolView($db, (int) $village['id']);
    $village['experience'] = villageExperience($db, (int) $village['id'], $village['builder_tools']['clear_experience']);
    $village['timed_objectives'] = timedView($db, $village, $village['capacity'], $now);
    return $village;
}

function writeFootprint(PDO $db, int $baseId, int $objectId, int $x, int $y, int $width, int $height): void
{
    $insert = $db->prepare('INSERT INTO base_tiles (base_id, tile_x, tile_y, object_id) VALUES (?, ?, ?, ?)');
    for ($tileX = $x; $tileX < $x + $width; $tileX++) {
        for ($tileY = $y; $tileY < $y + $height; $tileY++) {
            $insert->execute([$baseId, $tileX, $tileY, $objectId]);
        }
    }
}
