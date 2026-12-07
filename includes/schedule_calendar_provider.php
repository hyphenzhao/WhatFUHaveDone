<?php
require_once __DIR__ . '/schedule.php';

/** Outlook can implement this contract without changing local scheduling or the sync queue. */
interface ScheduleCalendarProvider {
    public function upsert(array $event): void;
    public function remove(string $id): void;
}

final class ScheduleGoogleProvider implements ScheduleCalendarProvider {
    const SCOPE = 'https://www.googleapis.com/auth/calendar.app.created';

    public function __construct(private string $calendar, private Closure $request) {}

    public static function eventId(string $id): string {
        return 'a' . $id; // 128 bits of entropy, encoded in Google's allowed base32hex subset.
    }

    public static function payload(array $event): array {
        $start = schedule_start($event);
        $end = schedule_end($start, $event);
        $rule = schedule_rrule($event);
        $location = $event['location'] ?? null;
        $links = [];
        $htmlLink = static fn(string $url, string $label): string =>
            '<a href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . $label . '</a>';
        if ($event['meeting_url']) $links[] = $htmlLink($event['meeting_url'], '打开会议链接');
        $locationUrl = schedule_location_url($location);
        if ($locationUrl && $locationUrl !== $event['meeting_url']) $links[] = $htmlLink($locationUrl, '打开地点链接');
        return [
            'status' => 'confirmed',
            'summary' => $event['title'],
            'location' => $location ?? '',
            'description' => implode('<br>', $links),
            'start' => ['dateTime' => $start->format(DATE_ATOM), 'timeZone' => $event['timezone']],
            'end' => ['dateTime' => $end->format(DATE_ATOM), 'timeZone' => $event['timezone']],
            'recurrence' => $rule ? [$rule] : [],
            'reminders' => ['useDefault' => false, 'overrides' => array_map(
                static fn($minutes) => ['method' => 'popup', 'minutes' => $minutes], schedule_reminders($event)
            )],
        ];
    }

    private function eventPath(): string {
        return '/calendars/' . rawurlencode($this->calendar) . '/events';
    }

    public function upsert(array $event): void {
        $id = self::eventId($event['id']);
        $path = $this->eventPath();
        $body = self::payload($event);
        [$status] = ($this->request)('PUT', $path . '/' . $id, $body);
        if (in_array($status, [404, 410], true)) {
            [$status] = ($this->request)('POST', $path, ['id' => $id] + $body);
            if ($status === 409) [$status] = ($this->request)('PUT', $path . '/' . $id, $body);
        }
        if ($status < 200 || $status >= 300) throw new RuntimeException('Google 事件写入失败（HTTP ' . $status . '）。');
    }

    public function remove(string $id): void {
        [$status] = ($this->request)('DELETE', $this->eventPath() . '/' . self::eventId($id));
        if (($status < 200 || $status >= 300) && !in_array($status, [404, 410], true)) {
            throw new RuntimeException('Google 事件删除失败（HTTP ' . $status . '）。');
        }
    }
}
