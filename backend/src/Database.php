<?php
declare(strict_types=1);

function connectDatabase(): PDO
{
    $root = dirname(__DIR__, 2);
    $configPath = getenv('THOILOAN_CONFIG') ?: $root . '/.local/hosting.php';
    $config = is_file($configPath) ? require $configPath : [];
    if (!is_array($config)) {
        throw new RuntimeException('Invalid hosting configuration.');
    }
    $socket = getenv('THOILOAN_DB_SOCKET') ?: $root . '/.local/mariadb/mysql.sock';
    $dsn = getenv('THOILOAN_DB_DSN') ?: ($config['dsn'] ?? "mysql:unix_socket={$socket};dbname=thoiloan_server;charset=utf8mb4");
    $user = getenv('THOILOAN_DB_USER') ?: ($config['user'] ?? 'thoiloan_api');
    $password = getenv('THOILOAN_APP_DB_PASSWORD') ?: ($config['password'] ?? '');
    if ($password === '') {
        throw new RuntimeException('Backend database credentials are missing.');
    }
    $db = new PDO(
        $dsn,
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    $db->exec("SET time_zone = '+00:00'");
    return $db;
}

function dbQuery(PDO $db, string $sql, array $parameters = []): PDOStatement
{
    $statement = $db->prepare($sql);
    $statement->execute($parameters);
    return $statement;
}

function namespacedOperationKey(string $prefix, array $body): array
{
    $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
    requireEconomy(preg_match('/^[a-zA-Z0-9_-]{8,64}$/D', $key) === 1, 'Thiếu mã thao tác hợp lệ.', 422);
    ksort($body);
    return [$prefix . ':' . $key, hash('sha256', json_encode($body, JSON_THROW_ON_ERROR))];
}

function readOperationResult(PDO $db, int $baseId, string $key, string $hash): ?array
{
    $row = dbQuery($db, 'SELECT HEX(command_hash) AS command_hash, result FROM village_operations
        WHERE base_id = ? AND operation_key = ?', [$baseId, $key])->fetch();
    if (!$row) {
        return null;
    }
    requireEconomy(strtolower($row['command_hash']) === $hash, 'Mã thao tác đã được dùng cho yêu cầu khác.');
    return json_decode($row['result'], true, 512, JSON_THROW_ON_ERROR);
}

function recordOperationResult(PDO $db, int $baseId, string $key, string $hash, array $result): void
{
    dbQuery($db, 'INSERT INTO village_operations (base_id, operation_key, command_hash, result)
        VALUES (?, ?, UNHEX(?), ?)', [$baseId, $key, $hash, json_encode($result, JSON_THROW_ON_ERROR)]);
}
