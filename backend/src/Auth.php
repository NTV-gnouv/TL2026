<?php
declare(strict_types=1);

const SESSION_COOKIE = 'thoiloan_session';
const SESSION_SECONDS = 86400 * 7;
const DUMMY_PASSWORD_HASH = '$2y$10$XGydbutNjHbOGwT3EqT0X.ObiiQpoRB53VX6IrHlspgKN4Se9PY4O';

function credentials(array $body): array
{
    $handle = $body['handle'] ?? null;
    $password = $body['password'] ?? null;
    if (!is_string($handle) || preg_match('/\A[a-zA-Z0-9_]{3,24}\z/', $handle) !== 1) {
        throw new ApiError(422, 'Tên tài khoản cần 3–24 ký tự, gồm chữ Latin, số hoặc dấu gạch dưới.');
    }
    if (!is_string($password) || strlen($password) < 10 || strlen($password) > 72 || str_contains($password, "\0")) {
        throw new ApiError(422, 'Mật khẩu cần từ 10 đến 72 byte.');
    }
    return [strtolower($handle), $password];
}

function registerAccount(PDO $db, array $body): array
{
    [$handle, $password] = credentials($body);
    $passwordHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
    $db->beginTransaction();
    try {
        dbQuery($db, 'INSERT INTO accounts (handle, password_hash) VALUES (?, ?)', [$handle, $passwordHash]);
    } catch (PDOException $error) {
        if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
            throw new ApiError(409, 'Tên tài khoản đã được sử dụng.');
        }
        throw $error;
    }

    $account = ['id' => (int) $db->lastInsertId(), 'handle' => $handle];
    createStarterVillage($db, $account['id'], $handle);
    $token = createSession($db, $account['id']);
    $db->commit();
    writeSessionCookie($token);
    return $account;
}

function loginAccount(PDO $db, array $body): array
{
    [$handle, $password] = credentials($body);
    $account = dbQuery($db, 'SELECT id, handle, password_hash FROM accounts WHERE handle = ?', [$handle])->fetch();
    $hash = $account['password_hash'] ?? null;
    if (!password_verify($password, $hash ?? DUMMY_PASSWORD_HASH) || !$hash) {
        throw new ApiError(401, 'Tên tài khoản hoặc mật khẩu chưa đúng.');
    }

    writeSessionCookie(createSession($db, (int) $account['id']));
    return ['id' => $account['id'], 'handle' => $account['handle']];
}

function createSession(PDO $db, int $accountId): string
{
    $token = bin2hex(random_bytes(32));
    dbQuery($db, 'DELETE FROM account_sessions WHERE account_id = ? AND expires_at <= UTC_TIMESTAMP(3)', [$accountId]);
    $previous = sessionToken();
    if ($previous !== null) {
        dbQuery($db, 'DELETE FROM account_sessions WHERE token_hash = UNHEX(?)', [hash('sha256', $previous)]);
    }
    dbQuery($db, 'INSERT INTO account_sessions (token_hash, account_id, expires_at)
        VALUES (UNHEX(?), ?, TIMESTAMPADD(SECOND, ?, UTC_TIMESTAMP(3)))', [
        hash('sha256', $token), $accountId, SESSION_SECONDS,
    ]);
    return $token;
}

function sessionToken(): ?string
{
    $token = $_COOKIE[SESSION_COOKIE] ?? null;
    return is_string($token) && preg_match('/\A[0-9a-f]{64}\z/', $token) === 1 ? $token : null;
}

function readAccount(PDO $db): array
{
    $token = sessionToken();
    $account = $token === null ? false : dbQuery($db, 'SELECT a.id, a.handle
        FROM account_sessions s JOIN accounts a ON a.id = s.account_id
        WHERE s.token_hash = UNHEX(?) AND s.expires_at > UTC_TIMESTAMP(3)', [hash('sha256', $token)])->fetch();
    if (!$account) {
        throw new ApiError(401, 'Bạn cần đăng nhập.');
    }
    return $account;
}

function logoutAccount(PDO $db): void
{
    $token = sessionToken();
    if ($token !== null) {
        dbQuery($db, 'DELETE FROM account_sessions WHERE token_hash = UNHEX(?)', [hash('sha256', $token)]);
    }
    writeSessionCookie(null);
}

function writeSessionCookie(?string $token): void
{
    setcookie(SESSION_COOKIE, $token ?? '', [
        'expires' => $token === null ? time() - 3600 : time() + SESSION_SECONDS,
        'path' => '/api/',
        'httponly' => true,
        'secure' => getenv('THOILOAN_HTTPS') === '1' || in_array($_SERVER['HTTPS'] ?? '', ['on', '1'], true),
        'samesite' => 'Strict',
    ]);
}
