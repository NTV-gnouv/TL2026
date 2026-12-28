<?php
declare(strict_types=1);

const STARTER_ITEM_CONFIG = 'StarterItemsV1';
const STARTER_ITEM_GRANT = 'grant:starter-items-v1';

function villageRule(PDO $db, string $code): array
{
    $value = dbQuery($db, 'SELECT attributes FROM catalog_rules WHERE code = ?', [$code])->fetchColumn();
    if ($value === false) {
        throw new RuntimeException("Missing village rule: $code");
    }
    return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
}

function requireRewardSpace(PDO $db, array $village, array $reward): void
{
    $capacity = storageCapacity($db, (int) $village['id']);
    foreach ($reward as $resource => $amount) {
        if (isset($capacity[$resource])) {
            requireEconomy($village[$resource] + $amount <= $capacity[$resource],
                'Kho chưa đủ chỗ. Hãy dùng bớt tài nguyên hoặc nâng cấp kho rồi thử lại.');
        }
    }
}

function grantStarterItems(PDO $db, int $baseId): array
{
    $hash = hash('sha256', STARTER_ITEM_CONFIG);
    if (readOperationResult($db, $baseId, STARTER_ITEM_GRANT, $hash) !== null) {
        return ['action' => 'starter_items', 'already_granted' => true];
    }
    $config = villageRule($db, STARTER_ITEM_CONFIG);
    foreach ($config['items'] as $item) {
        $properties = json_encode([
            'name' => $item['name'], 'resource' => $item['resource'], 'amount' => $item['amount'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        dbQuery($db, 'INSERT INTO player_items (base_id, config_code, item_code, quantity, properties)
            VALUES (?, ?, ?, ?, ?)', [$baseId, STARTER_ITEM_CONFIG, $item['code'], $item['quantity'], $properties]);
    }
    $result = ['action' => 'starter_items', 'already_granted' => false];
    recordOperationResult($db, $baseId, STARTER_ITEM_GRANT, $hash, $result);
    return $result;
}

function itemView(PDO $db, int $baseId, int $now): array
{
    $items = dbQuery($db, 'SELECT id, item_code, quantity, properties,
        CAST(UNIX_TIMESTAMP(expires_at) AS SIGNED) AS expires_at
        FROM player_items WHERE base_id = ? AND config_code = ? ORDER BY id', [$baseId, STARTER_ITEM_CONFIG])->fetchAll();
    foreach ($items as &$item) {
        $properties = json_decode($item['properties'], true, 512, JSON_THROW_ON_ERROR);
        $item += $properties;
        $item['expired'] = $item['expires_at'] !== null && $item['expires_at'] <= $now;
        unset($item['properties']);
    }
    unset($item);
    return [
        'entries' => $items, 'batch_use' => true,
        'essence' => ['price' => ESSENCE_G, 'quantity' => (int) dbQuery($db, "SELECT COALESCE(SUM(quantity),0) FROM player_items WHERE base_id = ? AND config_code = 'Item' AND item_code = 'ITEM_60'", [$baseId])->fetchColumn()],
        'starter_granted' => readOperationResult($db, $baseId, STARTER_ITEM_GRANT, hash('sha256', STARTER_ITEM_CONFIG)) !== null,
    ];
}

function useVillageItem(PDO $db, array &$village, array $body, string $key, int $now): array
{
    $itemId = $body['item_id'] ?? null;
    requireEconomy(is_int($itemId) && $itemId > 0, 'Mã vật phẩm không hợp lệ.', 422);
    $row = dbQuery($db, 'SELECT id, quantity, properties, UNIX_TIMESTAMP(expires_at) AS expires_at
        FROM player_items WHERE id = ? AND base_id = ? AND config_code = ?', [$itemId, $village['id'], STARTER_ITEM_CONFIG])->fetch();
    requireEconomy((bool) $row, 'Không tìm thấy vật phẩm trong kho.', 404);
    requireEconomy($row['expires_at'] === null || $row['expires_at'] > $now, 'Vật phẩm đã hết hạn.');
    $effect = json_decode($row['properties'], true, 512, JSON_THROW_ON_ERROR);
    $resource = $effect['resource'] ?? null;
    $amount = $effect['amount'] ?? null;
    if (!in_array($resource, ['gold', 'elixir', 'dark_elixir'], true) || !is_int($amount) || $amount < 1) {
        throw new RuntimeException('Unsupported item effect.');
    }
    $count = $body['quantity'] ?? 1;
    requireEconomy(is_int($count) && $count > 0 && $count <= $row['quantity'], 'Số lượng vượt quá kho.', 422);
    $amount *= $count;
    requireRewardSpace($db, $village, [$resource => $amount]);
    applyResource($db, $village, $resource, $amount, $key, 'item_use');
    if ($row['quantity'] === $count) {
        dbQuery($db, 'DELETE FROM player_items WHERE id = ? AND base_id = ?', [$itemId, $village['id']]);
    } else {
        dbQuery($db, 'UPDATE player_items SET quantity = quantity - ? WHERE id = ? AND base_id = ?', [$count, $itemId, $village['id']]);
    }
    return ['action' => 'use_item', 'item_id' => $itemId, 'resource' => $resource, 'amount' => $amount];
}

// ITEM_60 in localization_vn. The supplied shop shows 340 G for 17 and 800 G for 40.
const ESSENCE_G = 20;

function buyEssence(PDO $db, array &$village, array $body, string $key): array
{
    $quantity = $body['quantity'] ?? null;
    requireEconomy(is_int($quantity) && $quantity > 0 && $quantity <= intdiv($village['premium_g'], ESSENCE_G),
        'Số lượng không hợp lệ hoặc không đủ G.', 422);
    $total = ESSENCE_G * $quantity;
    applyResource($db, $village, 'premium_g', -$total, $key, 'buy_essence');
    // changeVillage holds the base lock and records the operation in the same transaction.
    $id = dbQuery($db, "SELECT id FROM player_items WHERE base_id = ? AND config_code = 'Item'
        AND item_code = 'ITEM_60' AND level = 1 AND expires_at IS NULL LIMIT 1", [$village['id']])->fetchColumn();
    if ($id === false) {
        dbQuery($db, "INSERT INTO player_items (base_id,config_code,item_code,quantity,properties)
            VALUES (?, 'Item', 'ITEM_60', ?, '{}')", [$village['id'], $quantity]);
    } else {
        dbQuery($db, 'UPDATE player_items SET quantity = quantity + ? WHERE id = ?', [$quantity, $id]);
    }
    return ['action' => 'buy_essence', 'quantity' => $quantity, 'price_g' => $total];
}
