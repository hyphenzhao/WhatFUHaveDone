<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../includes/schedule_parse.php';
require_once __DIR__ . '/../includes/schedule_ics.php';
require_once __DIR__ . '/../includes/schedule_calendar.php';

function expect(mixed $actual, mixed $expected, string $name): void {
    if ($actual !== $expected) throw new RuntimeException($name . ': ' . json_encode(compact('expected', 'actual'), JSON_UNESCAPED_UNICODE));
}

function fixture(array $changes = []): array {
    return schedule_validate($changes + [
        'title' => '组会，纪要;下周', 'kind' => 'meeting',
        'starts_local' => '2026-11-01T01:30', 'timezone' => SCHEDULE_PRIMARY,
        'duration_minutes' => 60, 'meeting_url' => 'https://example.test/meet?a=2&b=4', 'location' => '示例会议室, 2 楼',
    ]) + ['id' => 'a12e4344027ae459de00040ab879cc52', 'revision' => 1, 'updated_at' => '2026-12-01 20:00:00', 'deleted' => 0];
}

$now = new DateTimeImmutable('2026-12-01 20:00:00 UTC');
$draft = schedule_parse('周五北京时间10点国内项目组会，1小时，提前15分钟提醒', $now);
expect($draft['title'], '国内项目组会', 'quick title');
expect($draft['starts_local'], '2026-12-04T10:00', 'quick date based on Beijing');
expect($draft['duration_minutes'], 60, 'quick duration');
expect($draft['reminders'], [15], 'explicit reminder replaces defaults');
expect(schedule_start(schedule_validate($draft))->setTimezone(schedule_zone(SCHEDULE_PRIMARY))->format(DATE_ATOM),
    '2026-12-03T18:00:00-08:00', 'Beijing Friday is Thursday in California');

$wechatNotice = "项目进展会 北京时间周四上午11点会议主题：某团队 预定的会议\n"
    . "会议时间：12月3日 周四 11:00 - 12:00\n发起人：主办方\n\n点击链接加入会议或直接入会：\n"
    . 'https\\://work.weixin.qq.com/webapp/tm/fixture-test';
$wechat = schedule_parse($wechatNotice, $now);
expect($wechat['title'], '项目进展会', 'keep the user title before generated header');
expect($wechat['timezone'], SCHEDULE_SECONDARY, 'use explicit Beijing zone from the invitation preamble');
expect($wechat['starts_local'], '2026-12-03T11:00', 'use structured start time and date');
expect($wechat['duration_minutes'], 60, 'use the range end even if the preamble only gives a start time');
expect($wechat['meeting_url'], 'https://work.weixin.qq.com/webapp/tm/fixture-test', 'parse WeCom invite URL');
expect($wechat['reminders'], [30, 5], 'new parsed event defaults');
expect(schedule_start(schedule_validate($wechat))->setTimezone(schedule_zone(SCHEDULE_PRIMARY))->format(DATE_ATOM),
    '2026-12-02T19:00:00-08:00', 'Beijing Thursday is Wednesday evening in California');
$explicitZone = schedule_parse($wechatNotice . "\n时区：美国太平洋时间", $now);
expect($explicitZone['timezone'], SCHEDULE_PRIMARY, 'explicit timezone field beats the preamble');
expect(count($explicitZone['warnings']), 1, 'warn about conflicting timezones');

$repeat = schedule_parse('每周五北京时间晚上11点半例会，30分钟，提前15和5分钟提醒 https://meet.google.com/abc-defg-hij', $now);
expect($repeat['repeat_rule'], 'weekly', 'quick recurrence');
expect($repeat['reminders'], [15, 5], 'quick multiple reminders');
expect($repeat['meeting_url'], 'https://meet.google.com/abc-defg-hij', 'quick meeting url');
expect(schedule_parse('周五十点组会，持续30分钟，会议链接：https://example.test/meet', $now)['title'], '组会', 'remove labeled duration and URL from title');
expect(schedule_parse('明天下午3点，待办准备材料 1小时30分钟 不提醒', $now)['kind'], 'todo', 'quick todo label');
expect(schedule_parse('今天上午10点北京面谈', $now)['timezone'], SCHEDULE_PRIMARY, 'no timezone guess from title');
expect(schedule_parse('只有会议标题', $now)['starts_local'], null, 'incomplete input is not saved or guessed');
$dance = schedule_parse('Bachata舞蹈课，每周四晚7点到9点，EVGC', $now);
expect($dance['starts_local'], '2026-12-03T19:00', 'recognize the short evening marker after a weekday');
expect($dance['duration_minutes'], 120, 'inherit evening period at the end of the range');
expect($dance['repeat_rule'], 'weekly', 'Thursday class repeats weekly');
expect($dance['timezone'], SCHEDULE_PRIMARY, 'Pacific time unless explicitly specified');
expect(schedule_parse('每周四7点到晚9点舞蹈课', $now)['starts_local'], '2026-12-03T19:00', 'inherit evening from the end of the range');
expect(schedule_parse('每周四晚间7点舞蹈课', $now)['starts_local'], '2026-12-03T19:00', 'recognize evening as a standalone clock qualifier');

$notice = "日期：2026年12月3日，星期四\n时间：上午9： 30（约1小时）\n地点：示例国际中心\n地址：123 Example Way, Palo Alto\n\n"
    . "亲爱的学者们：我们的记录显示您最近抵达。作为 J-1 学者，您应参加学者培训，了解相关规定。"
    . "每月还会介绍相关资源。另一个活动下午4点开始。";
$training = schedule_parse($notice, $now);
expect($training['title'], '学者培训', 'extract a short activity title instead of copying the notice');
expect($training['starts_local'], '2026-12-03T09:30', 'labeled time wins over weekday fragment and prose');
expect($training['duration_minutes'], 60, 'approximate duration in parentheses');
expect($training['repeat_rule'], 'none', 'logistics in the body do not create a series');
expect($training['location'], '示例国际中心，123 Example Way, Palo Alto', 'physical venue and street address');
$online = schedule_parse('周五上午9点远程例会，地点：https://example.test/join，45分钟', $now);
expect($online['location'], 'https://example.test/join', 'inline venue URL');
expect($online['meeting_url'], '', 'venue URL is not copied into meeting link');
expect($online['title'], '远程例会', 'venue removed from title');
$unsafe = schedule_parse("Date: Dec 3, 2026\nTime: 9 AM\nLocation: javascript:alert(1)", $now);
expect($unsafe['location'], '', 'unsafe venue URL kept out of the draft');
expect(count($unsafe['warnings']) > 0, true, 'warn about unsafe venue URL');
$english = schedule_parse("Subject: Fwd: J-1 Scholar Orientation\nDate: Thu, Dec 3, 2026\nTime: 2:00–3:30 PM\nMeeting link: https://example.test/meet", $now);
expect($english['title'], 'J-1 Scholar Orientation', 'email subject without forwarding prefix');
expect($english['starts_local'], '2026-12-03T14:00', 'time range with shared PM marker');
expect($english['duration_minutes'], 90, 'elapsed duration from explicit endpoints');
expect($english['meeting_url'], 'https://example.test/meet', 'labeled meeting link');
$email = "Hi Avery,\nWould Friday, December 4, from 4:30–5:00 pm Pacific work for a Zoom meeting with Prof. Rivera? "
    . "Once you confirm, I’ll send a calendar invite with the Zoom link.\nBest,\nhttps://example.test/signature";
$proposed = schedule_parse($email, $now);
expect($proposed['title'], 'Zoom meeting with Prof. Rivera', 'extract title and person from an English email');
expect($proposed['starts_local'], '2026-12-04T16:30', 'infer date year and honor Pacific time range');
expect($proposed['timezone'], SCHEDULE_PRIMARY, 'Pacific means LA time');
expect($proposed['duration_minutes'], 30, 'PM applies to the whole time range');
expect($proposed['location'], 'Zoom', 'infer the named platform as venue');
expect($proposed['meeting_url'], '', 'no meeting link was sent; ignore signature URL');
expect(count($proposed['warnings']), 2, 'year and unconfirmed time warnings');
$otherEmail = schedule_parse("Hello Avery,\nCould we meet Friday, January 1 from 4 to 5 pm Beijing Time for a call?\nBest,", $now);
expect($otherEmail['starts_local'], '2027-01-01T16:00', 'infer next year and support a bare hour range');
expect($otherEmail['duration_minutes'], 60, 'bare hour range length');
expect($otherEmail['timezone'], SCHEDULE_SECONDARY, 'English Beijing timezone label');
$conflict = schedule_parse(str_replace('Friday', 'Thursday', $email), $now);
expect($conflict['starts_local'], null, 'weekday/date mismatch needs manual confirmation');
$withLink = schedule_parse(str_replace('Once you confirm, I’ll send a calendar invite with the Zoom link.', 'Join Zoom Meeting: https://example.zoom.us/j/1234', $email), $now);
expect($withLink['meeting_url'], 'https://example.zoom.us/j/1234', 'keep a real Zoom link');
$noSubject = schedule_parse("Date: Dec 3, 2026\nTime: 9 AM\nDear guest, please read the details below.", $now);
expect($noSubject['starts_local'], '2026-12-03T09:00', 'hour-only AM notation');
expect($noSubject['title'], '', 'unknown title stays blank');
$overnight = schedule_parse('2026-12-03 23:30—00:30 组会', $now);
expect($overnight['duration_minutes'], 60, 'parse overnight clock range');

$zone = schedule_zone(SCHEDULE_PRIMARY);
[$calendarFrom, $calendarTo] = schedule_calendar_range('2027-01', $zone);
expect($calendarFrom->format('Y-m-d'), '2026-12-27', 'January grid has previous December in the correct year');
expect($calendarTo->format('Y-m-d'), '2027-02-07', 'calendar includes 42 cells');
expect(schedule_wall_instants('2026-03-08T02:30', $zone), [], 'nonexistent DST time');
expect(count(schedule_wall_instants('2026-11-01T01:30', $zone)), 2, 'ambiguous DST time');
expect(fixture()['starts_at'], '2026-11-01 08:30:00', 'first fall-back instant');
expect(fixture(['fold' => 1])['starts_at'], '2026-11-01 09:30:00', 'second fall-back instant');
expect(schedule_end(schedule_start(fixture()), fixture())->format(DATE_ATOM), '2026-11-01T01:30:00-08:00', 'one elapsed hour across fall-back');

$event = fixture(['starts_local' => '2026-03-01T10:00', 'repeat_rule' => 'weekly', 'repeat_until' => '2026-03-16']);
[$from, $to] = schedule_range('month', '2026-03-08');
expect(array_map(static fn($pair) => $pair[0]->format(DATE_ATOM), schedule_occurrences($event, $from, $to)), [
    '2026-03-01T10:00:00-08:00', '2026-03-08T10:00:00-07:00', '2026-03-15T10:00:00-07:00',
], 'weekly series keeps local time across DST');
$gap = fixture(['starts_local' => '2026-03-06T02:30', 'repeat_rule' => 'daily', 'repeat_until' => '2026-03-10']);
expect(array_map(static fn($pair) => $pair[0]->format('d'), schedule_occurrences($gap, $from, $to)), ['06', '07', '09', '10'], 'recurrence skips nonexistent wall time');
$monthly = fixture(['starts_local' => '2026-01-31T23:30', 'repeat_rule' => 'monthly', 'repeat_until' => '2026-03-31']);
[$from, $to] = schedule_range('month', '2026-02-01');
expect(count(schedule_occurrences($monthly, $from, $to)), 1, 'January overnight event on February 1, no February 31');
expect(schedule_occurrences($monthly, $from, $to)[0][1]->format('Y-m-d H:i'), '2026-02-01 00:30', 'overnight end date');

$ical = schedule_ics([$event]);
foreach (['BEGIN:VTIMEZONE', 'DTSTART;TZID=America/Los_Angeles:20260301T100000', 'RRULE:FREQ=WEEKLY;',
    'UID:' . $event['id'] . '@worklog.local', 'TRIGGER:-PT30M', 'TRIGGER:-PT5M', 'DESCRIPTION:https://example.test',
    'LOCATION:示例会议室\\, 2 楼'] as $value) {
    expect(str_contains($ical, $value), true, 'iCalendar contains ' . $value);
}
$locationOnly = fixture(['meeting_url' => '', 'location' => 'https://example.test/map']);
expect(str_contains(schedule_ics([$locationOnly]), "LOCATION:https://example.test/map\r\nURL:https://example.test/map"), true, 'ICS venue URL');
expect(str_contains(ScheduleGoogleProvider::payload($locationOnly)['description'], 'href="https://example.test/map"'), true, 'Google venue URL is clickable');
$long = $event;
$long['title'] = str_repeat('测试中文', 30);
$long['revision'] = 2;
$folded = schedule_ics([$long]);
expect(str_contains($folded, "SEQUENCE:1\r\n"), true, 'ICS update sequence');
expect(str_contains($folded, 'UID:' . $event['id'] . '@worklog.local'), true, 'same export UID after update');
foreach (explode("\r\n", $folded) as $line) expect(strlen($line) <= 75 && mb_check_encoding($line, 'UTF-8'), true, 'ICS UTF-8 folding');

$remote = [];
$calls = [];
$loseResponse = true;
$mock = static function(string $method, string $path, ?array $body = null) use (&$remote, &$calls, &$loseResponse): array {
    $calls[] = $method;
    $id = $method === 'POST' ? $body['id'] : basename($path);
    if ($method === 'PUT') {
        if (!isset($remote[$id])) return [404, []];
        $remote[$id] = $body;
        return [200, []];
    }
    if ($method === 'POST') {
        if (isset($remote[$id])) return [409, []];
        $remote[$id] = $body;
        if ($loseResponse) {
            $loseResponse = false;
            throw new RuntimeException('simulated lost response after create');
        }
        return [200, []];
    }
    if (!isset($remote[$id])) return [410, []];
    unset($remote[$id]);
    return [204, []];
};
$writer = new ScheduleGoogleProvider('fixture@group.calendar.google.com', $mock);
try { $writer->upsert($event); throw new LogicException('expected a simulated network failure'); }
catch (RuntimeException $error) { expect($error->getMessage(), 'simulated lost response after create', 'failed request after server commit'); }
$writer->upsert($event);
expect(count($remote), 1, 'retry after uncertain create does not duplicate event');
expect($calls, ['PUT', 'POST', 'PUT'], 'upsert addressed the same remote event');
$id = ScheduleGoogleProvider::eventId($event['id']);
expect($remote[$id]['reminders']['overrides'], [['method'=>'popup','minutes'=>30], ['method'=>'popup','minutes'=>5]], 'Google popup defaults');
expect($remote[$id]['recurrence'], [schedule_rrule($event)], 'Google repeat');
expect($remote[$id]['location'], '示例会议室, 2 楼', 'Google physical venue');
$changed = fixture(['starts_local' => '2026-03-15T11:00', 'meeting_url' => '', 'location' => '', 'reminders' => [5]]);
$writer->upsert($changed);
expect($remote[$id]['start']['dateTime'], '2026-03-15T11:00:00-07:00', 'reschedule existing remote record');
expect($remote[$id]['recurrence'], [], 'clear Google recurrence');
expect($remote[$id]['location'], '', 'clear Google venue');
$writer->remove($event['id']);
$writer->remove($event['id']);
expect($remote, [], 'remote deletion and retry');

$crypto = ['key' => random_bytes(32)];
$sealed = schedule_google_encrypt('fixture-secret', $crypto, 'fixture-calendar');
expect(schedule_google_decrypt($sealed, $crypto, 'fixture-calendar'), 'fixture-secret', 'encrypted token roundtrip');
try {
    schedule_google_decrypt($sealed, $crypto, 'different-calendar');
    throw new LogicException('token binding should reject wrong calendar');
} catch (RuntimeException) {}
echo "Parser, DST, recurring events, .ics, Google simulated sync and token encryption passed.\n";

if (in_array('--db', $argv, true)) {
    $db = schedule_calendar_db();
    $db->beginTransaction();
    try {
        $record = $event;
        $record['id'] = bin2hex(random_bytes(16));
        $calendar = 'fixture-' . bin2hex(random_bytes(12));
        $columns = array_keys($record);
        $db->prepare('INSERT INTO schedule_events (' . implode(', ', $columns) . ') VALUES ('
            . implode(', ', array_fill(0, count($columns), '?')) . ')')->execute(array_values($record));
        $load = static fn() => schedule_calendar_pending($db, 'google', $calendar, $record['id']);
        $sync = static fn() => schedule_calendar_flush($db, $writer, 'google', $calendar, $load());
        expect(count($load()), 1, 'new meeting queued');
        expect($sync(), ['synced'=>1,'failed'=>0], 'initial DB sync');
        expect($load(), [], 'synced revision not queued twice');
        $db->prepare('UPDATE schedule_events SET starts_at = ?, revision = 2 WHERE id = ?')->execute(['2026-03-10 18:00:00', $record['id']]);
        expect(count($load()), 1, 'changed meeting queued');
        expect($sync(), ['synced'=>1,'failed'=>0], 'changed meeting synced');
        $db->prepare('UPDATE schedule_events SET deleted = 1, revision = 3 WHERE id = ?')->execute([$record['id']]);
        expect(count($load()), 1, 'deleted meeting queued');
        expect($sync(), ['synced'=>1,'failed'=>0], 'deleted meeting removed');
        expect($load(), [], 'deletion not queued twice');
        expect($remote, [], 'no orphaned Google fixture');
    } finally {
        $db->rollBack();
    }
    echo "MySQL scheduling queue integration passed (rolled back).\n";
}
