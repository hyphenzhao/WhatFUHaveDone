<?php
require_once __DIR__ . '/schedule.php';

function schedule_ics_text(string $value): string {
    return str_replace(["\\", "\r\n", "\n", "\r", ";", ","], ["\\\\", "\\n", "\\n", "\\n", "\\;", "\\,"], $value);
}

function schedule_ics_offset(int $offset): string {
    $absolute = abs($offset);
    return sprintf('%s%02d%02d', $offset < 0 ? '-' : '+', intdiv($absolute, 3600), intdiv($absolute % 3600, 60));
}

function schedule_ics_timezone(string $id, int $firstYear, int $lastYear): array {
    $zone = schedule_zone($id);
    $from = new DateTimeImmutable(($firstYear - 1) . '-01-01', schedule_utc());
    $to = new DateTimeImmutable(($lastYear + 2) . '-01-01', schedule_utc());
    $lines = ['BEGIN:VTIMEZONE', 'TZID:' . $id];
    $previousOffset = null;
    foreach ($zone->getTransitions($from->getTimestamp(), $to->getTimestamp()) as $transition) {
        $offset = $transition['offset'];
        $previousOffset ??= $offset;
        $kind = $transition['isdst'] ? 'DAYLIGHT' : 'STANDARD';
        array_push($lines, 'BEGIN:' . $kind, 'DTSTART:' . gmdate('Ymd\THis', $transition['ts'] + $previousOffset),
            'TZOFFSETFROM:' . schedule_ics_offset($previousOffset), 'TZOFFSETTO:' . schedule_ics_offset($offset),
            'TZNAME:' . schedule_ics_text($transition['abbr']), 'END:' . $kind);
        $previousOffset = $offset;
    }
    $lines[] = 'END:VTIMEZONE';
    return $lines;
}

function schedule_ics(array $events): string {
    $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//WorkLog//Smart Schedule//ZH', 'CALSCALE:GREGORIAN'];
    $zones = [];
    foreach ($events as $event) {
        if (!$event['repeat_until']) continue;
        $id = $event['timezone'];
        $first = (int)schedule_start($event)->format('Y');
        $last = (int)substr($event['repeat_until'], 0, 4);
        $zones[$id] = [min($zones[$id][0] ?? $first, $first), max($zones[$id][1] ?? $last, $last)];
    }
    foreach ($zones as $id => [$first, $last]) array_push($lines, ...schedule_ics_timezone($id, $first, $last));
    foreach ($events as $event) {
        $start = schedule_start($event);
        $rule = schedule_rrule($event);
        $stamp = new DateTimeImmutable($event['updated_at'], schedule_utc());
        array_push($lines, 'BEGIN:VEVENT', 'UID:' . $event['id'] . '@worklog.local', 'DTSTAMP:' . $stamp->format('Ymd\THis\Z'),
            'SEQUENCE:' . ((int)$event['revision'] - 1),
            'SUMMARY:' . schedule_ics_text($event['title']), 'CATEGORIES:' . strtoupper($event['kind']),
            $rule ? 'DTSTART;TZID=' . $event['timezone'] . ':' . $start->format('Ymd\THis')
                : 'DTSTART:' . $start->setTimezone(schedule_utc())->format('Ymd\THis\Z'),
            'DURATION:PT' . (int)$event['duration_minutes'] . 'M');
        if ($rule) $lines[] = $rule;
        $location = $event['location'] ?? null;
        if ($location) $lines[] = 'LOCATION:' . schedule_ics_text($location);
        $links = array_unique(array_filter([$event['meeting_url'], schedule_location_url($location)]));
        if ($links) {
            $lines[] = 'URL:' . reset($links);
            $lines[] = 'DESCRIPTION:' . schedule_ics_text(implode("\n", $links));
        }
        foreach (schedule_reminders($event) as $minute) {
            array_push($lines, 'BEGIN:VALARM', 'ACTION:DISPLAY', 'TRIGGER:' . ($minute > 0 ? '-' : '') . 'PT' . $minute . 'M',
                'DESCRIPTION:' . schedule_ics_text($event['title']), 'END:VALARM');
        }
        $lines[] = 'END:VEVENT';
    }
    $lines[] = 'END:VCALENDAR';
    // RFC 5545 folding is by octets, without splitting UTF-8 characters.
    $folded = [];
    foreach ($lines as $line) {
        while (strlen($line) > 75) {
            $part = mb_strcut($line, 0, 75, 'UTF-8');
            $folded[] = $part;
            $line = ' ' . substr($line, strlen($part));
        }
        $folded[] = $line;
    }
    return implode("\r\n", $folded) . "\r\n";
}
