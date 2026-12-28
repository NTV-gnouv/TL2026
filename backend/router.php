<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (!is_string($path) || ($path !== '/api' && !str_starts_with($path, '/api/'))) {
    return false;
}

require __DIR__ . '/src/Database.php';
require __DIR__ . '/src/Village.php';
require __DIR__ . "/src/Economy.php";
require __DIR__ . "/src/Production.php";
require __DIR__ . "/src/BattleSimulation.php";
require __DIR__ . "/src/BattleGarrison.php";
require __DIR__ . "/src/Pve.php";
require __DIR__ . "/src/Raid.php";
require __DIR__ . "/src/Clan.php";
require __DIR__ . "/src/ClanWar.php";
require __DIR__ . "/src/Expansion.php";
require __DIR__ . "/src/Arena.php";
require __DIR__ . "/src/Uranium.php";
require __DIR__ . "/src/UraniumShop.php";
require __DIR__ . "/src/Onboarding.php";
require __DIR__ . "/src/Items.php";
require __DIR__ . "/src/BuilderTools.php";
require __DIR__ . "/src/TimedObjectives.php";
require __DIR__ . "/src/Tutorial.php";
require __DIR__ . '/src/Auth.php';

final class ApiError extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}

function readBody(): array
{
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    if ($type !== 'application/json') {
        throw new ApiError(415, 'Yêu cầu cần gửi dữ liệu JSON.');
    }
    $body = file_get_contents('php://input', false, null, 0, 4097);
    if ($body === false || strlen($body) > 4096) {
        throw new ApiError(413, 'Dữ liệu gửi lên vượt quá giới hạn.');
    }
    $decoded = json_decode($body, false, 16);
    if (!$decoded instanceof stdClass) {
        throw new ApiError(400, 'Dữ liệu JSON không hợp lệ.');
    }
    return (array) $decoded;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$routes = [
    '/api/health' => 'GET',
    '/api/auth/register' => 'POST',
    '/api/auth/login' => 'POST',
    '/api/auth/logout' => 'POST',
    '/api/me' => 'GET',
    '/api/village' => 'GET',
    '/api/village/action' => 'POST',
    '/api/catalog/map' => 'GET',
    '/api/catalog/expansion' => 'GET',
    '/api/pve' => 'GET',
    '/api/pve/action' => 'POST',
    '/api/raid' => 'GET',
    '/api/raid/replay' => 'GET',
    '/api/raid/action' => 'POST',
    '/api/clan' => 'GET',
    '/api/clan/replay' => 'GET',
    '/api/clan/action' => 'POST',
    '/api/war' => 'GET',
    '/api/war/action' => 'POST',
    '/api/arena2/teams' => 'GET',
    '/api/arena2/teams/action' => 'POST',
    '/api/uranium' => 'GET',
    '/api/uranium/shop' => 'GET',
    '/api/uranium/action' => 'POST',
    '/api/onboarding/claim' => 'POST',
    '/api/events/manage' => 'POST',
    '/api/tutorial' => 'GET',
    '/api/tutorial/defense' => 'POST',
];

try {
    if (!isset($routes[$path])) {
        throw new ApiError(404, 'API không tồn tại.');
    }
    if ($_SERVER['REQUEST_METHOD'] !== $routes[$path]) {
        header('Allow: ' . $routes[$path]);
        throw new ApiError(405, 'Phương thức không hỗ trợ.');
    }

    $body = $routes[$path] === 'POST' ? readBody() : [];
    $db = connectDatabase();
    switch ($path) {
        case '/api/health':
            if (!dbQuery($db, 'SELECT 1 FROM starter_templates WHERE code = ?', [STARTER_TEMPLATE])->fetchColumn()) {
                throw new ApiError(503, 'Dữ liệu làng khởi đầu chưa sẵn sàng.');
            }
            $response = ['status' => 'ok'];
            $publishedRevision = dirname(__DIR__) . '/.local/published-revision';
            if (is_readable($publishedRevision)) {
                $revision = trim((string) file_get_contents($publishedRevision));
                if (preg_match('/\A[0-9a-f]{40}\z/', $revision) === 1) {
                    $response['revision'] = $revision;
                }
            }
            break;
        case '/api/auth/register':
            $response = ['account' => registerAccount($db, $body)];
            http_response_code(201);
            break;
        case '/api/auth/login':
            $response = ['account' => loginAccount($db, $body)];
            break;
        case '/api/auth/logout':
            logoutAccount($db);
            $response = ['status' => 'ok'];
            break;
        case '/api/me':
            $response = ['account' => readAccount($db)];
            break;
        case '/api/village':
            $account = readAccount($db);
            $response = ['village' => readVillage($db, (int) $account['id'])];
            break;
        case '/api/village/action':
            $account = readAccount($db);
            $response = changeVillage($db, (int) $account['id'], $body);
            break;
        case '/api/pve':
            $account = readAccount($db);
            $response = pveStatus($db, (int) $account['id']);
            break;
        case '/api/pve/action':
            $account = readAccount($db);
            $response = pveAction($db, (int) $account['id'], $body);
            break;
        case '/api/raid':
            $account = readAccount($db);
            $response = raidStatus($db, (int) $account['id']);
            break;
        case '/api/raid/action':
            $account = readAccount($db);
            $response = raidAction($db, (int) $account['id'], $body);
            break;
        case '/api/raid/replay':
            $account = readAccount($db);
            $response = raidReplay($db, (int) $account['id'], $_GET['battle_id'] ?? null);
            break;
        case '/api/clan':
            $account = readAccount($db);
            $response = clanStatus($db, (int) $account['id']);
            break;
        case '/api/clan/replay':
            $account = readAccount($db);
            $response = raidReplay($db, (int) $account['id'], $_GET['message_id'] ?? null, true);
            break;
        case '/api/clan/action':
            $account = readAccount($db);
            $response = clanAction($db, (int) $account['id'], $body);
            break;
        case '/api/war':
            $account = readAccount($db);
            $response = warStatus($db, (int) $account['id']);
            break;
        case '/api/war/action':
            $account = readAccount($db);
            $response = warAction($db, (int) $account['id'], $body);
            break;
        case '/api/onboarding/claim':
            $account = readAccount($db);
            $response = claimOnboarding($db, (int) $account['id'], $body);
            break;
        case '/api/events/manage':
            $account = readAccount($db);
            $response = manageEvent($db, (int) $account['id'], $body);
            break;
        case '/api/tutorial':
        case '/api/tutorial/defense':
            $account = readAccount($db);
            $response = tutorialRequest($db, (int) $account['id'], $path === '/api/tutorial/defense');
            break;
        case '/api/arena2/teams':
            $account = readAccount($db);
            $response = arenaTeamStatus($db, (int) $account['id']);
            break;
        case '/api/arena2/teams/action':
            $account = readAccount($db);
            $response = arenaTeamAction($db, (int) $account['id'], $body);
            break;
        case '/api/uranium':
            $account = readAccount($db);
            $response = uraniumStatus($db, raidBaseId($db, (int) $account['id']));
            break;
        case '/api/uranium/shop':
            $account = readAccount($db);
            $response = uraniumShopStatus($db, (int) $account['id']);
            break;
        case '/api/uranium/action':
            $account = readAccount($db);
            $response = uraniumShopAction($db, (int) $account['id'], $body, time());
            break;
        case '/api/catalog/expansion':
            readAccount($db);
            $mode = $_GET['mode'] ?? null;
            requireEconomy(is_string($mode), 'Cần chọn chế độ.', 422);
            $response = expansionRules($db, $mode);
            break;
        case '/api/catalog/map':
            readAccount($db);
            $entries = $db->query("SELECT category, code, level,
                CAST(JSON_VALUE(attributes, '$.width') AS UNSIGNED) AS width,
                CAST(JSON_VALUE(attributes, '$.height') AS UNSIGNED) AS height,
                CAST(JSON_VALUE(attributes, '$.gold') AS UNSIGNED) AS gold,
                CAST(JSON_VALUE(attributes, '$.elixir') AS UNSIGNED) AS elixir,
                CAST(JSON_VALUE(attributes, '$.darkElixir') AS UNSIGNED) AS dark_elixir,
                CAST(JSON_VALUE(attributes, '$.uraniumRequired') AS UNSIGNED) AS uranium,
                CAST(JSON_VALUE(attributes, '$.buildTime') AS UNSIGNED) AS build_time,
                CAST(JSON_VALUE(attributes, '$.townHallLevelRequired') AS UNSIGNED) AS town_hall_required
                FROM catalog_entries WHERE category IN ('building','obstacle')
                ORDER BY category, code, level")->fetchAll();
            $response = ['entries' => $entries];
            break;
    }
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    if ($error instanceof ApiError) {
        http_response_code($error->status);
        $message = $error->getMessage();
    } else {
        http_response_code(500);
        error_log((string) $error);
        $message = 'Máy chủ chưa thể xử lý yêu cầu.';
    }
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
}
