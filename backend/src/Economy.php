<?php
declare(strict_types=1);

const RESOURCE_FIELDS = ['gold' => 'gold', 'elixir' => 'elixir', 'darkElixir' => 'dark_elixir'];
const CONSTRUCTION_CODE = '/^(?:TOW|RES|STO|BAR|AMC|DEF|LAB|WAL|TRA|SPF|DAF|KQB)_[0-9]+$/D';

function catalogAttributes(PDO $db, string $code, int $level): ?array
{
    $json = dbQuery($db, "SELECT attributes FROM catalog_entries
        WHERE category = 'building' AND code = ? AND level = ?", [$code, $level])->fetchColumn();
    return $json === false ? null : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
}

function storageCapacity(PDO $db, int $baseId): array
{
    $capacity = ['gold' => 0, 'elixir' => 0, 'dark_elixir' => 0];
    $rows = dbQuery($db, "SELECT o.code, c.attributes
        FROM base_objects o JOIN catalog_entries c USING (category, code, level)
        LEFT JOIN builder_jobs j ON j.object_id = o.id AND j.action = 'build'
        WHERE o.base_id = ? AND (o.code = 'TOW_1' OR o.code LIKE 'STO%') AND j.object_id IS NULL", [$baseId]);
    foreach ($rows as $row) {
        $config = json_decode($row['attributes'], true, 512, JSON_THROW_ON_ERROR);
        if ($row['code'] === 'TOW_1') {
            $capacity['gold'] += (int) ($config['capacityGold'] ?? 0);
            $capacity['elixir'] += (int) ($config['capacityElixir'] ?? 0);
            $capacity['dark_elixir'] += (int) ($config['capacityDarkElixir'] ?? 0);
        } else {
            $field = RESOURCE_FIELDS[$config['type'] ?? ''] ?? null;
            if ($field !== null) {
                $capacity[$field] += (int) $config['capacity'];
            }
        }
    }
    return $capacity;
}

function mineState(array $mine, int $until): array
{
    $config = json_decode($mine['attributes'], true, 512, JSON_THROW_ON_ERROR);
    $limit = (int) $config['capacity'];
    $rate = (int) $config['productivity'];
    $elapsed = max(0, $until - (int) $mine['resource_epoch']);
    $amount = min($limit, (int) $mine['stored_resource'] + intdiv($elapsed * $rate, 3600));
    return ['amount' => $amount, 'resource' => RESOURCE_FIELDS[$config['type']] ?? null];
}

function settleVillage(PDO $db, int $baseId, int $now): void
{
    $jobs = dbQuery($db, "SELECT j.*, o.stored_resource,
        UNIX_TIMESTAMP(o.resource_updated_at) AS resource_epoch, c.attributes,
        UNIX_TIMESTAMP(j.finishes_at) AS finished_epoch
        FROM builder_jobs j JOIN base_objects o ON o.id = j.object_id
        JOIN catalog_entries c ON c.category = o.category AND c.code = o.code AND c.level = o.level
        WHERE j.base_id = ? AND j.action IN ('build','upgrade','clear') AND j.finishes_at <= FROM_UNIXTIME(?)
        ORDER BY j.finishes_at, j.object_id", [$baseId, $now])->fetchAll();
    foreach ($jobs as $job) {
        if ($job['action'] === 'clear') {
            completeObstacleClear($db, $job);
            continue;
        }
        $stored = $job['stored_resource'];
        if ($job['action'] === 'upgrade' && str_starts_with($job['target_code'], 'RES_')) {
            $stored = mineState($job, (int) $job['finished_epoch'])['amount'];
        }
        dbQuery($db, 'UPDATE base_objects SET level = ?, stored_resource = ?, resource_updated_at = FROM_UNIXTIME(?)
            WHERE id = ?', [$job['target_level'], $stored, $job['finished_epoch'], $job['object_id']]);
        dbQuery($db, 'DELETE FROM builder_jobs WHERE object_id = ?', [$job['object_id']]);
        if ($job['action'] === 'build') {
            if ($job['target_code'] === 'DEF_1') {
                tutorialCannonBuilt($db, $baseId, (int) $job['object_id']);
            }
            recordGameplayEvent($db, $baseId, 'building_completed', 'build:' . $job['object_id'], (int) $job['finished_epoch']);
        }
    }
}

function requireEconomy(bool $condition, string $message, int $status = 409): void
{
    if (!$condition) {
        throw new ApiError($status, $message);
    }
}

function ownObject(PDO $db, int $baseId, mixed $id): array
{
    requireEconomy(is_int($id) && $id > 0, 'Mã công trình không hợp lệ.', 422);
    $object = dbQuery($db, 'SELECT o.*, c.attributes, j.action AS job_action,
        UNIX_TIMESTAMP(o.resource_updated_at) AS resource_epoch
        FROM base_objects o JOIN catalog_entries c USING (category, code, level)
        LEFT JOIN builder_jobs j ON j.object_id = o.id
        WHERE o.base_id = ? AND o.id = ?', [$baseId, $id])->fetch();
    requireEconomy((bool) $object, 'Không tìm thấy công trình.', 404);
    return $object;
}

function requireFootprint(PDO $db, array $village, mixed $x, mixed $y, array $config, int $ignoreId = 0): void
{
    $width = (int) ($config['width'] ?? 0);
    $height = (int) ($config['height'] ?? 0);
    requireEconomy(is_int($x) && is_int($y) && $x >= 0 && $y >= 0 && $width > 0 && $height > 0
        && $x <= $village['map_width'] - $width && $y <= $village['map_height'] - $height,
        'Công trình vượt ra ngoài bản đồ.', 422);
    $occupied = dbQuery($db, 'SELECT 1 FROM base_tiles WHERE base_id = ? AND object_id <> ?
        AND tile_x BETWEEN ? AND ? AND tile_y BETWEEN ? AND ? LIMIT 1',
        [$village['id'], $ignoreId, $x, $x + $width - 1, $y, $y + $height - 1])->fetchColumn();
    requireEconomy($occupied === false, 'Vị trí đã có công trình hoặc chướng ngại.');
}

function applyResource(PDO $db, array &$village, string $field, int $delta, string $operationKey, string $reason): void
{
    $balance = $village[$field] + $delta;
    requireEconomy($balance >= 0, 'Kho không đủ tài nguyên.');
    // Field names come only from the internal resource maps.
    dbQuery($db, "UPDATE bases SET $field = ? WHERE id = ?", [$balance, $village['id']]);
    dbQuery($db, 'INSERT INTO resource_ledger (base_id, operation_key, resource, delta, balance_after, reason)
        VALUES (?, ?, ?, ?, ?, ?)', [$village['id'], $operationKey, $field, $delta, $balance, $reason]);
    $village[$field] = $balance;
}

function payBuildingCost(PDO $db, array &$village, array $config, string $key, string $reason): void
{
    spendPersonalUranium($db, (int) $village['id'], (int) ($config['uraniumRequired'] ?? 0), $key);
    foreach (RESOURCE_FIELDS as $item => $field) {
        $cost = (int) ($config[$item] ?? 0);
        if ($cost > 0) {
            applyResource($db, $village, $field, -$cost, $key, $reason);
        }
    }
}

function collectMine(PDO $db, array &$village, array $object, int $now, string $key): array
{
    requireEconomy(str_starts_with($object['code'], 'RES_') && $object['job_action'] !== 'build',
        'Hãy chọn mỏ đã hoàn thành.');
    $mine = mineState($object, $now);
    $field = $mine['resource'];
    requireEconomy($field !== null, 'Mỏ này chưa hỗ trợ thu tài nguyên.');
    $room = storageCapacity($db, (int) $village['id'])[$field] - $village[$field];
    requireEconomy($room > 0, 'Kho đã đầy.');
    $amount = min($room, $mine['amount']);
    requireEconomy($amount > 0, 'Mỏ chưa có tài nguyên để thu.');
    applyResource($db, $village, $field, $amount, $key, 'collect');
    dbQuery($db, 'UPDATE base_objects SET stored_resource = ?, resource_updated_at = FROM_UNIXTIME(?) WHERE id = ?',
        [$mine['amount'] - $amount, $now, $object['id']]);
    recordGameplayEvent($db, (int) $village['id'], 'mine_collected', 'collect:' . $key, $now);
    return ['action' => 'collect', 'object_id' => $object['id'], 'resource' => $field, 'amount' => $amount];
}

// One straight row, paid once inside changeVillage's locked transaction.
function buildWallRow(PDO $db, array &$village, array $body, string $key, int $now): array
{
    $base = (int) $village['id'];
    $x = $body['x'] ?? null;
    $y = $body['y'] ?? null;
    $n = $body['count'] ?? null;
    $dx = $body['dx'] ?? null;
    $dy = $body['dy'] ?? null;
    requireEconomy(is_int($x) && is_int($y) && is_int($n) && $n > 0
        && in_array([$dx, $dy], [[1,0], [-1,0], [0,1], [0,-1]], true)
        && $n <= ($dx ? $village['map_width'] : $village['map_height']), 'Hàng tường không hợp lệ.', 422);
    $wall = catalogAttributes($db, 'WAL_1', 1);
    $hallLevel = (int) dbQuery($db, "SELECT level FROM base_objects WHERE base_id = ? AND code = 'TOW_1'", [$base])->fetchColumn();
    $hall = catalogAttributes($db, 'TOW_1', $hallLevel);
    requireEconomy($wall && $wall['buildTime'] === 0 && $wall['width'] === 1 && $wall['height'] === 1
        && $hallLevel >= $wall['townHallLevelRequired'], 'Cần nâng cấp Nhà Chính để xây tường.');
    $owned = (int) dbQuery($db, "SELECT COUNT(*) FROM base_objects WHERE base_id = ? AND code = 'WAL_1'", [$base])->fetchColumn();
    requireEconomy($owned + $n <= ($hall['WAL_1'] ?? 0), 'Vượt số tường được phép ở cấp Nhà Chính này.');
    freeBuilder($db, $base);
    requireFootprint($db, $village, $x, $y, $wall);
    requireFootprint($db, $village, min($x, $x+($n-1)*$dx), min($y, $y+($n-1)*$dy),
        ['width' => $dx ? $n : 1, 'height' => $dy ? $n : 1]);
    foreach (RESOURCE_FIELDS as $field => $_) $wall[$field] = (int) ($wall[$field] ?? 0) * $n;
    payBuildingCost($db, $village, $wall, $key, 'build');
    $ids = [];
    for ($i = 0; $i < $n; ++$i) {
        dbQuery($db, "INSERT INTO base_objects (base_id,category,code,level,tile_x,tile_y,resource_updated_at)
            VALUES (?, 'building', 'WAL_1', 1, ?, ?, FROM_UNIXTIME(?))", [$base, $x, $y, $now]);
        $id = (int) $db->lastInsertId();
        $ids[] = $id;
        writeFootprint($db, $base, $id, $x, $y, 1, 1);
        recordGameplayEvent($db, $base, 'building_completed', 'build:' . $id, $now);
        $x += $dx;
        $y += $dy;
    }
    return ['action'=>'build_walls', 'object_ids'=>$ids, 'count'=>$n, 'gold'=>$wall['gold']];
}

function villageAction(PDO $db, array &$village, array $body, string $key, int $now): array
{
    $action = $body['action'] ?? null;
    requireEconomy(in_array($action, ['collect', 'build', 'move', 'upgrade'], true), 'Thao tác không hợp lệ.', 422);
    $baseId = (int) $village['id'];
    $x = $body['x'] ?? null;
    $y = $body['y'] ?? null;
    $object = $action === 'build' ? null : ownObject($db, $baseId, $body['object_id'] ?? null);
    if ($action === 'collect') {
        return collectMine($db, $village, $object, $now, $key);
    }
    if ($action === 'move') {
        requireEconomy($object['category'] === 'building' && $object['job_action'] === null, 'Công trình chưa thể di chuyển.');
        $config = json_decode($object['attributes'], true, 512, JSON_THROW_ON_ERROR);
        requireFootprint($db, $village, $x, $y, $config, (int) $object['id']);
        dbQuery($db, 'DELETE FROM base_tiles WHERE base_id = ? AND object_id = ?', [$baseId, $object['id']]);
        writeFootprint($db, $baseId, (int) $object['id'], $x, $y, $config['width'], $config['height']);
        dbQuery($db, 'UPDATE base_objects SET tile_x = ?, tile_y = ? WHERE id = ?', [$x, $y, $object['id']]);
        return ['action' => 'move', 'object_id' => $object['id']];
    }

    $hallLevel = (int) dbQuery($db, "SELECT level FROM base_objects WHERE base_id = ? AND code = 'TOW_1'", [$baseId])->fetchColumn();
    $code = $object['code'] ?? ($body['code'] ?? null);
    requireEconomy(is_string($code) && preg_match(CONSTRUCTION_CODE, $code) === 1,
        'Công trình này chưa hỗ trợ xây hoặc nâng cấp.', 422);
    $level = $object === null ? 1 : $object['level'] + 1;
    $config = catalogAttributes($db, $code, $level);
    requireEconomy($config !== null, 'Công trình đã đạt cấp tối đa hoặc không tồn tại.');
    requireEconomy($hallLevel >= (int) ($config['townHallLevelRequired'] ?? 0), 'Cần nâng cấp Nhà Chính.');
    if ($action === 'build') {
        $hall = catalogAttributes($db, 'TOW_1', $hallLevel) ?? [];
        $count = (int) dbQuery($db, 'SELECT COUNT(*) FROM base_objects WHERE base_id = ? AND code = ?', [$baseId, $code])->fetchColumn();
        requireEconomy($code !== 'TOW_1' && $count < (int) ($hall[$code] ?? 0), 'Đã đạt giới hạn công trình ở cấp Nhà Chính này.');
        requireFootprint($db, $village, $x, $y, $config);
    } else {
        requireEconomy($object['job_action'] === null, 'Công trình đang có việc thi công.');
        $producing = dbQuery($db, 'SELECT 1 FROM production_jobs WHERE base_id = ? AND facility_id = ? LIMIT 1',
            [$baseId, $object['id']])->fetchColumn();
        requireEconomy($producing === false, 'Hãy đợi công trình xử lý hết hàng đợi trước khi nâng cấp.');
        $current = json_decode($object['attributes'], true, 512, JSON_THROW_ON_ERROR);
        requireEconomy($current['width'] === $config['width'] && $current['height'] === $config['height'],
            'Cấp mới thay đổi diện tích và chưa được hỗ trợ.');
        if ($code === 'TOW_1') {
            requireHallPrerequisites($db, $baseId, $hallLevel);
        }
    }

    $slot = freeBuilder($db, $baseId);
    payBuildingCost($db, $village, $config, $key, $action);
    if ($action === 'build') {
        dbQuery($db, "INSERT INTO base_objects (base_id, category, code, level, tile_x, tile_y, resource_updated_at)
            VALUES (?, 'building', ?, 1, ?, ?, FROM_UNIXTIME(?))", [$baseId, $code, $x, $y, $now]);
        $object = ['id' => (int) $db->lastInsertId()];
        writeFootprint($db, $baseId, $object['id'], $x, $y, $config['width'], $config['height']);
        if ($code === 'DEF_1') {
            tutorialCannonPlaced($db, $baseId, $object['id']);
        }
    }
    $finish = $now + (int) ($config['buildTime'] ?? 0);
    dbQuery($db, "INSERT INTO builder_jobs
        (base_id, builder_slot, object_id, target_category, target_code, target_level, action, starts_at, finishes_at)
        VALUES (?, ?, ?, 'building', ?, ?, ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?))",
        [$baseId, $slot, $object['id'], $code, $level, $action, $now, $finish]);
    return ['action' => $action, 'object_id' => $object['id'], 'target_level' => $level, 'finishes_at' => $finish];
}

function requireHallPrerequisites(PDO $db, int $baseId, int $currentLevel): void
{
    $json = $db->query("SELECT attributes FROM catalog_rules WHERE code = 'TownHallRequire'")->fetchColumn();
    if ($json === false) {
        throw new RuntimeException('Town Hall requirements are missing.');
    }
    $requirements = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['TOW_1'][$currentLevel] ?? [];
    foreach ($requirements as $code => $requirement) {
        $count = dbQuery($db, "SELECT COUNT(*) FROM base_objects o
            LEFT JOIN builder_jobs j ON j.object_id = o.id AND j.action = 'build'
            WHERE o.base_id = ? AND o.code = ? AND o.level >= ? AND j.object_id IS NULL",
            [$baseId, $code, $requirement['level']])->fetchColumn();
        requireEconomy((int) $count >= (int) $requirement['num'],
            "Nhà Chính cần {$requirement['num']} công trình $code cấp {$requirement['level']}.");
    }
}

function changeVillage(PDO $db, int $accountId, array $body): array
{
    $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
    requireEconomy(preg_match('/^[a-zA-Z0-9_-]{8,80}$/D', $key) === 1, 'Thiếu mã thao tác hợp lệ.', 422);
    ksort($body);
    $hash = hash('sha256', json_encode($body, JSON_THROW_ON_ERROR));
    $db->beginTransaction();
    $village = lockVillage($db, $accountId);
    $now = time();
    settleVillage($db, (int) $village['id'], $now);
    settleProduction($db, (int) $village['id'], $now);
    $prior = dbQuery($db, 'SELECT HEX(command_hash) AS command_hash, result FROM village_operations
        WHERE base_id = ? AND operation_key = ?', [$village['id'], $key])->fetch();
    if ($prior) {
        requireEconomy(strtolower($prior['command_hash']) === $hash, 'Mã thao tác đã được dùng cho yêu cầu khác.');
        $result = json_decode($prior['result'], true, 512, JSON_THROW_ON_ERROR);
    } else {
        $baseId = (int) $village['id'];
        $step = guidedStep(tutorialState($db, $baseId));
        checkGuidedAction($step, $body);
        if ($step === 'guided_hall' && ($body['action'] ?? '') === 'upgrade') {
            requireEconomy(ownObject($db, $baseId, $body['object_id'] ?? null)['code'] === 'TOW_1', 'Hãy nâng Nhà Chính.');
        }
        $result = match ($body['action'] ?? null) {
            'name_village' => nameVillage($db, $village, $body),
            'train', 'brew', 'research' => startProduction($db, $village, $body, $key, $now),
            'buy_essence' => buyEssence($db, $village, $body, $key),
            'starter_items' => grantStarterItems($db, $baseId),
            'use_item' => useVillageItem($db, $village, $body, $key, $now),
            'clear' => startObstacleClear($db, $village, $body, $key, $now),
            'claim_obstacle' => claimObstacleReward($db, $village, $body),
            'buy_builder' => buyBuilderHut($db, $village, $body, $key),
            'build_walls' => buildWallRow($db, $village, $body, $key, $now),
            'cancel_job' => cancelBuilderJob($db, $village, $body, $key),
            'quote_finish' => quoteBuilderFinish($db, $baseId, $body, $now),
            'quick_finish' => quickFinishBuilder($db, $village, $body, $key, $now),
            'claim_timed' => claimTimedObjective($db, $village, $body),
            default => villageAction($db, $village, $body, $key, $now),
        };
        dbQuery($db, 'INSERT INTO village_operations (base_id, operation_key, command_hash, result) VALUES (?, ?, UNHEX(?), ?)',
            [$village['id'], $key, $hash, json_encode($result, JSON_THROW_ON_ERROR)]);
        settleVillage($db, (int) $village['id'], $now);
    }
    $snapshot = villageSnapshot($db, $village, $now);
    $db->commit();
    return ['result' => $result, 'village' => $snapshot];
}
