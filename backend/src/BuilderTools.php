<?php
declare(strict_types=1);

function freeBuilder(PDO $db, int $baseId): int
{
    $slot = dbQuery($db, 'SELECT b.slot FROM builders b
        LEFT JOIN builder_jobs j ON b.base_id = j.base_id AND b.slot = j.builder_slot
        WHERE b.base_id = ? AND j.object_id IS NULL ORDER BY b.slot LIMIT 1', [$baseId])->fetchColumn();
    requireEconomy($slot !== false, 'Tất cả thợ xây đang bận.');
    return (int) $slot;
}

function builderHutOffer(PDO $db, int $baseId): ?array
{
    $slot = 1 + (int) dbQuery($db, 'SELECT COALESCE(MAX(slot), 0) FROM builders WHERE base_id = ?', [$baseId])->fetchColumn();
    $hutPrices = villageRule($db, 'BuilderHut')['BDH_1'];
    if ($slot > 5 || !isset($hutPrices[$slot]['coin'])) {
        return null;
    }
    return ['slot' => $slot, 'price_g' => (int) $hutPrices[$slot]['coin']];
}

function buyBuilderHut(PDO $db, array &$village, array $body, string $key): array
{
    $baseId = (int) $village['id'];
    $offer = builderHutOffer($db, $baseId);
    requireEconomy($offer !== null, 'Làng đã có đủ 5 thợ xây.');
    requireEconomy(($body['slot'] ?? null) === $offer['slot'], 'Thứ tự mua thợ đã thay đổi. Hãy tải lại làng.');
    $x = $body['x'] ?? null;
    $y = $body['y'] ?? null;
    $config = catalogAttributes($db, 'BDH_1', 1);
    if ($config === null) {
        throw new RuntimeException('Builder Hut is missing from the catalog.');
    }
    requireFootprint($db, $village, $x, $y, $config);
    if ($offer['price_g'] > 0) {
        applyResource($db, $village, 'premium_g', -$offer['price_g'], $key, 'buy_builder');
    }
    dbQuery($db, "INSERT INTO base_objects (base_id, category, code, level, tile_x, tile_y)
        VALUES (?, 'building', 'BDH_1', 1, ?, ?)", [$baseId, $x, $y]);
    $objectId = (int) $db->lastInsertId();
    writeFootprint($db, $baseId, $objectId, $x, $y, $config['width'], $config['height']);
    dbQuery($db, 'INSERT INTO builders (base_id, slot) VALUES (?, ?)', [$baseId, $offer['slot']]);
    return ['action' => 'buy_builder', 'object_id' => $objectId] + $offer;
}

function startObstacleClear(PDO $db, array &$village, array $body, string $key, int $now): array
{
    $baseId = (int) $village['id'];
    $object = ownObject($db, $baseId, $body['object_id'] ?? null);
    requireEconomy($object['category'] === 'obstacle' && $object['job_action'] === null, 'Chướng ngại chưa thể dọn.');
    $attributes = json_decode($object['attributes'], true, 512, JSON_THROW_ON_ERROR);
    $slot = freeBuilder($db, $baseId);
    payBuildingCost($db, $village, $attributes, $key, 'clear');
    $finish = $now + (int) ($attributes['buildTime'] ?? 0);
    dbQuery($db, "INSERT INTO builder_jobs
        (base_id, builder_slot, object_id, target_category, target_code, target_level, action, starts_at, finishes_at)
        VALUES (?, ?, ?, 'obstacle', ?, NULL, 'clear', FROM_UNIXTIME(?), FROM_UNIXTIME(?))",
        [$baseId, $slot, $object['id'], $object['code'], $now, $finish]);
    return ['action' => 'clear', 'object_id' => $object['id'], 'finishes_at' => $finish];
}

function completeObstacleClear(PDO $db, array $job): void
{
    $config = json_decode($job['attributes'], true, 512, JSON_THROW_ON_ERROR);
    $oil = (int) ($config['rewardElixir'] ?? 0);
    $dark = (int) ($config['rewardDarkElixir'] ?? 0);
    $completion = (int) $job['finished_epoch'];
    dbQuery($db, 'INSERT INTO obstacle_clear_receipts
        (object_id, base_id, obstacle_code, experience, elixir_reward, dark_elixir_reward, completed_at, claimed_at)
        VALUES (?, ?, ?, ?, ?, ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?))',
        [$job['object_id'], $job['base_id'], $job['target_code'], (int) ($config['exp'] ?? 0), $oil, $dark,
            $completion, $oil + $dark === 0 ? $completion : null]);
    dbQuery($db, 'DELETE FROM builder_jobs WHERE object_id = ?', [$job['object_id']]);
    dbQuery($db, 'DELETE FROM base_objects WHERE id = ? AND base_id = ?', [$job['object_id'], $job['base_id']]);
}

function claimObstacleReward(PDO $db, array &$village, array $body): array
{
    $id = $body['object_id'] ?? null;
    requireEconomy(is_int($id) && $id > 0, 'Mã chướng ngại không hợp lệ.', 422);
    $receipt = dbQuery($db, 'SELECT elixir_reward, dark_elixir_reward, claimed_at FROM obstacle_clear_receipts
        WHERE object_id = ? AND base_id = ?', [$id, $village['id']])->fetch();
    requireEconomy((bool) $receipt, 'Chưa có thưởng dọn chướng ngại.', 404);
    $alreadyClaimed = $receipt['claimed_at'] !== null;
    $reward = array_filter(['elixir' => (int) $receipt['elixir_reward'], 'dark_elixir' => (int) $receipt['dark_elixir_reward']]);
    if (!$alreadyClaimed) {
        requireRewardSpace($db, $village, $reward);
        foreach ($reward as $resource => $amount) {
            applyResource($db, $village, $resource, $amount, "obstacle-reward:$id", 'obstacle_reward');
        }
        dbQuery($db, 'UPDATE obstacle_clear_receipts SET claimed_at = UTC_TIMESTAMP(3) WHERE object_id = ? AND base_id = ?',
            [$id, $village['id']]);
    }
    return ['action' => 'claim_obstacle', 'clear_id' => $id, 'already_claimed' => $alreadyClaimed, 'reward' => $reward];
}

function builderJob(PDO $db, int $baseId, mixed $id): array
{
    requireEconomy(is_int($id) && $id > 0, 'Mã công trình không hợp lệ.', 422);
    $job = dbQuery($db, 'SELECT object_id, builder_slot, target_code, target_level, action, starts_at, finishes_at,
        CAST(UNIX_TIMESTAMP(finishes_at) AS SIGNED) AS finished_epoch FROM builder_jobs
        WHERE base_id = ? AND object_id = ?', [$baseId, $id])->fetch();
    requireEconomy((bool) $job, 'Việc thợ xây đã hoàn thành hoặc không tồn tại.');
    return $job;
}

// Resolve the original purchase, including retries of the same upgrade after a cancellation.
function builderPurchase(PDO $db, int $baseId, array $job): ?string
{
    $key = dbQuery($db, "SELECT operation_key FROM village_operations
        WHERE base_id = ? AND created_at >= FROM_UNIXTIME(?) AND JSON_VALUE(result, '$.object_id') = ?
          AND JSON_VALUE(result, '$.action') = ? AND JSON_VALUE(result, '$.finishes_at') = ?
        ORDER BY created_at DESC LIMIT 1",
        [$baseId, $job['starts_at'], $job['object_id'], $job['action'], $job['finishes_at']])->fetchColumn();
    return $key === false ? null : $key;
}

function cancelBuilderJob(PDO $db, array &$village, array $body, string $key): array
{
    $base = (int) $village['id'];
    $job = builderJob($db, $base, $body['object_id'] ?? null);
    $action = $job['action'];
    requireEconomy(in_array($action, ['clear','build','upgrade'], true), 'Không thể hủy việc này.');
    $job['starts_at'] = strtotime($job['starts_at'].' UTC');
    $job['finishes_at'] = $job['finished_epoch'];
    $paid = builderPurchase($db, $base, $job);
    requireEconomy($paid !== null && ($body['job_ref'] ?? '') === hash('sha256', $paid), 'Công việc đã thay đổi. Hãy chọn lại.');
    $refund = [];
    $divisor = $action === 'clear' ? 1 : 2;
    foreach (dbQuery($db, 'SELECT resource, delta FROM resource_ledger
        WHERE base_id = ? AND operation_key = ? AND reason = ? AND delta < 0', [$base, $paid, $action]) as $charge) {
        $refund[$charge['resource']] = intdiv(-(int) $charge['delta'], $divisor);
    }
    $uranium = (int) dbQuery($db, 'SELECT amount FROM personal_uranium_ledger
        WHERE base_id = ? AND operation_key = ?', [$base, $paid])->fetchColumn();
    requireRewardSpace($db, $village, array_filter($refund));
    foreach ($refund as $field => $amount) {
        if ($amount) applyResource($db, $village, $field, $amount, $key, 'cancel_'.$action);
    }
    if ($uranium > 1) {
        $refund['uranium'] = intdiv($uranium, 2);
        dbQuery($db, 'UPDATE personal_uranium SET balance = balance + ? WHERE base_id = ?', [$refund['uranium'], $base]);
    }
    $id = $job['object_id'];
    dbQuery($db, 'DELETE FROM builder_finish_quotes WHERE base_id = ? AND object_id = ?', [$base, $id]);
    dbQuery($db, 'DELETE FROM builder_jobs WHERE base_id = ? AND object_id = ?', [$base, $id]);
    if ($action === 'build') {
        dbQuery($db, 'DELETE FROM base_objects WHERE base_id = ? AND id = ?', [$base, $id]);
    }
    return ['action'=>'cancel_job', 'object_id'=>$id, 'cancelled'=>$action, 'refund'=>$refund];
}

function jobSignature(array $job): string
{
    return hash('sha256', json_encode($job, JSON_THROW_ON_ERROR));
}

// APK 7.6.12, Utility::getCostToBuyTime and calculateExchangeCost.
// The original client interpolates using single-precision arithmetic, then floors.
function builderFinishPrice(int $seconds): int
{
    if ($seconds <= 0) return 0;
    $weeks = intdiv($seconds, 604800);
    $rest = $seconds % 604800;
    $base = $weeks * 2000;
    if (!$rest) return $base;
    if ($rest <= 60) return $base + 2;
    $single = static fn(float $n): float => unpack('f', pack('f', $n))[1];
    $start = 60;
    $cost = 2;
    foreach ([3600 => 40, 86400 => 520, 604800 => 2000] as $end => $price) {
        if ($rest <= $end) {
            $product = $single(($price - $cost) * ($rest - $start));
            return $base + (int) floor($single($cost + $single($product / ($end - $start))));
        }
        $start = $end;
        $cost = $price;
    }
    throw new LogicException('Invalid time interval');
}

function quoteBuilderFinish(PDO $db, int $baseId, array $body, int $now): array
{
    $job = builderJob($db, $baseId, $body['object_id'] ?? null);
    $remaining = $job['finished_epoch'] - $now;
    requireEconomy($remaining > 0, 'Việc thợ xây đã hoàn thành.');
    $rule = villageRule($db, 'BuilderFinishV1');
    $price = builderFinishPrice($remaining);
    $expiry = min($job['finished_epoch'], $now + (int) $rule['quote_seconds']);
    $token = bin2hex(random_bytes(32));
    dbQuery($db, 'INSERT INTO builder_finish_quotes (base_id, object_id, quote_hash, job_signature, price_g, expires_at)
        VALUES (?, ?, UNHEX(?), UNHEX(?), ?, FROM_UNIXTIME(?))
        ON DUPLICATE KEY UPDATE object_id = VALUES(object_id), quote_hash = VALUES(quote_hash),
        job_signature = VALUES(job_signature), price_g = VALUES(price_g), expires_at = VALUES(expires_at)',
        [$baseId, $job['object_id'], hash('sha256', $token), jobSignature($job), $price, $expiry]);
    return ['action' => 'quote_finish', 'object_id' => $job['object_id'], 'quote' => $token, 'remaining' => $remaining, 'price_g' => $price, 'expires_at' => $expiry];
}

function quickFinishBuilder(PDO $db, array &$village, array $body, string $key, int $now): array
{
    $baseId = (int) $village['id'];
    $token = $body['quote'] ?? null;
    requireEconomy(is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token) === 1, 'Báo giá không hợp lệ.', 422);
    $quote = dbQuery($db, 'SELECT object_id, HEX(job_signature) AS job_signature, price_g,
        UNIX_TIMESTAMP(expires_at) AS expires_at FROM builder_finish_quotes WHERE base_id = ? AND quote_hash = UNHEX(?)',
        [$baseId, hash('sha256', $token)])->fetch();
    requireEconomy($quote && $quote['expires_at'] > $now, 'Báo giá đã hết hạn. Hãy lấy báo giá mới.');
    $job = builderJob($db, $baseId, $quote['object_id']);
    requireEconomy(hash_equals(strtolower($quote['job_signature']), jobSignature($job)),
        'Việc thợ xây đã thay đổi. Hãy lấy báo giá mới.');
    $price = min((int) $quote['price_g'], builderFinishPrice($job['finished_epoch'] - $now));
    requireEconomy($price > 0, 'Việc thợ xây đã hoàn thành.');
    applyResource($db, $village, 'premium_g', -$price, $key, 'quick_finish');
    dbQuery($db, 'UPDATE builder_jobs SET finishes_at = FROM_UNIXTIME(?) WHERE base_id = ? AND object_id = ?',
        [$now, $baseId, $job['object_id']]);
    dbQuery($db, 'DELETE FROM builder_finish_quotes WHERE base_id = ?', [$baseId]);
    return ['action' => 'quick_finish', 'object_id' => $job['object_id'], 'price_g' => $price];
}

function builderToolView(PDO $db, int $baseId): array
{
    $rewards = dbQuery($db, 'SELECT object_id, obstacle_code, elixir_reward, dark_elixir_reward
        FROM obstacle_clear_receipts WHERE base_id = ? AND claimed_at IS NULL ORDER BY object_id', [$baseId])->fetchAll();
    return [
        'offer' => builderHutOffer($db, $baseId),
        'clear_rewards' => $rewards,
        'clear_experience' => (int) dbQuery($db, 'SELECT COALESCE(SUM(experience), 0) FROM obstacle_clear_receipts WHERE base_id = ?',
            [$baseId])->fetchColumn(),
    ];
}
