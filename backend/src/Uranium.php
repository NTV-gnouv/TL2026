<?php
declare(strict_types=1);

function uraniumStatus(PDO $db, int $baseId): array
{
    $personal = dbQuery($db, 'SELECT balance FROM personal_uranium WHERE base_id = ?', [$baseId])->fetchColumn();
    $temple = dbQuery($db, "SELECT o.level, CAST(JSON_VALUE(c.attributes, '$.maxCapUranium') AS UNSIGNED) AS capacity
        FROM base_objects o JOIN catalog_entries c USING (category, code, level)
        LEFT JOIN builder_jobs j ON j.object_id = o.id AND j.action = 'build'
        WHERE o.base_id = ? AND o.code = 'KQB_3' AND j.object_id IS NULL", [$baseId])->fetch();
    $clan = dbQuery($db, 'SELECT m.clan_id, COALESCE(u.balance, 0) AS balance
        FROM clan_members m LEFT JOIN clan_uranium u ON u.clan_id = m.clan_id WHERE m.base_id = ?', [$baseId])->fetch();
    return ['personal_balance' => (int) $personal, 'temple' => $temple ?: null, 'clan' => $clan ?: null];
}

function payUraniumBuildingCost(PDO $db, int $baseId, int $amount, string $key): void
{
    if ($amount <= 0) {
        return;
    }
    $changed = dbQuery($db, 'UPDATE personal_uranium SET balance = balance - ?
        WHERE base_id = ? AND balance >= ?', [$amount, $baseId, $amount])->rowCount();
    requireEconomy($changed === 1, 'Không đủ Uranium để thực hiện công trình.');
    dbQuery($db, 'INSERT INTO personal_uranium_ledger (base_id, operation_key, amount, balance_after)
        SELECT base_id, ?, ?, balance FROM personal_uranium WHERE base_id = ?', [$key, $amount, $baseId]);
}
