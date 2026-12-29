<?php
declare(strict_types=1);

function productionRules(PDO $db): array
{
    $rules = [];
    foreach ($db->query("SELECT code, attributes FROM catalog_rules WHERE code IN ('TroopBase','SpellBase')") as $row) {
        $rules[$row['code']] = json_decode($row['attributes'], true, 512, JSON_THROW_ON_ERROR);
    }
    if (!isset($rules['TroopBase'], $rules['SpellBase'])) {
        throw new RuntimeException('Production catalog rules are missing.');
    }
    // TroopBase also includes heroes. Only barracks unlocks belong in training and deployment.
    $unlocks = [];
    foreach ($db->query("SELECT attributes FROM catalog_entries WHERE category='building' AND code IN ('BAR_1','BAR_2')") as $row) {
        $unit = json_decode($row['attributes'], true, 512, JSON_THROW_ON_ERROR)['unlockedUnit'] ?? null;
        if ($unit) $unlocks[$unit] = true;
    }
    $rules['TroopBase'] = array_intersect_key($rules['TroopBase'], $unlocks);
    return ['troop' => $rules['TroopBase'], 'spell' => $rules['SpellBase']];
}

function productionLevels(PDO $db): array
{
    $levels = [];
    foreach ($db->query("SELECT category, code, level, attributes FROM catalog_entries WHERE category IN ('troop','spell')") as $row) {
        $levels[$row['category']][$row['code']][$row['level']] = json_decode($row['attributes'], true, 512, JSON_THROW_ON_ERROR);
    }
    return $levels;
}

function productionFacilities(PDO $db, int $baseId): array
{
    $facilities = [];
    $rows = dbQuery($db, "SELECT o.id, o.code, o.level, c.attributes, j.action
        FROM base_objects o JOIN catalog_entries c USING (category, code, level)
        LEFT JOIN builder_jobs j ON j.object_id = o.id
        WHERE o.base_id = ? AND o.category = 'building'
          AND o.code IN ('BAR_1','BAR_2','AMC_1','SPF_1','LAB_1') ORDER BY o.id", [$baseId]);
    foreach ($rows as $row) {
        $row['config'] = json_decode($row['attributes'], true, 512, JSON_THROW_ON_ERROR);
        unset($row['attributes']);
        $facilities[$row['id']] = $row;
    }
    return $facilities;
}

function productionJobs(PDO $db, int $baseId): array
{
    return dbQuery($db, 'SELECT id, facility_id, category, code, level, quantity, action,
        CAST(UNIX_TIMESTAMP(starts_at) AS SIGNED) AS starts_at,
        CAST(UNIX_TIMESTAMP(finishes_at) AS SIGNED) AS finishes_at
        FROM production_jobs WHERE base_id = ? ORDER BY starts_at, id', [$baseId])->fetchAll();
}

function settleProduction(PDO $db, int $baseId, int $now): void
{
    $jobs = productionJobs($db, $baseId);
    // Resolve research first, including batches ending on the same tick.
    foreach ($jobs as $job) {
        if ($job['starts_at'] > $now) {
            continue;
        }
        if ($job['action'] === 'research') {
            if ($job['finishes_at'] <= $now) {
                dbQuery($db, 'INSERT INTO research_levels (base_id, category, code, level) VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE level = GREATEST(level, VALUES(level))',
                    [$baseId, $job['category'], $job['code'], $job['level']]);
                $params = [$baseId, $job['category'], $job['code'], $job['level']];
                dbQuery($db, 'INSERT INTO army_inventory (base_id, category, code, level, quantity)
                    SELECT base_id, category, code, ?, SUM(quantity) FROM army_inventory
                    WHERE base_id=? AND category=? AND code=? AND level<? GROUP BY base_id, category, code
                    ON DUPLICATE KEY UPDATE quantity = army_inventory.quantity + VALUES(quantity)', [$job['level'], ...$params]);
                dbQuery($db, 'UPDATE army_inventory SET quantity=0 WHERE base_id=? AND category=? AND code=? AND level<?', $params);
                dbQuery($db, "UPDATE production_jobs SET level=? WHERE base_id=? AND category=? AND code=? AND level<? AND action!='research'",
                    [$job['level'], ...$params]);
                dbQuery($db, 'DELETE FROM production_jobs WHERE id = ?', [$job['id']]);
                $jobs = productionJobs($db, $baseId);
                break;
            }
        }
    }
    foreach ($jobs as $job) {
        if ($job['action'] === 'research' || $job['starts_at'] > $now) continue;
        // A batch keeps a fixed deadline and advances its start as individual units complete.
        $unitTime = max(1, intdiv($job['finishes_at'] - $job['starts_at'], $job['quantity']));
        $complete = $job['finishes_at'] <= $now ? $job['quantity']
            : min($job['quantity'], intdiv($now - $job['starts_at'], $unitTime));
        if ($complete === 0) {
            continue;
        }
        dbQuery($db, 'INSERT INTO army_inventory (base_id, category, code, level, quantity) VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity)',
            [$baseId, $job['category'], $job['code'], $job['level'], $complete]);
        if ($job['action'] === 'train') {
            recordGameplayEvent($db, $baseId, 'troop_completed', 'train:' . $job['id'], $job['starts_at'] + $unitTime);
        }
        if ($complete === $job['quantity']) {
            dbQuery($db, 'DELETE FROM production_jobs WHERE id = ?', [$job['id']]);
        } else {
            dbQuery($db, 'UPDATE production_jobs SET quantity = ?, starts_at = FROM_UNIXTIME(?) WHERE id = ?',
                [$job['quantity'] - $complete, $job['starts_at'] + $unitTime * $complete, $job['id']]);
        }
    }
}

function productionState(PDO $db, int $baseId): array
{
    $state = [
        'facilities' => productionFacilities($db, $baseId),
        'jobs' => productionJobs($db, $baseId),
        'inventory' => dbQuery($db, 'SELECT category, code, level, quantity FROM army_inventory
            WHERE base_id = ? AND quantity > 0 ORDER BY category, code, level', [$baseId])->fetchAll(),
        'research' => dbQuery($db, 'SELECT category, code, level FROM research_levels
            WHERE base_id = ? ORDER BY category, code', [$baseId])->fetchAll(),
        'capacity' => ['troop' => 0, 'spell' => 0],
        'occupied' => ['troop' => 0, 'spell' => 0],
        'reserved' => ['troop' => 0, 'spell' => 0],
        'rules' => productionRules($db),
        'levels' => productionLevels($db),
    ];
    foreach ($state['facilities'] as $facility) {
        if ($facility['action'] === 'build') {
            continue;
        }
        $category = match ($facility['code']) {
            'AMC_1' => 'troop',
            'SPF_1' => 'spell',
            default => null,
        };
        if ($category !== null) {
            $state['capacity'][$category] += (int) ($facility['config']['capacity'] ?? 0);
        }
    }
    foreach ($state['inventory'] as $item) {
        $state['occupied'][$item['category']] += productionSpace($state, $item);
    }
    foreach ($state['jobs'] as $job) {
        if ($job['action'] !== 'research') {
            $state['reserved'][$job['category']] += productionSpace($state, $job);
        }
    }
    return $state;
}

function productionSpace(array $state, array $item): int
{
    return (int) ($state['rules'][$item['category']][$item['code']]['housingSpace'] ?? 0) * $item['quantity'];
}

function originFacility(string $category, string $code): string
{
    return $category === 'spell' ? 'SPF_1' : (str_starts_with($code, 'DAR_') ? 'BAR_2' : 'BAR_1');
}

function requiredProductionLevel(string $category, array $rule): int
{
    return (int) ($rule[$category === 'spell' ? 'spellFactoryLevelRequired' : 'barracksLevelRequired'] ?? 0);
}

function alreadyResearched(array $state, string $category, string $code): int
{
    foreach ($state['research'] as $item) {
        if ($item['category'] === $category && $item['code'] === $code) {
            return (int) $item['level'];
        }
    }
    return 1;
}

function productionCost(array $config, string $action): array
{
    [$elixir, $darkElixir] = match ($action) {
        'train' => ['trainingElixir', 'trainingDarkElixir'],
        'brew' => ['elixir', 'darkElixir'],
        'research' => ['researchElixir', 'researchDarkElixir'],
    };
    return [
        'elixir' => (int) ($config[$elixir] ?? 0),
        'dark_elixir' => (int) ($config[$darkElixir] ?? 0),
    ];
}

function productionOptions(array $state): array
{
    $options = [];
    $unlocked = [];
    foreach ($state['facilities'] as $facility) {
        if ($facility['action'] === null) {
            $unlocked[$facility['code']] = max($unlocked[$facility['code']] ?? 0, $facility['level']);
        }
    }
    foreach ($state['rules'] as $category => $items) {
        foreach ($items as $code => $rule) {
            $required = requiredProductionLevel($category, $rule);
            $space = (int) ($rule['housingSpace'] ?? 0);
            $origin = originFacility($category, $code);
            $level = alreadyResearched($state, $category, $code);
            $config = $state['levels'][$category][$code][$level] ?? null;
            if ($required < 1 || $space < 1 || !$config || ($unlocked[$origin] ?? 0) < $required) {
                continue;
            }
            $action = $category === 'troop' ? 'train' : 'brew';
            $seconds = (int) ($category === 'troop' ? ($config['trainingTime'] ?? 0) : ($rule['timeToCreate'] ?? 0));
            $next = $state['levels'][$category][$code][$level + 1] ?? null;
            foreach ($state['facilities'] as $facility) {
                if ($facility['action'] !== null) {
                    continue;
                }
                if ($facility['code'] === $origin && $facility['level'] >= $required && $seconds > 0) {
                    $options[] = [
                        'action' => $action, 'facility_id' => $facility['id'], 'category' => $category, 'code' => $code,
                        'level' => $level, 'seconds' => $seconds, 'space' => $space, 'cost' => productionCost($config, $action),
                    ];
                }
                if ($facility['code'] === 'LAB_1' && ($next['researchTime'] ?? 0) > 0
                    && $facility['level'] >= ($next['laboratoryLevelRequired'] ?? PHP_INT_MAX)) {
                    $options[] = [
                        'action' => 'research', 'facility_id' => $facility['id'], 'category' => $category, 'code' => $code,
                        'level' => $level + 1, 'seconds' => $next['researchTime'], 'space' => 0,
                        'cost' => productionCost($next, 'research'),
                    ];
                }
            }
        }
    }
    return $options;
}

function productionSnapshot(PDO $db, int $baseId): array
{
    $state = productionState($db, $baseId);
    $state['options'] = productionOptions($state);
    unset($state['rules'], $state['levels']);
    $state['facilities'] = array_values($state['facilities']);
    return $state;
}

function startProduction(PDO $db, array &$village, array $body, string $key, int $now): array
{
    $action = $body['action'];
    $category = $body['category'] ?? null;
    $code = $body['code'] ?? null;
    $facilityId = $body['facility_id'] ?? null;
    $quantity = $body['quantity'] ?? 1;
    requireEconomy(is_string($code) && in_array($category, ['troop', 'spell'], true)
        && is_int($facilityId) && $facilityId > 0 && is_int($quantity) && $quantity >= 1 && $quantity <= 50,
        'Thông tin huấn luyện, chế phép hoặc nghiên cứu không hợp lệ.', 422);
    requireEconomy($action !== 'research' || $quantity === 1, 'Mỗi lượt nghiên cứu chỉ nâng một cấp.', 422);
    $baseId = (int) $village['id'];
    $state = productionState($db, $baseId);
    $option = null;
    foreach (productionOptions($state) as $candidate) {
        if ($candidate['action'] === $action && $candidate['facility_id'] === $facilityId
            && $candidate['category'] === $category && $candidate['code'] === $code) {
            $option = $candidate;
            break;
        }
    }
    requireEconomy($option !== null, 'Cơ sở chưa hoàn thành hoặc chưa đủ cấp mở khóa.');
    requireEconomy(!isset($body['level']) || $body['level'] === $option['level'], 'Cấp đã thay đổi, hãy chọn lại.');
    $space = $option['space'] * $quantity;
    $starts = $now;
    $queuedSpace = 0;
    foreach ($state['jobs'] as $job) {
        if ($action === 'research') {
            requireEconomy($job['action'] !== 'research', 'Phòng thí nghiệm đang nghiên cứu.');
        }
        if ($job['facility_id'] === $facilityId) {
            $starts = max($starts, $job['finishes_at']);
            $queuedSpace += productionSpace($state, $job);
        }
    }
    if ($action !== 'research') {
        requireEconomy($state['occupied'][$category] + $state['reserved'][$category] + $space <= $state['capacity'][$category],
            $category === 'troop' ? 'Trại quân không đủ chỗ.' : 'Kho phép không đủ chỗ.');
    }
    if ($action === 'train') {
        requireEconomy($queuedSpace + $space <= (int) $state['facilities'][$facilityId]['config']['queueLength'],
            'Hàng huấn luyện của nhà lính đã đầy.');
    }
    foreach ($option['cost'] as $field => $cost) {
        if ($cost > 0) {
            applyResource($db, $village, $field, -$cost * $quantity, $key, $action);
        }
    }
    $finish = $starts + $option['seconds'] * $quantity;
    dbQuery($db, 'INSERT INTO production_jobs
        (base_id, facility_id, category, code, level, quantity, action, starts_at, finishes_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?))',
        [$baseId, $facilityId, $category, $code, $option['level'], $quantity, $action, $starts, $finish]);
    return [
        'action' => $action, 'job_id' => (int) $db->lastInsertId(), 'code' => $code,
        'level' => $option['level'], 'quantity' => $quantity, 'starts_at' => $starts, 'finishes_at' => $finish,
    ];
}
