<?php
declare(strict_types=1);

const DAILY_CONFIG = 'DailyScheduleV1';
const LIVE_EVENT_CONFIG = 'TimedChallengeV1';

function dailyWindow(int $timestamp, string $timezone, int $rotationLength): array
{
    $zone = new DateTimeZone($timezone);
    $local = (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone)->setTime(0, 0);
    $date = $local->format('Y-m-d');
    $days = (int) (new DateTimeImmutable('1970-01-01', $zone))->diff($local)->format('%r%a');
    return [
        'cycle' => $date, 'start' => $local->getTimestamp(),
        'end' => $local->modify('+1 day')->getTimestamp(),
        'slot' => (($days % $rotationLength) + $rotationLength) % $rotationLength,
    ];
}

function addTimedObjective(PDO $db, int $baseId, string $period, string $cycle, array $rule, int $start, int $end, ?int $runId): int
{
    $key = $period . ':' . $cycle . ':' . $rule['code'];
    $existing = dbQuery($db, 'SELECT id FROM player_objectives WHERE base_id = ? AND instance_key = ?',
        [$baseId, $key])->fetchColumn();
    if ($existing !== false) {
        return (int) $existing;
    }
    $config = $period === 'daily' ? DAILY_CONFIG : LIVE_EVENT_CONFIG;
    dbQuery($db, 'INSERT INTO player_objectives (base_id, event_run_id, config_code, instance_key, target_count)
        VALUES (?, ?, ?, ?, ?)', [$baseId, $runId, $config, $key, $rule['target']]);
    $id = (int) $db->lastInsertId();
    dbQuery($db, 'INSERT INTO timed_objectives (objective_id, period, cycle_code, event_kind, title, starts_at, ends_at, reward)
        VALUES (?, ?, ?, ?, ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?), ?)',
        [$id, $period, $cycle, $rule['kind'], $rule['title'], $start, $end, json_encode($rule['reward'], JSON_THROW_ON_ERROR)]);
    return $id;
}

function assignDailyObjectives(PDO $db, int $baseId, int $when): array
{
    $config = villageRule($db, DAILY_CONFIG);
    $rotation = $config['rotation'];
    $window = dailyWindow($when, $config['timezone'], count($rotation));
    foreach ($rotation[$window['slot']] as $rule) {
        addTimedObjective($db, $baseId, 'daily', $window['cycle'], $rule, $window['start'], $window['end'], null);
    }
    return $window;
}

function liveEventRows(PDO $db, int $when): array
{
    return dbQuery($db, "SELECT id, rules_snapshot, CAST(UNIX_TIMESTAMP(starts_at) AS SIGNED) AS starts_at,
        CAST(UNIX_TIMESTAMP(ends_at) AS SIGNED) AS ends_at FROM event_runs
        WHERE config_code = ? AND status = 'scheduled' AND starts_at <= FROM_UNIXTIME(?) AND ends_at > FROM_UNIXTIME(?)
        ORDER BY id", [LIVE_EVENT_CONFIG, $when, $when])->fetchAll();
}

function assignEventObjectives(PDO $db, int $baseId, int $when): void
{
    foreach (liveEventRows($db, $when) as $event) {
        $rule = json_decode($event['rules_snapshot'], true, 512, JSON_THROW_ON_ERROR);
        addTimedObjective($db, $baseId, 'event', (string) $event['id'], ['code' => 'challenge'] + $rule,
            (int) $event['starts_at'], (int) $event['ends_at'], (int) $event['id']);
    }
}

function applyTimedProgress(PDO $db, int $baseId, string $kind, int $occurredAt): void
{
    assignDailyObjectives($db, $baseId, $occurredAt);
    assignEventObjectives($db, $baseId, $occurredAt);
    $matches = dbQuery($db, "SELECT p.id, p.current_count, p.target_count
        FROM player_objectives p JOIN timed_objectives t ON t.objective_id = p.id
        LEFT JOIN event_runs e ON e.id = p.event_run_id
        WHERE p.base_id = ? AND p.completed_at IS NULL AND t.event_kind = ?
          AND t.starts_at <= FROM_UNIXTIME(?) AND t.ends_at > FROM_UNIXTIME(?)
          AND (t.period = 'daily' OR e.status = 'scheduled')",
        [$baseId, $kind, $occurredAt, $occurredAt])->fetchAll();
    foreach ($matches as $task) {
        $next = min($task['target_count'], $task['current_count'] + 1);
        $completedAt = $next === $task['target_count'] ? gmdate('Y-m-d H:i:s', $occurredAt) : null;
        dbQuery($db, 'UPDATE player_objectives SET current_count = ?, completed_at = ? WHERE id = ? AND base_id = ?',
            [$next, $completedAt, $task['id'], $baseId]);
    }
}

function eventOperator(PDO $db, int $accountId): bool
{
    return dbQuery($db, 'SELECT 1 FROM event_operators WHERE account_id = ?', [$accountId])->fetchColumn() !== false;
}

function eventView(array $event, int $now): array
{
    $event['rules'] = json_decode($event['rules_snapshot'], true, 512, JSON_THROW_ON_ERROR);
    unset($event['rules_snapshot']);
    $event['phase'] = match ($event['status']) {
        'draft', 'cancelled' => $event['status'],
        default => $now >= $event['ends_at'] ? 'closed' : ($now < $event['starts_at'] ? 'upcoming' : 'open'),
    };
    return $event;
}

function timedView(PDO $db, array $village, array $capacity, int $now): array
{
    $baseId = (int) $village['id'];
    $daily = assignDailyObjectives($db, $baseId, $now);
    assignEventObjectives($db, $baseId, $now);
    $tasks = dbQuery($db, "SELECT p.id, p.event_run_id, p.current_count, p.target_count, p.completed_at, p.claimed_at,
        t.period, t.title, t.reward, CAST(UNIX_TIMESTAMP(t.ends_at) AS SIGNED) AS ends_at, e.status AS event_status
        FROM player_objectives p JOIN timed_objectives t ON t.objective_id = p.id
        LEFT JOIN event_runs e ON e.id = p.event_run_id
        WHERE p.base_id = ? AND ((t.period = 'daily' AND t.cycle_code = ?)
            OR (t.period = 'event' AND t.ends_at >= FROM_UNIXTIME(?)))
        ORDER BY t.period, p.id", [$baseId, $daily['cycle'], $now - 86400])->fetchAll();
    foreach ($tasks as &$task) {
        $task['reward'] = json_decode($task['reward'], true, 512, JSON_THROW_ON_ERROR);
        $task['missing_room'] = [];
        foreach ($task['reward'] as $resource => $amount) {
            if (isset($capacity[$resource]) && $village[$resource] + $amount > $capacity[$resource]) {
                $task['missing_room'][$resource] = $village[$resource] + $amount - $capacity[$resource];
            }
        }
        $task['expired'] = $now >= $task['ends_at'] || $task['event_status'] === 'cancelled';
        $task['claimable'] = !$task['expired'] && $task['completed_at'] !== null
            && $task['claimed_at'] === null && $task['missing_room'] === [];
    }
    unset($task);

    $operator = eventOperator($db, (int) dbQuery($db, 'SELECT account_id FROM bases WHERE id = ?', [$baseId])->fetchColumn());
    $query = "SELECT id, status, rules_snapshot, CAST(UNIX_TIMESTAMP(starts_at) AS SIGNED) AS starts_at,
        CAST(UNIX_TIMESTAMP(ends_at) AS SIGNED) AS ends_at FROM event_runs WHERE config_code = ?";
    $params = [LIVE_EVENT_CONFIG];
    if (!$operator) {
        $query .= " AND status = 'scheduled' AND ends_at >= FROM_UNIXTIME(?)";
        $params[] = $now - 86400;
    }
    $eventRows = dbQuery($db, $query . ' ORDER BY starts_at DESC, id DESC LIMIT 40', $params)->fetchAll();
    return [
        'daily' => $daily, 'tasks' => $tasks,
        'events' => array_map(static fn (array $row): array => eventView($row, $now), $eventRows),
        'can_manage' => $operator,
        'templates' => $operator ? villageRule($db, LIVE_EVENT_CONFIG)['templates'] : [],
    ];
}

function claimTimedObjective(PDO $db, array &$village, array $body): array
{
    $id = $body['objective_id'] ?? null;
    requireEconomy(is_int($id) && $id > 0, 'Mã nhiệm vụ không hợp lệ.', 422);
    $row = dbQuery($db, 'SELECT p.*, t.period, t.reward, CAST(UNIX_TIMESTAMP(t.starts_at) AS SIGNED) AS starts_at,
        CAST(UNIX_TIMESTAMP(t.ends_at) AS SIGNED) AS ends_at
        FROM player_objectives p JOIN timed_objectives t ON t.objective_id = p.id WHERE p.base_id = ? AND p.id = ?',
        [$village['id'], $id])->fetch();
    requireEconomy($row !== false, 'Không tìm thấy nhiệm vụ của bạn.', 404);
    $reward = json_decode($row['reward'], true, 512, JSON_THROW_ON_ERROR);
    $already = $row['claimed_at'] !== null;
    if (!$already) {
        if ($row['event_run_id'] !== null) {
            $status = dbQuery($db, 'SELECT status FROM event_runs WHERE id = ? FOR UPDATE', [$row['event_run_id']])->fetchColumn();
            requireEconomy($status === 'scheduled', 'Sự kiện đã bị hủy hoặc chưa mở.');
        }
        $now = time();
        requireEconomy($now >= $row['starts_at'] && $now < $row['ends_at'], 'Nhiệm vụ đã hết hạn hoặc chưa mở.');
        requireEconomy($row['completed_at'] !== null, 'Nhiệm vụ chưa hoàn thành.');
        requireRewardSpace($db, $village, $reward);
        foreach ($reward as $resource => $amount) {
            if (!in_array($resource, ['gold','elixir','dark_elixir','premium_g'], true) || !is_int($amount) || $amount < 1) {
                throw new RuntimeException('Invalid timed objective reward.');
            }
            applyResource($db, $village, $resource, $amount, "timed-reward:$id", $row['period'] === 'daily' ? 'daily_reward' : 'event_reward');
        }
        dbQuery($db, 'UPDATE player_objectives SET claimed_at = UTC_TIMESTAMP(3) WHERE id = ? AND base_id = ?', [$id, $village['id']]);
    }
    return ['action' => 'claim_timed', 'objective_id' => $id, 'already_claimed' => $already, 'reward' => $reward];
}

function manageEvent(PDO $db, int $accountId, array $body): array
{
    requireEconomy(eventOperator($db, $accountId), 'Tài khoản chưa có quyền quản lý sự kiện.', 403);
    $action = $body['action'] ?? null;
    requireEconomy(in_array($action, ['save_draft','schedule','cancel'], true), 'Thao tác sự kiện không hợp lệ.', 422);
    [$key, $hash] = namespacedOperationKey('event-admin', $body);
    $db->beginTransaction();
    $baseId = (int) lockVillage($db, $accountId)['id'];
    $prior = readOperationResult($db, $baseId, $key, $hash);
    if ($prior !== null) {
        $db->commit();
        return ['result' => $prior];
    }
    $id = $body['event_id'] ?? null;
    $row = null;
    if ($action !== 'save_draft' || $id !== null) {
        requireEconomy(is_int($id) && $id > 0, 'Mã sự kiện không hợp lệ.', 422);
        $row = dbQuery($db, 'SELECT *, CAST(UNIX_TIMESTAMP(starts_at) AS SIGNED) AS start_epoch,
            CAST(UNIX_TIMESTAMP(ends_at) AS SIGNED) AS end_epoch FROM event_runs
            WHERE id = ? AND config_code = ? FOR UPDATE', [$id, LIVE_EVENT_CONFIG])->fetch();
        requireEconomy((bool) $row, 'Không tìm thấy lịch sự kiện.', 404);
    }
    if ($action === 'save_draft') {
        requireEconomy(!$row || $row['status'] === 'draft', 'Chỉ sửa được bản nháp.');
        $title = is_string($body['title'] ?? null) ? trim($body['title']) : '';
        $template = $body['template'] ?? null;
        $target = $body['target'] ?? null;
        $start = $body['starts_at'] ?? null;
        $end = $body['ends_at'] ?? null;
        $choices = villageRule($db, LIVE_EVENT_CONFIG)['templates'];
        requireEconomy(is_string($template) && isset($choices[$template]) && mb_strlen($title) >= 3 && mb_strlen($title) <= 100
            && is_int($target) && $target >= 1 && $target <= 50 && is_int($start) && is_int($end)
            && $start >= time() && $end > $start && $end - $start <= 30 * 86400 && $start < time() + 365 * 86400,
            'Nhập tên, mục tiêu và lịch hợp lệ. Giờ mở phải ở tương lai.', 422);
        $snapshot = json_encode(['title' => $title, 'template' => $template, 'target' => $target] + $choices[$template],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (!$row) {
            dbQuery($db, "INSERT INTO event_runs (config_code, starts_at, ends_at, rules_snapshot, status)
                VALUES (?, FROM_UNIXTIME(?), FROM_UNIXTIME(?), ?, 'draft')", [LIVE_EVENT_CONFIG, $start, $end, $snapshot]);
            $id = (int) $db->lastInsertId();
        } else {
            dbQuery($db, 'UPDATE event_runs SET starts_at = FROM_UNIXTIME(?), ends_at = FROM_UNIXTIME(?), rules_snapshot = ?
                WHERE id = ?', [$start, $end, $snapshot, $id]);
        }
        $audit = ['status' => 'draft', 'starts_at' => $start, 'ends_at' => $end, 'rules' => json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR)];
    } else {
        if ($action === 'schedule') {
            requireEconomy($row['status'] === 'draft' && $row['start_epoch'] > time(), 'Chỉ lên lịch bản nháp có giờ mở ở tương lai.');
            $status = 'scheduled';
        } else {
            requireEconomy($row['status'] !== 'cancelled' && $row['end_epoch'] > time(), 'Sự kiện đã hủy hoặc đã đóng.');
            $status = 'cancelled';
        }
        dbQuery($db, 'UPDATE event_runs SET status = ? WHERE id = ?', [$status, $id]);
        $audit = ['status' => $status, 'starts_at' => $row['start_epoch'], 'ends_at' => $row['end_epoch'],
            'rules' => json_decode($row['rules_snapshot'], true, 512, JSON_THROW_ON_ERROR)];
    }
    dbQuery($db, 'INSERT INTO event_admin_actions (event_run_id, account_id, action, snapshot) VALUES (?, ?, ?, ?)',
        [$id, $accountId, $action, json_encode($audit, JSON_THROW_ON_ERROR)]);
    $result = ['action' => $action, 'event_id' => $id, 'status' => $audit['status']];
    recordOperationResult($db, $baseId, $key, $hash, $result);
    $db->commit();
    return ['result' => $result];
}
