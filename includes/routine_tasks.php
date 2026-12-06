<?php
/**
 * Routine task recurrence, due calculation, snooze/ignore, and +1 worklog sync.
 */

require_once __DIR__ . '/../config.php';

function routine_tz(): DateTimeZone {
    static $tz = null;
    if ($tz === null) $tz = new DateTimeZone(TIMEZONE);
    return $tz;
}

function routine_now(?DateTimeImmutable $now = null): DateTimeImmutable {
    $tz = routine_tz();
    return ($now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
}

function routine_parse_dt(?string $value): ?DateTimeImmutable {
    if ($value === null) return null;
    $value = trim($value);
    if ($value === '') return null;
    $tz = routine_tz();
    $fmt = strlen($value) === 16 ? '!Y-m-d H:i' : '!Y-m-d H:i:s';
    $dt = DateTimeImmutable::createFromFormat($fmt, $value, $tz);
    if (!$dt) return null;
    $check = strlen($value) === 16 ? $dt->format('Y-m-d H:i') : $dt->format('Y-m-d H:i:s');
    return $check === $value ? $dt : null;
}

function routine_valid_freq(string $freq): bool {
    return in_array($freq, ['none', 'daily', 'weekly', 'monthly'], true);
}

function routine_valid_time(string $time): bool {
    return (bool)preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time);
}

/** Normalize weekdays input (array or CSV of ISO 1..7) into sorted CSV like "1,3,5". */
function routine_normalize_weekdays($raw): ?string {
    if ($raw === null) return null;
    if (is_string($raw)) {
        $raw = trim($raw);
        if ($raw === '') return null;
        $parts = explode(',', $raw);
    } elseif (is_array($raw)) {
        $parts = $raw;
    } else {
        return null;
    }
    $days = [];
    foreach ($parts as $item) {
        if (is_bool($item) || (!is_int($item) && !is_string($item))) return null;
        $s = trim((string)$item);
        if ($s === '' || filter_var($s, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 7]]) === false) {
            return null;
        }
        $days[(int)$s] = true;
    }
    if (!$days) return null;
    $sorted = array_keys($days);
    sort($sorted, SORT_NUMERIC);
    return implode(',', $sorted);
}

/**
 * Compute the earliest scheduled occurrence strictly after $after.
 * Monthly days 29-31 clamp to the last day of shorter months (e.g. Feb 28/29).
 */
function routine_compute_next_due(
    string $freq,
    ?string $time,
    ?string $weekdays,
    ?int $monthDay,
    DateTimeImmutable $after
): ?DateTimeImmutable {
    if ($freq === 'none' || !routine_valid_freq($freq)) return null;
    if ($time === null || !routine_valid_time($time)) return null;
    $after = routine_now($after);
    [$hour, $minute] = array_map('intval', explode(':', $time));

    if ($freq === 'daily') {
        $candidate = $after->setTime($hour, $minute, 0);
        if ($candidate <= $after) $candidate = $candidate->modify('+1 day');
        return $candidate;
    }

    if ($freq === 'weekly') {
        $norm = routine_normalize_weekdays($weekdays);
        if ($norm === null) return null;
        $allowed = array_flip(array_map('intval', explode(',', $norm)));
        $baseDay = $after->setTime(0, 0, 0);
        for ($offset = 0; $offset <= 7; $offset++) {
            $day = $offset === 0 ? $baseDay : $baseDay->modify("+{$offset} days");
            $isoDow = (int)$day->format('N');
            if (!isset($allowed[$isoDow])) continue;
            $candidate = $day->setTime($hour, $minute, 0);
            if ($candidate > $after) return $candidate;
        }
        return null;
    }

    if ($freq === 'monthly') {
        if ($monthDay === null || $monthDay < 1 || $monthDay > 31) return null;
        $year = (int)$after->format('Y');
        $month = (int)$after->format('n');
        $tz = routine_tz();
        for ($i = 0; $i < 3; $i++) {
            $first = (new DateTimeImmutable('now', $tz))->setDate($year, $month, 1)->setTime(0, 0, 0);
            $daysInMonth = (int)$first->format('t');
            $day = min($monthDay, $daysInMonth);
            $candidate = $first->setDate($year, $month, $day)->setTime($hour, $minute, 0);
            if ($candidate > $after) return $candidate;
            $month++;
            if ($month > 12) { $month = 1; $year++; }
        }
        return null;
    }

    return null;
}

function routine_schedule_label(array $task): string {
    if (($task['task_type'] ?? 'general') !== 'routine') return '';
    $freq = (string)($task['routine_freq'] ?? 'none');
    $time = trim((string)($task['routine_time'] ?? ''));
    if ($freq === 'none' || $time === '') return '';
    if ($freq === 'daily') return '每天 ' . $time;
    if ($freq === 'weekly') {
        $norm = routine_normalize_weekdays($task['routine_weekdays'] ?? null);
        if ($norm === null) return '';
        if ($norm === '1,2,3,4,5') return '工作日 ' . $time;
        if ($norm === '6,7') return '周末 ' . $time;
        if ($norm === '1,2,3,4,5,6,7') return '每天 ' . $time;
        $names = [1 => '一', 2 => '二', 3 => '三', 4 => '四', 5 => '五', 6 => '六', 7 => '日'];
        $labels = array_map(fn($d) => $names[(int)$d], explode(',', $norm));
        return '每周' . implode('、', $labels) . ' ' . $time;
    }
    if ($freq === 'monthly') {
        $day = (int)($task['routine_month_day'] ?? 0);
        if ($day < 1 || $day > 31) return '';
        return "每月{$day}日 {$time}";
    }
    return '';
}

function routine_effective_due_at(array $task): ?DateTimeImmutable {
    if (($task['task_type'] ?? 'general') !== 'routine') return null;
    if (($task['routine_freq'] ?? 'none') === 'none') return null;
    $next = routine_parse_dt($task['routine_next_due_at'] ?? null);
    if (!$next) return null;
    $snooze = routine_parse_dt($task['routine_snoozed_until'] ?? null);
    return ($snooze && $snooze > $next) ? $snooze : $next;
}

function routine_is_due(array $task, ?DateTimeImmutable $now = null): bool {
    if (($task['task_type'] ?? 'general') !== 'routine') return false;
    if ((int)($task['archived'] ?? 0) !== 0) return false;
    if (($task['stage'] ?? '') !== 'in_progress') return false;
    if (($task['routine_freq'] ?? 'none') === 'none') return false;
    $eff = routine_effective_due_at($task);
    if (!$eff) return false;
    return $eff <= routine_now($now);
}

function routine_enrich_task(array &$task, ?DateTimeImmutable $now = null): void {
    $now = routine_now($now);
    $task['routine_freq'] = (string)($task['routine_freq'] ?? 'none');
    $task['routine_month_day'] = isset($task['routine_month_day']) && $task['routine_month_day'] !== null
        ? (int)$task['routine_month_day'] : null;
    $eff = routine_effective_due_at($task);
    $snooze = routine_parse_dt($task['routine_snoozed_until'] ?? null);
    $activeRoutine = ($task['task_type'] ?? 'general') === 'routine'
        && (int)($task['archived'] ?? 0) === 0
        && ($task['stage'] ?? '') === 'in_progress'
        && $task['routine_freq'] !== 'none';
    $task['routine_effective_due_at'] = $eff ? $eff->format('Y-m-d H:i:s') : null;
    $task['routine_is_due'] = $activeRoutine && $eff !== null && $eff <= $now;
    $task['routine_is_snoozed'] = $activeRoutine && $snooze !== null && $snooze > $now;
    $task['routine_schedule_label'] = routine_schedule_label($task);
    $task['routine_server_now'] = $now->format('Y-m-d H:i:s');
}

function routine_cleared_columns(): array {
    return [
        'routine_freq' => 'none',
        'routine_time' => null,
        'routine_weekdays' => null,
        'routine_month_day' => null,
        'routine_next_due_at' => null,
        'routine_snoozed_until' => null,
        'routine_cleared_log_date' => null,
        'routine_cleared_prev_due' => null,
    ];
}

/**
 * Validate and prepare routine columns for task create ($existing === null) or update.
 * Preserves next_due_at/snooze when unrelated fields are updated; recomputes on schedule
 * changes or when reopening a completed/archived routine task whose next due is in the past.
 */
function routine_prepare_fields(array $input, ?array $existing = null, ?DateTimeImmutable $now = null): array {
    $now = routine_now($now);
    $newType = array_key_exists('task_type', $input)
        ? (string)$input['task_type']
        : (string)($existing['task_type'] ?? 'general');
    $oldType = $existing !== null ? (string)($existing['task_type'] ?? 'general') : null;

    if ($newType !== 'routine') {
        return ['ok' => true, 'fields' => routine_cleared_columns(), 'error' => null];
    }

    $freq = array_key_exists('routine_freq', $input)
        ? trim((string)($input['routine_freq'] ?? ''))
        : (string)($existing['routine_freq'] ?? 'none');
    if ($freq === '') $freq = 'none';
    if (!routine_valid_freq($freq)) {
        return ['ok' => false, 'fields' => [], 'error' => '常规任务周期类型无效'];
    }
    if ($freq === 'none') {
        return ['ok' => true, 'fields' => routine_cleared_columns(), 'error' => null];
    }

    $time = array_key_exists('routine_time', $input)
        ? trim((string)($input['routine_time'] ?? ''))
        : trim((string)($existing['routine_time'] ?? ''));
    if (!routine_valid_time($time)) {
        return ['ok' => false, 'fields' => [], 'error' => '请填写有效的提醒时间（HH:MM）'];
    }

    $weekdays = null;
    $monthDay = null;
    if ($freq === 'weekly') {
        $rawWd = array_key_exists('routine_weekdays', $input)
            ? $input['routine_weekdays']
            : ($existing['routine_weekdays'] ?? null);
        $weekdays = routine_normalize_weekdays($rawWd);
        if ($weekdays === null) {
            return ['ok' => false, 'fields' => [], 'error' => '每周提醒请至少选择一个星期'];
        }
    } elseif ($freq === 'monthly') {
        $rawMd = array_key_exists('routine_month_day', $input)
            ? $input['routine_month_day']
            : ($existing['routine_month_day'] ?? null);
        if (is_bool($rawMd) || $rawMd === null || $rawMd === ''
            || filter_var((string)$rawMd, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 31]]) === false) {
            return ['ok' => false, 'fields' => [], 'error' => '每月提醒日期需在 1 到 31 之间'];
        }
        $monthDay = (int)$rawMd;
    }

    $oldFreq = $existing !== null ? (string)($existing['routine_freq'] ?? 'none') : null;
    $oldTime = $existing !== null ? ($existing['routine_time'] ?? null) : null;
    $oldWd = $existing !== null ? ($existing['routine_weekdays'] ?? null) : null;
    $oldMd = ($existing !== null && isset($existing['routine_month_day']) && $existing['routine_month_day'] !== null)
        ? (int)$existing['routine_month_day'] : null;

    $scheduleChanged = $existing === null
        || $oldType !== 'routine'
        || $oldFreq !== $freq
        || $oldTime !== $time
        || $oldWd !== $weekdays
        || $oldMd !== $monthDay;

    $oldStage = $existing !== null ? (string)($existing['stage'] ?? 'in_progress') : null;
    $newStage = array_key_exists('stage', $input) ? (string)$input['stage'] : (string)($existing['stage'] ?? 'in_progress');
    $oldArchived = $existing !== null ? (int)($existing['archived'] ?? 0) : null;
    $newArchived = array_key_exists('archived', $input) ? (int)$input['archived'] : (int)($existing['archived'] ?? 0);
    $reopened = $existing !== null
        && (($oldStage !== 'in_progress' && $newStage === 'in_progress')
            || ($oldArchived === 1 && $newArchived === 0));

    $nextDueStr = $existing['routine_next_due_at'] ?? null;
    $snoozedStr = $existing['routine_snoozed_until'] ?? null;
    $clearedDate = $existing['routine_cleared_log_date'] ?? null;
    $clearedPrev = $existing['routine_cleared_prev_due'] ?? null;

    $curNext = routine_parse_dt($nextDueStr);
    if ($scheduleChanged || $curNext === null || ($reopened && $curNext <= $now)) {
        $nextDt = routine_compute_next_due($freq, $time, $weekdays, $monthDay, $now);
        $nextDueStr = $nextDt ? $nextDt->format('Y-m-d H:i:s') : null;
        $snoozedStr = null;
        $clearedDate = null;
        $clearedPrev = null;
    }

    return [
        'ok' => true,
        'fields' => [
            'routine_freq' => $freq,
            'routine_time' => $time,
            'routine_weekdays' => $weekdays,
            'routine_month_day' => $monthDay,
            'routine_next_due_at' => $nextDueStr,
            'routine_snoozed_until' => $snoozedStr,
            'routine_cleared_log_date' => $clearedDate,
            'routine_cleared_prev_due' => $clearedPrev,
        ],
        'error' => null,
    ];
}

/** Postpone the current routine occurrence by $days days and $hours hours from $now. */
function routine_snooze_task(PDO $db, int $uid, int $taskId, int $days, int $hours, ?DateTimeImmutable $now = null): array {
    if ($days < 0 || $hours < 0) return ['ok' => false, 'status' => 400, 'error' => '延期天数和小时数不能为负数'];
    $totalHours = $days * 24 + $hours;
    if ($totalHours < 1) return ['ok' => false, 'status' => 400, 'error' => '请至少延期 1 小时'];
    if ($totalHours > 365 * 24) return ['ok' => false, 'status' => 400, 'error' => '单次延期不能超过 365 天'];

    $now = routine_now($now);
    $db->beginTransaction();
    try {
        $st = $db->prepare('SELECT * FROM tasks WHERE id = ? AND user_id = ? FOR UPDATE');
        $st->execute([$taskId, $uid]);
        $task = $st->fetch();
        if (!$task) { $db->rollBack(); return ['ok' => false, 'status' => 404, 'error' => '任务不存在']; }
        if ($task['task_type'] !== 'routine' || (int)$task['archived'] !== 0 || $task['stage'] !== 'in_progress' || $task['routine_freq'] === 'none') {
            $db->rollBack();
            return ['ok' => false, 'status' => 400, 'error' => '该任务未启用常规周期提醒'];
        }
        $snoozedUntil = $now->modify("+{$totalHours} hours");
        $nextDueStr = $task['routine_next_due_at'];
        if (!$nextDueStr) {
            $nextDt = routine_compute_next_due(
                $task['routine_freq'],
                $task['routine_time'],
                $task['routine_weekdays'],
                $task['routine_month_day'] !== null ? (int)$task['routine_month_day'] : null,
                $now
            );
            $nextDueStr = $nextDt ? $nextDt->format('Y-m-d H:i:s') : $now->format('Y-m-d H:i:s');
        }
        $db->prepare('UPDATE tasks SET routine_next_due_at = ?, routine_snoozed_until = ?, routine_cleared_log_date = NULL, routine_cleared_prev_due = NULL WHERE id = ? AND user_id = ?')
            ->execute([$nextDueStr, $snoozedUntil->format('Y-m-d H:i:s'), $taskId, $uid]);
        $db->commit();
        return ['ok' => true, 'snoozed_until' => $snoozedUntil->format('Y-m-d H:i:s')];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Ignore the current routine occurrence and advance to the next scheduled cycle. */
function routine_ignore_task(PDO $db, int $uid, int $taskId, ?DateTimeImmutable $now = null): array {
    $now = routine_now($now);
    $db->beginTransaction();
    try {
        $st = $db->prepare('SELECT * FROM tasks WHERE id = ? AND user_id = ? FOR UPDATE');
        $st->execute([$taskId, $uid]);
        $task = $st->fetch();
        if (!$task) { $db->rollBack(); return ['ok' => false, 'status' => 404, 'error' => '任务不存在']; }
        if ($task['task_type'] !== 'routine' || (int)$task['archived'] !== 0 || $task['stage'] !== 'in_progress' || $task['routine_freq'] === 'none') {
            $db->rollBack();
            return ['ok' => false, 'status' => 400, 'error' => '该任务未启用常规周期提醒'];
        }
        $curNext = routine_parse_dt($task['routine_next_due_at'] ?? null);
        $anchor = ($curNext && $curNext > $now) ? $curNext : $now;
        $nextDt = routine_compute_next_due(
            $task['routine_freq'],
            $task['routine_time'],
            $task['routine_weekdays'],
            $task['routine_month_day'] !== null ? (int)$task['routine_month_day'] : null,
            $anchor
        );
        $nextDueStr = $nextDt ? $nextDt->format('Y-m-d H:i:s') : null;
        $db->prepare('UPDATE tasks SET routine_next_due_at = ?, routine_snoozed_until = NULL, routine_cleared_log_date = NULL, routine_cleared_prev_due = NULL WHERE id = ? AND user_id = ?')
            ->execute([$nextDueStr, $taskId, $uid]);
        $db->commit();
        return ['ok' => true, 'next_due_at' => $nextDueStr];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Clear a due (or snoozed-from-due) routine occurrence when a qualifying +1 worklog is added. Caller holds lock on task row. */
function routine_on_worklog_added_locked(PDO $db, array $task, string $logDate, ?DateTimeImmutable $now = null): bool {
    if (($task['task_type'] ?? 'general') !== 'routine') return false;
    if ((int)($task['archived'] ?? 0) !== 0 || ($task['stage'] ?? '') !== 'in_progress') return false;
    if (($task['routine_freq'] ?? 'none') === 'none') return false;

    $now = routine_now($now);
    $curNext = routine_parse_dt($task['routine_next_due_at'] ?? null);
    if (!$curNext || $curNext > $now) return false;
    if ($logDate < $curNext->format('Y-m-d')) return false;

    $nextDt = routine_compute_next_due(
        $task['routine_freq'],
        $task['routine_time'],
        $task['routine_weekdays'],
        $task['routine_month_day'] !== null ? (int)$task['routine_month_day'] : null,
        $now
    );
    $db->prepare('UPDATE tasks SET routine_next_due_at = ?, routine_snoozed_until = NULL, routine_cleared_log_date = ?, routine_cleared_prev_due = ? WHERE id = ?')
        ->execute([$nextDt ? $nextDt->format('Y-m-d H:i:s') : null, $logDate, $curNext->format('Y-m-d H:i:s'), (int)$task['id']]);
    return true;
}

function routine_on_worklog_added(PDO $db, int $uid, int $taskId, string $logDate, ?DateTimeImmutable $now = null): bool {
    $st = $db->prepare('SELECT * FROM tasks WHERE id = ? AND user_id = ?');
    $st->execute([$taskId, $uid]);
    $task = $st->fetch();
    if (!$task) return false;
    return routine_on_worklog_added_locked($db, $task, $logDate, $now);
}

/** Restore the cleared routine reminder if the user immediately untoggles the same +1 worklog before the next cycle fires. */
function routine_on_worklog_removed(PDO $db, int $uid, int $taskId, string $logDate, ?DateTimeImmutable $now = null): bool {
    $st = $db->prepare('SELECT * FROM tasks WHERE id = ? AND user_id = ?');
    $st->execute([$taskId, $uid]);
    $task = $st->fetch();
    if (!$task || ($task['task_type'] ?? 'general') !== 'routine') return false;
    if ((int)($task['archived'] ?? 0) !== 0 || ($task['stage'] ?? '') !== 'in_progress') return false;
    if (($task['routine_freq'] ?? 'none') === 'none') return false;
    if (($task['routine_cleared_log_date'] ?? null) !== $logDate) return false;

    $prevDue = routine_parse_dt($task['routine_cleared_prev_due'] ?? null);
    if (!$prevDue) return false;
    $now = routine_now($now);
    $curNext = routine_parse_dt($task['routine_next_due_at'] ?? null);
    if ($curNext !== null && $curNext <= $now) return false;

    $db->prepare('UPDATE tasks SET routine_next_due_at = ?, routine_snoozed_until = NULL, routine_cleared_log_date = NULL, routine_cleared_prev_due = NULL WHERE id = ? AND user_id = ?')
        ->execute([$prevDue->format('Y-m-d H:i:s'), $taskId, $uid]);
    return true;
}

/** Snapshot of active routine due state for periodic UI polling. */
function routine_revision(PDO $db, int $uid, ?DateTimeImmutable $now = null): array {
    $now = routine_now($now);
    $st = $db->prepare("SELECT id, task_type, archived, stage, routine_freq, routine_next_due_at, routine_snoozed_until, updated_at
        FROM tasks WHERE user_id = ? AND task_type = 'routine' AND archived = 0 AND stage = 'in_progress' AND routine_freq <> 'none'
        ORDER BY id");
    $st->execute([$uid]);
    $dueIds = [];
    $sig = [];
    foreach ($st->fetchAll() as $row) {
        $due = routine_is_due($row, $now);
        if ($due) $dueIds[] = (int)$row['id'];
        $sig[] = [(int)$row['id'], $due ? 1 : 0, $row['routine_next_due_at'], $row['routine_snoozed_until']];
    }
    return [
        'due_count' => count($dueIds),
        'due_ids' => $dueIds,
        'hash' => hash('sha256', json_encode($sig)),
    ];
}
