<?php
/**
 * Routine tasks regression checks.
 *   php scripts/test_routine.php --unit   # pure recurrence/validation unit checks (no DB)
 *   php scripts/test_routine.php          # unit + DB integration checks (temporary user, cleaned up)
 *   php scripts/test_routine.php --http   # unit + DB + live localhost:8080 HTTP API checks
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../includes/meeting_tasks.php';
require_once __DIR__ . '/../includes/routine_tasks.php';

$unitOnly = in_array('--unit', $argv, true);
$runHttp = in_array('--http', $argv, true);
$checks = 0;

function rt_check(bool $ok, string $message): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL: ' . $message);
    $checks++;
}
function rt_dt(string $s): DateTimeImmutable {
    return new DateTimeImmutable($s, new DateTimeZone(TIMEZONE));
}

// ===== 1. Pure unit checks (no DB required) =====
rt_check(task_type_valid('general') && task_type_valid('meeting') && task_type_valid('routine'), 'task_type_valid accepts routine');
rt_check(!task_type_valid('other') && !task_type_valid(''), 'task_type_valid rejects unknown types');

rt_check(routine_normalize_weekdays([5, 1, 3, 1]) === '1,3,5', 'weekdays array deduplicated and sorted');
rt_check(routine_normalize_weekdays('7, 2') === '2,7', 'weekdays CSV parsed and sorted');
rt_check(routine_normalize_weekdays([]) === null && routine_normalize_weekdays('0,1') === null && routine_normalize_weekdays('8') === null, 'invalid weekdays rejected');

// Daily recurrence
rt_check(routine_compute_next_due('daily', '09:00', null, null, rt_dt('2026-12-06 08:59:59'))->format('Y-m-d H:i:s') === '2026-12-06 09:00:00', 'daily before time fires today');
rt_check(routine_compute_next_due('daily', '09:00', null, null, rt_dt('2026-12-06 09:00:00'))->format('Y-m-d H:i:s') === '2026-12-07 09:00:00', 'daily at exact time advances to tomorrow');
rt_check(routine_compute_next_due('daily', '00:00', null, null, rt_dt('2026-12-31 23:59:00'))->format('Y-m-d H:i:s') === '2027-01-01 00:00:00', 'daily wraps across year boundary');

// Weekly recurrence (2026-12-07 is Monday)
rt_check(routine_compute_next_due('weekly', '09:00', '1,3,5', null, rt_dt('2026-12-07 08:30:00'))->format('Y-m-d H:i:s') === '2026-12-07 09:00:00', 'weekly before time on matching weekday fires today');
rt_check(routine_compute_next_due('weekly', '09:00', '1,3,5', null, rt_dt('2026-12-07 09:00:00'))->format('Y-m-d H:i:s') === '2026-12-09 09:00:00', 'weekly after Monday fires Wednesday');
rt_check(routine_compute_next_due('weekly', '09:00', '1', null, rt_dt('2026-12-07 09:01:00'))->format('Y-m-d H:i:s') === '2026-12-14 09:00:00', 'single weekday wraps +7 days');
rt_check(routine_compute_next_due('weekly', '18:00', '1,5', null, rt_dt('2026-12-11 19:00:00'))->format('Y-m-d H:i:s') === '2026-12-14 18:00:00', 'Friday after time wraps to next Monday');

// Monthly recurrence (including short-month clamping & leap year)
rt_check(routine_compute_next_due('monthly', '09:00', null, 31, rt_dt('2026-01-31 09:05:00'))->format('Y-m-d H:i:s') === '2026-02-28 09:00:00', 'monthly 31 clamps to Feb 28 in non-leap year');
rt_check(routine_compute_next_due('monthly', '09:00', null, 31, rt_dt('2028-01-31 09:05:00'))->format('Y-m-d H:i:s') === '2028-02-29 09:00:00', 'monthly 31 clamps to Feb 29 in leap year');
rt_check(routine_compute_next_due('monthly', '09:00', null, 31, rt_dt('2026-02-28 09:05:00'))->format('Y-m-d H:i:s') === '2026-03-31 09:00:00', 'monthly 31 restores to Mar 31 after Feb');
rt_check(routine_compute_next_due('monthly', '09:00', null, 1, rt_dt('2026-12-01 10:00:00'))->format('Y-m-d H:i:s') === '2027-01-01 09:00:00', 'monthly wraps across year boundary');

// Labels & due evaluation
rt_check(routine_schedule_label(['task_type' => 'routine', 'routine_freq' => 'daily', 'routine_time' => '09:00']) === '每天 09:00', 'daily label');
rt_check(routine_schedule_label(['task_type' => 'routine', 'routine_freq' => 'weekly', 'routine_time' => '09:00', 'routine_weekdays' => '1,2,3,4,5']) === '工作日 09:00', 'workdays label');
rt_check(routine_schedule_label(['task_type' => 'routine', 'routine_freq' => 'weekly', 'routine_time' => '10:00', 'routine_weekdays' => '2,4']) === '每周二、四 10:00', 'custom weekdays label');
rt_check(routine_schedule_label(['task_type' => 'routine', 'routine_freq' => 'monthly', 'routine_time' => '15:30', 'routine_month_day' => 15]) === '每月15日 15:30', 'monthly label');
rt_check(routine_schedule_label(['task_type' => 'routine', 'routine_freq' => 'none']) === '', 'none label empty');

$baseRoutine = ['task_type' => 'routine', 'archived' => 0, 'stage' => 'in_progress', 'routine_freq' => 'daily', 'routine_time' => '09:00', 'routine_next_due_at' => '2026-12-07 09:00:00', 'routine_snoozed_until' => null];
rt_check(!routine_is_due($baseRoutine, rt_dt('2026-12-07 08:59:59')), 'not due 1s before schedule');
rt_check(routine_is_due($baseRoutine, rt_dt('2026-12-07 09:00:00')), 'due at exact schedule time');
$snoozedRoutine = array_merge($baseRoutine, ['routine_snoozed_until' => '2026-12-07 12:00:00']);
rt_check(!routine_is_due($snoozedRoutine, rt_dt('2026-12-07 11:59:59')), 'not due during active snooze');
rt_check(routine_is_due($snoozedRoutine, rt_dt('2026-12-07 12:00:00')), 'due again when snooze expires');
rt_check(!routine_is_due(array_merge($baseRoutine, ['archived' => 1]), rt_dt('2026-12-07 10:00:00')), 'archived routine never due');
rt_check(!routine_is_due(array_merge($baseRoutine, ['stage' => 'completed']), rt_dt('2026-12-07 10:00:00')), 'completed routine never due');

// routine_prepare_fields validation & preservation
$nowUnit = rt_dt('2026-12-07 08:00:00');
$pCreate = routine_prepare_fields(['task_type' => 'routine', 'routine_freq' => 'daily', 'routine_time' => '09:00'], null, $nowUnit);
rt_check($pCreate['ok'] && $pCreate['fields']['routine_next_due_at'] === '2026-12-07 09:00:00', 'create routine computes next due');
$pNone = routine_prepare_fields(['task_type' => 'routine', 'routine_freq' => 'none'], null, $nowUnit);
rt_check($pNone['ok'] && $pNone['fields']['routine_next_due_at'] === null, 'create routine without cycle leaves due null');
rt_check(!routine_prepare_fields(['task_type' => 'routine', 'routine_freq' => 'daily', 'routine_time' => '25:00'], null, $nowUnit)['ok'], 'invalid time rejected');
rt_check(!routine_prepare_fields(['task_type' => 'routine', 'routine_freq' => 'weekly', 'routine_time' => '09:00', 'routine_weekdays' => ''], null, $nowUnit)['ok'], 'empty weekdays rejected');
rt_check(!routine_prepare_fields(['task_type' => 'routine', 'routine_freq' => 'monthly', 'routine_time' => '09:00', 'routine_month_day' => 32], null, $nowUnit)['ok'], 'invalid month day rejected');

$existing = array_merge($baseRoutine, ['routine_next_due_at' => '2026-12-06 09:00:00', 'routine_snoozed_until' => '2026-12-07 11:00:00']);
$pUnchanged = routine_prepare_fields(['name' => '改个名字'], $existing, $nowUnit);
rt_check($pUnchanged['ok'] && $pUnchanged['fields']['routine_next_due_at'] === '2026-12-06 09:00:00' && $pUnchanged['fields']['routine_snoozed_until'] === '2026-12-07 11:00:00', 'unrelated update preserves due and snooze');
$pResched = routine_prepare_fields(['routine_time' => '10:30'], $existing, $nowUnit);
rt_check($pResched['ok'] && $pResched['fields']['routine_next_due_at'] === '2026-12-07 10:30:00' && $pResched['fields']['routine_snoozed_until'] === null, 'schedule change recomputes next due and clears snooze');
$pReopen = routine_prepare_fields(['stage' => 'in_progress'], array_merge($existing, ['stage' => 'completed']), $nowUnit);
rt_check($pReopen['ok'] && $pReopen['fields']['routine_next_due_at'] === '2026-12-07 09:00:00' && $pReopen['fields']['routine_snoozed_until'] === null, 'reopening stale completed routine advances to future cycle');
$pToGeneral = routine_prepare_fields(['task_type' => 'general'], $existing, $nowUnit);
rt_check($pToGeneral['ok'] && $pToGeneral['fields']['routine_freq'] === 'none' && $pToGeneral['fields']['routine_next_due_at'] === null, 'switching away from routine clears routine columns');

if ($unitOnly) {
    echo "PASS: $checks routine unit checks\n";
    exit(0);
}

// ===== 2. Database integration checks (synthetic users, cleaned up) =====
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/external_read.php';

$db = get_db();
$users = [];
function rt_insert(string $table, array $data): int {
    global $db;
    $s = $db->prepare('INSERT INTO ' . $table . ' (' . implode(',', array_keys($data)) . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')');
    $s->execute(array_values($data));
    return (int)$db->lastInsertId();
}
function rt_row(string $table, int $id): array {
    global $db;
    $s = $db->prepare('SELECT * FROM ' . $table . ' WHERE id = ?');
    $s->execute([$id]);
    return $s->fetch();
}
function rt_http($c, string $path, string $method = 'GET', ?array $body = null): array {
    curl_setopt_array($c, [
        CURLOPT_URL => 'http://127.0.0.1:8080' . $path,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    $raw = curl_exec($c);
    if ($raw === false) throw new RuntimeException('HTTP transport failed: ' . curl_error($c));
    return ['status' => curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'body' => json_decode($raw, true)];
}

try {
    $password = bin2hex(random_bytes(24));
    $username = 'routine_test_' . bin2hex(random_bytes(8));
    $uid = rt_insert('users', ['username' => $username, 'password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
    $users[] = $uid;
    $other = rt_insert('users', ['username' => 'routine_other_' . bin2hex(random_bytes(8)), 'password_hash' => 'not-a-login']);
    $users[] = $other;

    $dailyId = rt_insert('tasks', [
        'user_id' => $uid, 'name' => '每日晨检', 'task_type' => 'routine', 'stage' => 'in_progress',
        'routine_freq' => 'daily', 'routine_time' => '09:00', 'routine_next_due_at' => '2026-12-07 09:00:00',
    ]);
    $noneId = rt_insert('tasks', [
        'user_id' => $uid, 'name' => '无周期常规', 'task_type' => 'routine', 'stage' => 'in_progress',
        'routine_freq' => 'none',
    ]);

    $revBefore = routine_revision($db, $uid, rt_dt('2026-12-07 08:59:00'));
    $revAt = routine_revision($db, $uid, rt_dt('2026-12-07 09:00:00'));
    rt_check($revBefore['due_count'] === 0 && $revAt['due_count'] === 1 && $revBefore['hash'] !== $revAt['hash'], 'revision flips when due time arrives');

    // Snooze validation & behavior
    rt_check(!routine_snooze_task($db, $uid, $dailyId, 0, 0, rt_dt('2026-12-07 09:10:00'))['ok'], '0h snooze rejected');
    rt_check(!routine_snooze_task($db, $other, $dailyId, 0, 2, rt_dt('2026-12-07 09:10:00'))['ok'], 'cross-user snooze rejected');
    rt_check(!routine_snooze_task($db, $uid, $noneId, 0, 2, rt_dt('2026-12-07 09:10:00'))['ok'], 'snooze on no-cycle routine rejected');

    $snz = routine_snooze_task($db, $uid, $dailyId, 1, 2, rt_dt('2026-12-07 09:10:00'));
    rt_check($snz['ok'] && $snz['snoozed_until'] === '2026-12-08 11:10:00', 'snooze 1d 2h computes exact target');
    rt_check(routine_revision($db, $uid, rt_dt('2026-12-08 11:09:59'))['due_count'] === 0, 'not due before snooze expires');
    rt_check(routine_revision($db, $uid, rt_dt('2026-12-08 11:10:00'))['due_count'] === 1, 'due again when snooze expires');

    // Ignore advances past overdue gap to next fixed cycle and clears snooze
    $ign = routine_ignore_task($db, $uid, $dailyId, rt_dt('2026-12-10 14:00:00'));
    rt_check($ign['ok'] && $ign['next_due_at'] === '2026-12-11 09:00:00', 'ignore advances across missed days to next fixed cycle');
    rt_check(rt_row('tasks', $dailyId)['routine_snoozed_until'] === null, 'ignore clears snooze');
    rt_check(routine_revision($db, $uid, rt_dt('2026-12-10 14:00:00'))['due_count'] === 0, 'due count decrements after ignore');

    // +1 worklog auto-clear & accidental untoggle restore
    rt_check(!routine_on_worklog_added($db, $uid, $dailyId, '2026-12-01', rt_dt('2026-12-11 09:30:00')), 'backfilling older date does not clear current reminder');
    rt_check(routine_on_worklog_added($db, $uid, $dailyId, '2026-12-11', rt_dt('2026-12-11 09:30:00')), '+1 on due date clears routine reminder');
    $afterLog = rt_row('tasks', $dailyId);
    rt_check($afterLog['routine_next_due_at'] === '2026-12-12 09:00:00' && $afterLog['routine_cleared_log_date'] === '2026-12-11', '+1 advances to next day and records undo anchor');
    rt_check(routine_on_worklog_removed($db, $uid, $dailyId, '2026-12-11', rt_dt('2026-12-11 09:31:00')), 'immediately untoggling +1 restores reminder');
    rt_check(rt_row('tasks', $dailyId)['routine_next_due_at'] === '2026-12-11 09:00:00', 'restored reminder points back to current occurrence');

    // Complete plan also clears routine reminder
    $planId = rt_insert('plans', ['task_id' => $dailyId, 'planned_date' => '2026-12-11', 'plan_time' => '09:00', 'plan_end_time' => '09:30']);
    $db->prepare('UPDATE tasks SET routine_next_due_at = ? WHERE id = ?')->execute(['2026-12-01 09:00:00', $dailyId]);
    $completedPlan = complete_plan($db, $uid, $planId);
    rt_check($completedPlan && (int)$completedPlan['is_completed'] === 1 && rt_row('tasks', $dailyId)['routine_next_due_at'] > date('Y-m-d H:i:s'), 'completing a plan on a due routine task clears its reminder');

    // External read projection
    $reader = new ExternalReader($db, $uid, ['work']);
    $ext = $reader->read(['refs' => ['task:' . $dailyId]])['items'][0];
    rt_check($ext['task_type'] === 'routine' && $ext['routine_freq'] === 'daily' && $ext['routine_time'] === '09:00', 'external API reads routine classification and schedule');

    if ($runHttp) {
        $c = curl_init();
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIEFILE => '']);
        try {
            rt_check(rt_http($c, '/api/auth/login', 'POST', ['username' => $username, 'password' => $password, 'remember' => false])['status'] === 200, 'HTTP login');
            $created = rt_http($c, '/api/tasks', 'POST', ['name' => 'HTTP常规任务', 'task_type' => 'routine', 'routine_freq' => 'weekly', 'routine_time' => '09:00', 'routine_weekdays' => [1, 3, 5]]);
            $apiTask = $created['body']['data'];
            rt_check($created['status'] === 200 && $apiTask['task_type'] === 'routine' && $apiTask['routine_weekdays'] === '1,3,5' && $apiTask['routine_schedule_label'] === '每周一、三、五 09:00', 'HTTP creates weekly routine task');
            $tid = (int)$apiTask['id'];
            $db->prepare('UPDATE tasks SET routine_next_due_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 300), $tid]);
            $dueFetch = rt_http($c, '/api/tasks/' . $tid)['body']['data'];
            rt_check($dueFetch['routine_is_due'] === true, 'HTTP GET reports routine_is_due=true when overdue');
            $snzHttp = rt_http($c, '/api/tasks/' . $tid . '/snooze', 'POST', ['days' => 0, 'hours' => 3]);
            rt_check($snzHttp['status'] === 200 && $snzHttp['body']['data']['routine_is_due'] === false && $snzHttp['body']['data']['routine_is_snoozed'] === true, 'HTTP snooze clears due state');
            $ignHttp = rt_http($c, '/api/tasks/' . $tid . '/ignore', 'POST', []);
            rt_check($ignHttp['status'] === 200 && $ignHttp['body']['data']['routine_is_due'] === false && $ignHttp['body']['data']['routine_is_snoozed'] === false, 'HTTP ignore advances to next cycle');
            $db->prepare('UPDATE tasks SET routine_next_due_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 300), $tid]);
            $wlOn = rt_http($c, '/api/worklogs', 'POST', ['task_id' => $tid, 'date' => date('Y-m-d')]);
            rt_check($wlOn['status'] === 200 && $wlOn['body']['data']['routine_cleared'] === true, 'HTTP +1 worklog clears due routine reminder');
            $wlOff = rt_http($c, '/api/worklogs', 'POST', ['task_id' => $tid, 'date' => date('Y-m-d')]);
            rt_check($wlOff['status'] === 200 && $wlOff['body']['data']['routine_restored'] === true, 'HTTP untoggle +1 restores routine reminder');
        } finally {
            curl_close($c);
        }
    }

    echo "PASS: $checks routine checks\n";
} finally {
    foreach ($users as $id) {
        $db->prepare('DELETE FROM attachments WHERE user_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    }
}
