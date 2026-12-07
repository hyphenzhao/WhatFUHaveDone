<?php
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/response.php';
require_once __DIR__ . '/../includes/schedule_store.php';
require_once __DIR__ . '/../includes/schedule_parse.php';
require_once __DIR__ . '/../includes/schedule_ics.php';
require_once __DIR__ . '/../includes/schedule_calendar.php';

header('Cache-Control: private, no-store');
$method = get_method();
$action = get_path_parts()[2] ?? '';
$validId = preg_match('/^[a-f0-9]{32}$/D', $action) === 1;
$google = schedule_google_config();
if ($google && !schedule_calendar_access($google)) json_error('Google Calendar 已配置，请通过受保护的网站地址访问日程。', 403);
if ($method !== 'GET' && (!schedule_same_origin() || !str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json'))) {
    json_error('不允许跨站请求或非 JSON 请求。', 403);
}

try {
    if ($method === 'POST' && $action === 'parse') {
        json_success(schedule_parse(schedule_text(get_json_input(), 'text')));
    }
    if ($method === 'POST' && $action === 'preview') {
        $input = get_json_input();
        $zone = schedule_zone(schedule_text($input, 'timezone', SCHEDULE_PRIMARY));
        $startOptions = schedule_wall_instants(schedule_text($input, 'starts_local'), $zone);
        if (!$startOptions) json_error('无效的当地时间；夏令时开始时会跳过一小时。', 422);
        $duration = filter_var($input['duration_minutes'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1440]]);
        if ($duration === false) json_error('持续时间需为 1–1440 分钟。', 422);
        json_success(array_map(static fn(DateTimeImmutable $date) => [
            'start' => $date->format(DATE_ATOM),
            'end' => schedule_end($date, ['duration_minutes' => $duration])->format(DATE_ATOM),
        ], $startOptions));
    }
    $db = schedule_db();
    if ($method === 'GET' && $action === 'calendar') {
        $zone = new DateTimeZone(date_default_timezone_get());
        [$from, $to] = schedule_calendar_range(schedule_text($_GET, 'month'), $zone);
        json_success([
            'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'timezone' => $zone->getName(),
            ...schedule_list($db, $from, $to, true),
        ]);
    }
    if ($method === 'GET' && $validId) {
        $row = schedule_find($db, $action);
        if (!$row) json_error('日程不存在或已删除。', 404);
        json_success(schedule_serialize($row));
    }
    if ($method === 'GET' && $action === 'ics') {
        $id = $_GET['id'] ?? '';
        if (!is_string($id) || ($id !== '' && !preg_match('/^[a-f0-9]{32}$/D', $id))) json_error('无效的日程 ID。');
        if ($id) {
            $row = schedule_find($db, $id);
            if (!$row) json_error('日程不存在。', 404);
            $events = [$row];
        } else {
            $events = $db->query('SELECT * FROM schedule_events WHERE deleted = 0 ORDER BY starts_at')->fetchAll();
        }
        $body = schedule_ics($events);
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: attachment; filename="worklog-' . ($id ?: 'schedule') . '.ics"');
        echo $body;
        exit;
    }
    if ($method === 'GET' && $action === '') {
        $today = (new DateTimeImmutable('today', schedule_zone(SCHEDULE_PRIMARY)))->format('Y-m-d');
        $view = schedule_text($_GET, 'view', 'week');
        $anchor = schedule_text($_GET, 'anchor', $today);
        [$from, $to] = schedule_range($view, $anchor);
        json_success([
            'today' => $today, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'),
            ...schedule_list($db, $from, $to),
        ]);
    }
    if ($method === 'POST' && $action === '') {
        $input = get_json_input();
        $id = schedule_text($input, 'id');
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) json_error('缺少有效的确认编号。', 422);
        $event = schedule_validate($input);
        $cols = array_keys($event);
        $db->prepare('INSERT INTO schedule_events (id, updated_at, ' . implode(', ', $cols) . ')
            VALUES (?, UTC_TIMESTAMP(), ' . implode(', ', array_fill(0, count($cols), '?')) . ')
            ON DUPLICATE KEY UPDATE id = id')->execute([$id, ...array_values($event)]);
        $row = schedule_find($db, $id);
        if (!$row) json_error('这个确认编号对应的日程已经删除。', 409);
        schedule_calendar_after_change($google, $id);
        json_success(schedule_serialize($row));
    }
    if ($validId && ($method === 'PUT' || $method === 'DELETE')) {
        $input = get_json_input();
        $revision = filter_var($input['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$revision) json_error('缺少日程版本，请刷新后重试。', 422);
        if ($method === 'PUT') {
            $event = schedule_validate($input);
            if (!array_key_exists('location', $input)) unset($event['location']);
            $fields = implode(', ', array_map(static fn($col) => $col . ' = ?', array_keys($event)));
            $query = $db->prepare('UPDATE schedule_events SET ' . $fields . ', revision = revision + 1, updated_at = UTC_TIMESTAMP()
                WHERE id = ? AND revision = ? AND deleted = 0');
            $query->execute([...array_values($event), $action, $revision]);
        } else {
            // Keep a tombstone so a deleted meeting can be removed from external calendars even after an outage.
            $query = $db->prepare("UPDATE schedule_events SET deleted = 1, title = '', meeting_url = NULL, location = NULL, reminders = '[]',
                revision = revision + 1, updated_at = UTC_TIMESTAMP() WHERE id = ? AND revision = ? AND deleted = 0");
            $query->execute([$action, $revision]);
        }
        if (!$query->rowCount()) json_error('日程已更改或删除，请刷新后重试。', 409);
        $row = $method === 'PUT' ? schedule_find($db, $action) : null;
        schedule_calendar_after_change($google, $action);
        json_success($row ? schedule_serialize($row) : null);
    }
    json_error('日程接口不存在或请求方法不支持。', 404);
} catch (InvalidArgumentException $error) {
    json_error($error->getMessage(), 422);
} catch (Throwable $error) {
    error_log('Schedule request failed: ' . get_class($error));
    json_error('日程操作失败，请检查数据库或稍后重试。', 500);
}
