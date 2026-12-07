<?php
/** Timed events, kept separate from date-only WorkLog plans. */
const SCHEDULE_PRIMARY = 'America/Los_Angeles';
const SCHEDULE_SECONDARY = 'Asia/Shanghai';
const SCHEDULE_DEFAULT_REMINDERS = [30, 5];

function schedule_utc(): DateTimeZone {
    static $utc;
    return $utc ??= new DateTimeZone('UTC');
}

function schedule_date(string $value): ?DateTimeImmutable {
    if (!preg_match('/^(20\d\d)-(\d\d)-(\d\d)$/D', $value, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    return new DateTimeImmutable($value, schedule_utc());
}

function schedule_zone(string $value): DateTimeZone {
    if (!in_array($value, [SCHEDULE_PRIMARY, SCHEDULE_SECONDARY], true)) {
        throw new InvalidArgumentException('请选择美国太平洋时间或北京时间。');
    }
    return new DateTimeZone($value);
}

/** A wall time has zero instants in a spring gap, and two in a fall overlap. */
function schedule_wall_instants(string $value, DateTimeZone $zone): array {
    if (!preg_match('/^(20\d\d-\d\d-\d\d)T([01]\d|2[0-3]):[0-5]\d$/D', $value, $m) || !schedule_date($m[1])) return [];
    $wall = (new DateTimeImmutable($value, schedule_utc()))->getTimestamp();
    $results = [];
    foreach ($zone->getTransitions($wall - 172800, $wall + 172800) as $period) {
        $instant = $wall - $period['offset'];
        $date = (new DateTimeImmutable('@' . $instant))->setTimezone($zone);
        if ($date->format('Y-m-d\TH:i') === $value) $results[$instant] = $date;
    }
    ksort($results);
    return array_values($results);
}

function schedule_text(array $input, string $key, string $default = ''): string {
    $value = $input[$key] ?? $default;
    if (!is_string($value)) throw new InvalidArgumentException('字段格式无效。');
    return trim($value);
}

function schedule_link(string $value): ?string {
    if ($value === '') return null;
    $parts = parse_url($value);
    if (strlen($value) > 2000 || preg_match('/[\x00-\x20\x7f\\\\]/', $value) || !$parts
        || !in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || !filter_var($value, FILTER_VALIDATE_URL)) {
        throw new InvalidArgumentException('会议链接必须为有效的 HTTP 或 HTTPS 地址。');
    }
    return $value;
}

function schedule_location_url(?string $location): ?string {
    return $location && preg_match('~^https?://~i', $location) ? $location : null;
}

function schedule_location(string $value): ?string {
    if ($value === '') return null;
    if (mb_strlen($value) > 2000 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
        throw new InvalidArgumentException('会议地点需为不超过 2000 字的单行地址或网址。');
    }
    if (preg_match('~^(?:[a-z][a-z0-9+.-]*://|https?:|javascript:|data:|vbscript:|file:)~i', $value)) {
        try { return schedule_link($value); }
        catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException('会议地点的网址必须是有效的 HTTP 或 HTTPS 链接。');
        }
    }
    return $value;
}

function schedule_validate(array $input): array {
    $title = schedule_text($input, 'title');
    if ($title === '' || mb_strlen($title) > 200 || preg_match('/[\x00-\x1f\x7f]/', $title)) {
        throw new InvalidArgumentException('请填写 1–200 字的单行标题。');
    }
    $kind = schedule_text($input, 'kind', 'meeting');
    $repeat = schedule_text($input, 'repeat_rule', 'none');
    if (!in_array($kind, ['meeting', 'todo'], true) || !in_array($repeat, ['none', 'daily', 'weekly', 'monthly'], true)) {
        throw new InvalidArgumentException('日程类型或重复频率无效。');
    }
    $zone = schedule_zone(schedule_text($input, 'timezone', SCHEDULE_PRIMARY));
    $local = schedule_text($input, 'starts_local');
    $instants = schedule_wall_instants($local, $zone);
    if (!$instants) throw new InvalidArgumentException('开始日期或时间无效；夏令时开始时跳过的时间不能保存。');
    $fold = filter_var($input['fold'] ?? 0, FILTER_VALIDATE_INT);
    if ($fold !== 0 && ($fold !== 1 || count($instants) !== 2)) throw new InvalidArgumentException('请重新选择夏令时切换时间。');
    if ($fold === 1 && $repeat !== 'none') throw new InvalidArgumentException('跨夏令时的重复日程请选第一次出现的时间，或改为单次日程。');
    $start = $instants[$fold]->setTimezone(schedule_utc());
    $duration = filter_var($input['duration_minutes'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1440]]);
    if ($duration === false) throw new InvalidArgumentException('持续时间需为 1–1440 分钟。');
    $minutes = $input['reminders'] ?? SCHEDULE_DEFAULT_REMINDERS;
    if (!is_array($minutes) || count($minutes) > 5) throw new InvalidArgumentException('最多可设置 5 个提醒。');
    $reminders = [];
    foreach ($minutes as $minute) {
        $minute = filter_var($minute, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 40320]]);
        if ($minute === false) throw new InvalidArgumentException('提醒须为 0–40320 分钟。');
        $reminders[] = $minute;
    }
    $reminders = array_values(array_unique($reminders));
    rsort($reminders, SORT_NUMERIC);
    $repeatUntil = null;
    if ($repeat !== 'none') {
        $limit = schedule_text($input, 'repeat_until');
        $first = substr($local, 0, 10);
        if (!schedule_date($limit) || $limit < $first || $limit > schedule_date($first)->modify('+5 years')->format('Y-m-d')) {
            throw new InvalidArgumentException('重复结束日须在开始日期之后（含当天），最长 5 年。');
        }
        $repeatUntil = $limit;
    }
    return [
        'title' => $title, 'kind' => $kind, 'timezone' => $zone->getName(), 'starts_at' => $start->format('Y-m-d H:i:s'),
        'duration_minutes' => $duration, 'reminders' => json_encode($reminders), 'meeting_url' => schedule_link(schedule_text($input, 'meeting_url')),
        'location' => schedule_location(schedule_text($input, 'location')),
        'repeat_rule' => $repeat, 'repeat_until' => $repeatUntil,
    ];
}

function schedule_start(array $event): DateTimeImmutable {
    return (new DateTimeImmutable($event['starts_at'], schedule_utc()))->setTimezone(schedule_zone($event['timezone']));
}

function schedule_end(DateTimeImmutable $start, array $event): DateTimeImmutable {
    return $start->setTimezone(schedule_utc())->modify('+' . (int)$event['duration_minutes'] . ' minutes')->setTimezone($start->getTimezone());
}

function schedule_reminders(array $event): array {
    return json_decode($event['reminders'], true, 512, JSON_THROW_ON_ERROR);
}

function schedule_rrule(array $event): ?string {
    if ($event['repeat_rule'] === 'none') return null;
    $until = (new DateTimeImmutable($event['repeat_until'] . ' 23:59:59', schedule_zone($event['timezone'])))->setTimezone(schedule_utc());
    return 'RRULE:FREQ=' . strtoupper($event['repeat_rule']) . ';UNTIL=' . $until->format('Ymd\THis\Z');
}

function schedule_range(string $view, string $anchor): array {
    $date = schedule_date($anchor);
    if (!$date || !in_array($view, ['today', 'week', 'month'], true)) throw new InvalidArgumentException('视图或日期无效。');
    $first = $view === 'month' ? $date->modify('first day of this month') : $date;
    $last = match ($view) {
        'month' => $first->modify('+1 month'),
        'week' => $first->modify('+7 days'),
        default => $first->modify('+1 day'),
    };
    $zone = schedule_zone(SCHEDULE_PRIMARY);
    return [new DateTimeImmutable($first->format('Y-m-d'), $zone), new DateTimeImmutable($last->format('Y-m-d'), $zone)];
}

/** Match the home calendar's 42 cells, including adjacent-month days. */
function schedule_calendar_range(string $month, DateTimeZone $zone): array {
    $date = schedule_date($month . '-01');
    if (!$date) throw new InvalidArgumentException('月份无效。');
    $from = $date->modify('-' . $date->format('w') . ' days');
    return [
        new DateTimeImmutable($from->format('Y-m-d'), $zone),
        new DateTimeImmutable($from->modify('+42 days')->format('Y-m-d'), $zone),
    ];
}

function schedule_occurrences(array $event, DateTimeImmutable $from, DateTimeImmutable $to): array {
    $start = schedule_start($event);
    $end = schedule_end($start, $event);
    if ($event['repeat_rule'] === 'none') return $start < $to && $end > $from ? [[$start, $end]] : [];

    $zone = $start->getTimezone();
    $firstDay = $start->format('Y-m-d');
    $threshold = $from->setTimezone(schedule_utc())->modify('-24 hours')->setTimezone($zone)->format('Y-m-d');
    $lastDay = min($event['repeat_until'], $to->setTimezone($zone)->format('Y-m-d'));
    $day = new DateTimeImmutable(max($threshold, $firstDay), schedule_utc());
    $occurrences = [];
    for (; ($key = $day->format('Y-m-d')) <= $lastDay; $day = $day->modify('+1 day')) {
        if ($event['repeat_rule'] === 'weekly' && $day->format('N') !== $start->format('N')) continue;
        if ($event['repeat_rule'] === 'monthly' && $day->format('j') !== $start->format('j')) continue;
        $instance = $key === $firstDay ? $start : (schedule_wall_instants($key . 'T' . $start->format('H:i'), $zone)[0] ?? null);
        if (!$instance || $instance >= $to) continue;
        $finish = schedule_end($instance, $event);
        if ($finish > $from) $occurrences[] = [$instance, $finish];
    }
    return $occurrences;
}

function schedule_serialize(array $row): array {
    $start = schedule_start($row);
    $local = $start->format('Y-m-d\TH:i');
    $instants = schedule_wall_instants($local, $start->getTimezone());
    return [
        'id' => $row['id'], 'revision' => (int)$row['revision'], 'title' => $row['title'], 'kind' => $row['kind'],
        'starts_local' => $local, 'timezone' => $row['timezone'],
        'start' => $start->setTimezone(schedule_utc())->format(DATE_ATOM),
        'fold' => count($instants) === 2 && $instants[1]->getTimestamp() === $start->getTimestamp() ? 1 : 0,
        'duration_minutes' => (int)$row['duration_minutes'], 'meeting_url' => $row['meeting_url'], 'location' => $row['location'] ?? null,
        'repeat_rule' => $row['repeat_rule'], 'repeat_until' => $row['repeat_until'], 'reminders' => schedule_reminders($row),
    ];
}

/** Restrict cross-site mutations without involving the legacy routes. */
function schedule_same_origin(): bool {
    if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') return false;
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') return true; // same-origin clients and CLI
    $parts = parse_url($origin);
    if (!$parts || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || !isset($parts['host'])) return false;
    $authority = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    return strcasecmp($_SERVER['HTTP_HOST'] ?? '', $authority) === 0 && !isset($parts['path']) && !isset($parts['user'])
        && !isset($parts['query']) && !isset($parts['fragment']);
}
