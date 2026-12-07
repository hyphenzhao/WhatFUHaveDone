<?php
require_once __DIR__ . '/schedule.php';

function schedule_cn_number(string $value): int {
    if (ctype_digit($value)) return (int)$value;
    $digits = ['零'=>0,'〇'=>0,'一'=>1,'二'=>2,'两'=>2,'三'=>3,'四'=>4,'五'=>5,'六'=>6,'七'=>7,'八'=>8,'九'=>9];
    if (!str_contains($value, '十')) return $digits[$value] ?? 0;
    [$tens, $ones] = explode('十', $value, 2);
    return ($tens === '' ? 1 : ($digits[$tens] ?? 0)) * 10 + ($digits[$ones] ?? 0);
}

/** Clock tokens cannot cross a line, or use the first character of 时间 as the hour suffix. */
function schedule_clock_pattern(string $num): string {
    return '(凌晨|早上|上午|中午|下午|傍晚|晚上|晚间|晚)?\h*(?<![\d:：])(' . $num . ')\h*'
        . '(?:[:：]\h*(\d{2})(?!\d)|[点時时](?![间間区區长長段候])(?:\h*(半|一刻|三刻|\d{1,2}(?!\d)\h*分?|[一二三四五六七八九十]+分))?|(?=\h*[AP]\.?M\b))'
        . '(?:\h*([AP]\.?M\.?)\b\.?)?';
}

function schedule_clock_fields(array $parts, string $inheritedPeriod = ''): ?array {
    if (!$parts) return null;
    $hour = schedule_cn_number($parts[2]);
    $minuteText = trim(str_replace('分', '', ($parts[3] ?? '') !== '' ? $parts[3] : ($parts[4] ?? '')));
    $minute = ['半'=>30,'一刻'=>15,'三刻'=>45][$minuteText] ?? schedule_cn_number($minuteText);
    $period = $parts[1] ?: $inheritedPeriod;
    $ampm = strtoupper(str_replace('.', '', $parts[5] ?? ''));
    if ($ampm !== '' && ($hour < 1 || $hour > 12)) return null;
    if (($ampm === 'PM' || ($ampm === '' && in_array($period, ['下午','傍晚','晚上','晚间','晚'], true))) && $hour < 12) $hour += 12;
    if ($ampm === '' && $period === '中午' && $hour < 11) $hour += 12;
    if (($ampm === 'AM' || ($ampm === '' && $period === '凌晨')) && $hour === 12) $hour = 0;
    return $hour <= 23 && $minute <= 59 ? [$hour, $minute] : null;
}

function schedule_timezone_pattern(): string {
    return '~Asia/Shanghai|America/Los_Angeles|北京时间|中国时间|上海时间|(?:美国)?太平洋时间|美西时间|美西|洛杉矶时间'
        . '|\b(?:Beijing\h+Time|China\h+Standard\h+Time|Pacific\h+(?:(?:Standard|Daylight)\h+)?Time|PT|PST|PDT)\b'
        . '|\bPacific\b(?=\h*(?:work\b|for\b|on\b|[,.;)?]|$))~ium';
}

function schedule_timezone_token(string $text): string {
    return preg_match(schedule_timezone_pattern(), $text, $match) ? $match[0] : '';
}

function schedule_timezone_from_token(string $token): string {
    return in_array(strtolower($token), ['北京时间', '中国时间', '上海时间', 'asia/shanghai'], true)
        || preg_match('/^(?:Beijing\h+Time|China\h+Standard\h+Time)$/iu', $token)
        ? SCHEDULE_SECONDARY : SCHEDULE_PRIMARY;
}

function schedule_notice_fields(string $input): array {
    $labels = [
        'title' => '标题|主题|会议主题|活动名称|会议名称|日程名称|Subject|Title|Event',
        'date' => '日期|活动日期|会议日期|Date',
        'time' => '时间|活动时间|会议时间|开始时间|When|Time|Start(?:\h+time)?',
        'end' => '结束时间|End(?:\h+time)?',
        'zone' => '时区|Time\h*zone|TZ',
        'link' => '会议链接|链接|Meeting\h+link|Link',
        'location' => '地点|活动地点|会议地点|会议地址|Location|Where|Venue',
        'address' => '地址|Address',
        'duration' => '时长|持续时间|Duration',
        'repeat' => '重复|重复规则|Recurrence|Repeat',
        'reminder' => '提醒|Reminder',
    ];
    $fields = [];
    $alternatives = [];
    foreach ($labels as $key => $names) $alternatives[] = '(?<' . $key . '>' . $names . ')';
    $input = preg_replace('/\*\*([^\r\n*]+)\*\*/u', '$1', $input);
    $body = $preamble = [];
    foreach (preg_split('/\R/u', $input) as $line) {
        $line = trim(preg_replace('/^\h*(?:>\h*)?(?:[-*•]\h+)?/u', '', $line));
        // A personal note is sometimes pasted directly before the generated header.
        if (!isset($fields['date']) && !isset($fields['time'])
            && preg_match('/^(.+?)\h*(会议主题\h*[:：].*)$/u', $line, $parts)) {
            $body[] = $preamble[] = trim($parts[1]);
            $line = $parts[2];
        }
        if (preg_match('/^(?:' . implode('|', $alternatives) . ')\h*[:：]\h*(.*)$/iu', $line, $m, PREG_UNMATCHED_AS_NULL)) {
            $value = trim(end($m));
            foreach (array_keys($labels) as $key) {
                if ($m[$key] !== null && $value !== '') $fields[$key][] = $value;
            }
        } elseif (!preg_match('/^(?:发件人|收件人|发起人|From|To|Sent)\h*[:：]/iu', $line)) {
            $body[] = $line;
            if (!isset($fields['date']) && !isset($fields['time'])) $preamble[] = $line;
        }
    }
    return [$fields, $body, $preamble];
}

function schedule_notice_title(array $fields, array $body): string {
    foreach ($fields['title'] ?? [] as $text) {
        $text = preg_replace('/^(?:(?:re|fwd?|回复|转发)\h*[:：]\h*|\[(?:external|外部)\]\h*)+/iu', '', $text);
        if ($text !== '') return mb_substr($text, 0, 200);
    }
    foreach ($body as $line) {
        $heading = trim($line, "# \t");
        if (preg_match('/^(?:【([^】]{2,64})】|(.{2,64}?(?:培训|说明会|见面会|交流会|讲座|研讨会|组会|会议|迎新会|Orientation|Workshop|Seminar|Meeting))(?:通知|邀请函)?)$/iu', $heading, $match)) {
            return trim(($match[1] ?? '') ?: ($match[2] ?? ''));
        }
        if ($heading !== '') break;
    }
    $text = implode("\n", $body);
    if (preg_match('/(?:参加|出席)\h*(?:本次|此次|一次|一场)?\h*([^，。；！？,;\r\n:：]{0,36}?(?:培训|说明会|见面会|交流会|讲座|研讨会|组会|会议|迎新会))/u', $text, $m)) {
        return trim($m[1]);
    }
    $name = "(?-i:\\p{Lu}[\\p{L}\\p{M}'’\\x{2010}-]*)";
    $person = '(?:\h+with\h+(?:(?:Prof|Dr|Mr|Mrs|Ms)\.?\h+)?' . $name . '(?:\h+' . $name . '){0,3})?';
    if (preg_match('~\b(?:for|attend|join|schedule|have)\h+(?:(?:the|a|an|our)\h+)?'
        . '((?:(?:Zoom|Google Meet|Microsoft Teams|Teams|in[- ]person)\h+)?(?:meeting|call|orientation|workshop|seminar|interview)\b' . $person . ')~iu', $text, $m)) {
        return ucfirst($m[1]);
    }
    if (preg_match('/\b(?:attend|join)\h+(?:(?:the|a|an|our)\h+)?([^,.;:\r\n]{0,48}?\b(?:orientation|workshop|seminar|meeting))\b/iu', $text, $m)) return trim($m[1]);
    return '';
}

function schedule_parse_location(string $location, array &$warnings): string {
    try { return schedule_location(trim($location)) ?? ''; }
    catch (InvalidArgumentException $error) {
        $warnings[] = $error->getMessage();
        return '';
    }
}

/** Presentation or tracking URLs in an email signature are not meeting links. */
function schedule_mail_meeting_link(array $fields, string $text): string {
    if (isset($fields['link'][0])) return $fields['link'][0];
    if (preg_match('~(?:Zoom(?:\h+meeting|\h+link)?|Google Meet|Teams|会议链接|加入会议(?:或直接入会)?)\h*[:：]?\s*(https?://[^\s<>，。]+)~iu', $text, $match)) {
        return $match[1];
    }
    if (preg_match('~https?://(?:(?:[a-z0-9-]+\.)*(?:zoom\.(?:us|com)|meet\.google\.com|teams\.microsoft\.com)/|work\.weixin\.qq\.com/webapp/tm/)[^\s<>，。]+~iu', $text, $match)) {
        return $match[0];
    }
    return '';
}

function schedule_english_mail(array $fields, array $body, ?DateTimeImmutable $now): ?array {
    $text = trim(implode("\n", $body));
    // Drop old replies and sign-offs before looking for a date or a link.
    $text = preg_split('/^\h*(?:On\h+.+\h+wrote:|[- ]*Original Message[- ]*|(?:Best(?: regards)?|Kind regards|Regards|Sincerely|Thanks),?)\h*$/imu', $text, 2)[0];
    $plain = preg_replace('~https?://[^\s<>]+~iu', ' ', $text);
    $plain = trim(preg_replace('/\s+/u', ' ', $plain));
    $proposal = preg_match('/\b(?:would|does)\b[^?!]{0,140}\bwork\b|\bare you available\b|\bcould we (?:meet|schedule)\b/iu', $plain);
    $greeting = preg_match('/^\s*(?:Hi|Hello|Hey|Dear)\h+[^\r\n]{1,100}(?:\R|,)/iu', $text);
    if (!$proposal && !$greeting && !isset($fields['title'])) return null;
    $link = schedule_mail_meeting_link($fields, $text);
    $result = schedule_parse_quick(implode("\n", [$plain, $fields['zone'][0] ?? '', $link]), $now, true);
    $result['title'] = schedule_notice_title($fields, preg_split('/\R/u', $text));
    $result['location'] = schedule_parse_location($fields['location'][0] ?? $fields['address'][0] ?? '', $result['warnings']);
    if ($result['location'] === '' && preg_match('/\bZoom\h+(?:meeting|call)\b/iu', $result['title'])) $result['location'] = 'Zoom';
    if ($result['title'] === '') $result['warnings'][] = '没找到明确的活动标题，请填写。';
    if ($proposal) $result['warnings'][] = '邮件是在提议时间，尚未确认；请核对后再保存。';
    return $result;
}

/** Parse invitation metadata in isolation; don't treat prose as time, duration or recurrence. */
function schedule_parse(string $input, ?DateTimeImmutable $now = null): array {
    if (trim($input) === '' || mb_strlen($input) > 12000) throw new InvalidArgumentException('请输入 1–12000 字的日程描述或邀请通知。');
    $input = str_ireplace(['https\\://', 'http\\://'], ['https://', 'http://'], $input);
    [$fields, $body, $preamble] = schedule_notice_fields($input);
    if (!isset($fields['date']) && !isset($fields['time'])) {
        return schedule_english_mail($fields, $body, $now) ?? schedule_parse_quick($input, $now);
    }

    $warnings = [];
    foreach (['date' => '日期', 'time' => '开始时间', 'end' => '结束时间', 'location' => '地点'] as $key => $label) {
        if (count(array_unique($fields[$key] ?? [])) > 1) $warnings[] = '通知里有多个不同的' . $label . '，请核对。';
    }
    $time = $fields['time'][0] ?? '';
    if (isset($fields['end'])) $time .= ' – ' . $fields['end'][0];
    $date = $fields['date'][0] ?? '';
    $zoneHints = array_values(array_filter([
        schedule_timezone_token($fields['zone'][0] ?? ''),
        schedule_timezone_token($time . "\n" . $date),
        schedule_timezone_token(implode("\n", $preamble)),
    ]));
    if (count(array_unique(array_map('schedule_timezone_from_token', $zoneHints))) > 1) {
        $warnings[] = '邀请里出现了不同的时区，已优先采用明确标注的时区，请核对。';
    }
    $duration = preg_replace(['~\b(?:hours?|hrs?)\b~i', '~\b(?:minutes?|mins?)\b~i'], ['小时', '分钟'], $fields['duration'][0] ?? '');
    $metadata = [$zoneHints[0] ?? ($fields['zone'][0] ?? ''), $date, $time, $duration,
        $fields['repeat'][0] ?? '', $fields['reminder'][0] ?? '', schedule_mail_meeting_link($fields, implode("\n", $body))];
    $result = schedule_parse_quick(implode("\n", $metadata), $now, true);
    $result['title'] = schedule_notice_title($fields, $body);
    if ($result['title'] === '' || preg_match('/预定的会议$/u', $result['title'])) {
        foreach ($preamble as $line) {
            if (preg_match(schedule_timezone_pattern(), $line, $match, PREG_OFFSET_CAPTURE)) {
                [$token, $position] = $match[0];
                $title = trim(substr($line, 0, $position));
                $tail = substr($line, $position + strlen($token));
                if ($title !== '' && mb_strlen($title) <= 200 && preg_match('/^\h*(?:周|星期|上午|下午|\d)/u', $tail)) {
                    $result['title'] = $title;
                    break;
                }
            }
        }
    }
    $venue = schedule_parse_location($fields['location'][0] ?? '', $warnings);
    $address = schedule_parse_location($fields['address'][0] ?? '', $warnings);
    if ($venue && $address && !schedule_location_url($venue) && !schedule_location_url($address) && !str_contains($venue, $address)) {
        $venue = mb_strlen($venue . $address) <= 1999 ? $venue . '，' . $address : $venue;
    }
    $result['location'] = $venue ?: $address;
    if ($result['title'] === '') $warnings[] = '没找到明确的活动标题，请填写。';
    $result['warnings'] = [...$warnings, ...$result['warnings']];
    return $result;
}

function schedule_parse_quick(string $input, ?DateTimeImmutable $now = null, bool $metadataOnly = false): array {
    $rest = strtr(mb_convert_kana($input, 'as', 'UTF-8'), ['：'=>':', '（'=>'(', '）'=>')']);
    $take = static function(string $pattern) use (&$rest): array {
        if (!preg_match($pattern, $rest, $match, PREG_OFFSET_CAPTURE)) return [];
        $rest = substr_replace($rest, ' ', $match[0][1], strlen($match[0][0]));
        return array_column($match, 0);
    };
    $warnings = [];
    $location = schedule_parse_location($take('~(?:会议地点|活动地点|会议地址|地点|地址|\b(?:Location|Where|Venue|Address))\h*[:：]\h*([^,，;；\r\n]+)~iu')[1] ?? '', $warnings);
    $url = $take('~(?:(?:会议链接|链接)\s*[:：]?\s*)?(https?://[^\s<>，。；、！？「」“”]+)~iu')[1] ?? '';
    $url = rtrim($url, '.,;)');
    try { $url = schedule_link($url) ?? ''; }
    catch (InvalidArgumentException $e) { $url = ''; $warnings[] = '未识别到有效的会议链接，请手动填写。'; }
    $zoneToken = $take(schedule_timezone_pattern())[0] ?? '';
    $zone = schedule_timezone_from_token($zoneToken);
    if (in_array(strtoupper($zoneToken), ['PST', 'PDT'], true)) $warnings[] = '按美国太平洋当地时间解读，冬令时和夏令时由日期决定。';
    if (!$zoneToken && preg_match('~纽约时间|美东|芝加哥时间|[A-Za-z_]+/[A-Za-z_]+~u', $rest)) {
        $warnings[] = '仅支持太平洋时间和北京时间，请核对并换算输入时间。';
    }
    $now = ($now ?? new DateTimeImmutable('now', schedule_utc()))->setTimezone(schedule_zone($zone));
    $num = '[0-9零〇一二两三四五六七八九十]+';
    $reminders = SCHEDULE_DEFAULT_REMINDERS;
    if ($take('~(?:不提醒|无需提醒)~u')) {
        $reminders = [];
    } else {
        $reminder = $take('~提前\s*(' . $num . '(?:\s*分钟?)?(?:\s*(?:和|及|、|/|,|，)\s*' . $num . '(?:\s*分钟?)?)*)\s*(?:各\s*)?提醒~u');
        if ($reminder) {
            preg_match_all('~' . $num . '~u', $reminder[1], $numbers);
            $reminders = array_values(array_unique(array_map('schedule_cn_number', $numbers[0])));
            rsort($reminders);
            if (count($reminders) > 5 || max($reminders) > 40320) {
                $warnings[] = '提醒超出可设置范围，请确认。';
                $reminders = SCHEDULE_DEFAULT_REMINDERS;
            }
        }
    }
    $duration = 60;
    $durationExplicit = false;
    $durationLead = '(?:(?:持续|时长|共计)\s*[:：]?\s*)?';
    $hours = $take('~' . $durationLead . '(半\s*(?:个\s*)?小时|(' . $num . ')\s*(?:个\s*)?半\s*小时|(' . $num . '(?:\.\d+)?)\s*(?:个\s*)?小时)(?:(?:\s*)(' . $num . ')\s*分钟)?~u');
    if ($hours) {
        $durationExplicit = true;
        $duration = str_starts_with($hours[1], '半') ? 30 : (!empty($hours[2]) ? schedule_cn_number($hours[2]) * 60 + 30
            : (int)round(is_numeric($hours[3]) ? (float)$hours[3] * 60 : schedule_cn_number($hours[3]) * 60));
        $duration += !empty($hours[4]) ? schedule_cn_number($hours[4]) : 0;
    } elseif ($minutes = $take('~' . $durationLead . '(' . $num . ')\s*分钟~u')) {
        $durationExplicit = true;
        $duration = schedule_cn_number($minutes[1]);
    }
    if ($duration < 1 || $duration > 1440) {
        $warnings[] = '持续时间超出范围，请确认。';
        $duration = 60;
        $durationExplicit = false;
    }
    $day = '';
    $weekday = null;
    $rollWeekday = false;
    $yearDay = $take('~(?<!\d)(20\d{2})\s*[-/年]\s*(\d{1,2})\s*[-/月]\s*(\d{1,2})\s*(?:日|号)?(?!\d)~u');
    $months = ['jan'=>1, 'feb'=>2, 'mar'=>3, 'apr'=>4, 'may'=>5, 'jun'=>6, 'jul'=>7, 'aug'=>8, 'sep'=>9, 'oct'=>10, 'nov'=>11, 'dec'=>12];
    $weekdays = ['mon'=>1, 'tue'=>2, 'wed'=>3, 'thu'=>4, 'fri'=>5, 'sat'=>6, 'sun'=>7];
    $dayName = 'Mon(?:day)?|Tue(?:s(?:day)?)?|Wed(?:nesday)?|Thu(?:rs?(?:day)?)?|Fri(?:day)?|Sat(?:urday)?|Sun(?:day)?';
    if ($yearDay) {
        $day = sprintf('%04d-%02d-%02d', $yearDay[1], $yearDay[2], $yearDay[3]);
    } elseif ($englishDate = $take('~\b(?:(' . $dayName . ')\.?(?:\h*,\h*|\h+))?'
        . '(Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)'
        . '\.?\h+(\d{1,2})(?:st|nd|rd|th)?\b(?:\h*,?\h*(20\d{2})\b)?~iu')) {
        $month = $months[strtolower(substr($englishDate[2], 0, 3))];
        $year = (int)($englishDate[4] ?? 0);
        if ($year) {
            $day = sprintf('%04d-%02d-%02d', $year, $month, $englishDate[3]);
        } else {
            // Use this year's date if it has not passed in the event's time zone, otherwise next year.
            $year = (int)$now->format('Y');
            $day = sprintf('%04d-%02d-%02d', $year, $month, $englishDate[3]);
            if ($day < $now->format('Y-m-d')) $day = sprintf('%04d-%02d-%02d', ++$year, $month, $englishDate[3]);
            $warnings[] = '原文未注明年份，按日程时区推断为 ' . $year . ' 年，请核对。';
        }
        if ($englishDate[1] !== '' && ($date = schedule_date($day))
            && (int)$date->format('N') !== $weekdays[strtolower(substr($englishDate[1], 0, 3))]) {
            $warnings[] = '原文中的星期与日期不一致，请手动确认日期。';
            $day = '';
        }
    } elseif ($metadataOnly && ($americanDate = $take('~\b(\d{1,2})/(\d{1,2})/(20\d{2})\b~u'))) {
        $day = sprintf('%04d-%02d-%02d', $americanDate[3], $americanDate[1], $americanDate[2]);
    } elseif ($monthDay = $take('~(?<!\d)(\d{1,2})月\s*(\d{1,2})(?:日|号)~u')) {
        $day = sprintf('%04d-%02d-%02d', $now->format('Y'), $monthDay[1], $monthDay[2]);
        if (schedule_date($day) && $day < $now->format('Y-m-d')) $day = ((int)$now->format('Y') + 1) . substr($day, 4);
    } elseif ($relative = $take('~今天|今日|明天|明日|后天|\b(?:today|tomorrow)\b~iu')) {
        $day = $now->modify('+' . (['今天'=>0,'今日'=>0,'明天'=>1,'明日'=>1,'后天'=>2,'today'=>0,'tomorrow'=>1][strtolower($relative[0])]) . ' days')->format('Y-m-d');
    } elseif ($weekday = $take('~(下下|下|本|这|每)?(?:周|星期|礼拜)([一二三四五六日天])~u')) {
        $target = ['一'=>1,'二'=>2,'三'=>3,'四'=>4,'五'=>5,'六'=>6,'日'=>7,'天'=>7][$weekday[2]];
        $offset = $target - (int)$now->format('N') + (['下下'=>14,'下'=>7][$weekday[1]] ?? 0);
        if (in_array($weekday[1], ['', '每'], true) && $offset < 0) $offset += 7;
        $day = $now->modify(sprintf('%+d days', $offset))->format('Y-m-d');
        $rollWeekday = in_array($weekday[1], ['', '每'], true);
    } elseif ($englishWeekday = $take('~\b(?:(next|this)\h+)?(' . $dayName . ')\b\.?~iu')) {
        $target = $weekdays[strtolower(substr($englishWeekday[2], 0, 3))];
        $next = strcasecmp($englishWeekday[1], 'next') === 0;
        $offset = $target - (int)$now->format('N');
        if ($next || $offset < 0) $offset += 7;
        $day = $now->modify('+' . $offset . ' days')->format('Y-m-d');
        $rollWeekday = !$next;
    }
    $token = schedule_clock_pattern($num);
    $separator = '(?:[-‐‑–—\~～]|至|到|\bto\b)';
    // Allow a bare left hour only when the right endpoint supplies AM/PM, e.g. "4–5 pm".
    $bareHour = '(?<![\d:：])\d{1,2}(?=\h*' . $separator . '\h*\d{1,2}(?::\h*\d{2})?\h*[AP]\.?M\b)';
    $range = $take('~(' . $token . '|' . $bareHour . ')\h*' . $separator . '\h*(' . $token . ')~iu');
    $endClock = null;
    $inheritedStart = '';
    if ($range) {
        if (!preg_match('~^' . $token . '$~iu', $range[1], $time)) $time = ['', '', trim($range[1])];
        preg_match('~^' . $token . '$~iu', $range[7], $endTime);
        $period = static fn(array $parts): string => ($parts[5] ?? '') !== ''
            ? (strtoupper(substr($parts[5], 0, 1)) === 'P' ? '下午' : '上午') : ($parts[1] ?? '');
        $endClock = schedule_clock_fields($endTime, $period($time));
        if ($period($time) === '' && $period($endTime) !== '') $inheritedStart = $period($endTime);
    } else {
        $time = $take('~' . $token . '~iu');
    }
    $parts = schedule_clock_fields($time, $inheritedStart);
    if ($parts && $endClock && $inheritedStart !== '' && $parts > $endClock
        && ($plain = schedule_clock_fields($time)) && $plain < $endClock) {
        $parts = $plain;
        $warnings[] = '开始时间未注明上午或下午，已按较早的时段解读，请核对。';
    }
    $local = null;
    if (!schedule_date($day) || !$parts) {
        $warnings[] = '没有识别到完整有效的日期和时间，请手动补全。';
    } else {
        $clock = sprintf('%02d:%02d', ...$parts);
        if ($rollWeekday && $day === $now->format('Y-m-d') && $clock <= $now->format('H:i')) {
            $day = schedule_date($day)->modify('+7 days')->format('Y-m-d');
        }
        $local = $day . 'T' . $clock;
        $choices = schedule_wall_instants($local, schedule_zone($zone));
        if (!$choices) $warnings[] = '这个时刻处于夏令时跳过的时段，请修改时间。';
        elseif (count($choices) === 2) $warnings[] = '这个时刻会出现两次，默认选第一次；单次日程可在确认卡片里改选。';
        if ($range && $choices) {
            $end = $endClock ? sprintf('%02d:%02d', ...$endClock) : '';
            $endDay = $end < $clock ? schedule_date($day)->modify('+1 day')->format('Y-m-d') : $day;
            $finish = schedule_wall_instants($endDay . 'T' . $end, schedule_zone($zone))[0] ?? null;
            $minutes = $finish ? intdiv($finish->getTimestamp() - $choices[0]->getTimestamp(), 60) : 0;
            if ($minutes > 0 && $minutes <= 1440) {
                if ($durationExplicit && $duration !== $minutes) $warnings[] = '开始、结束时间与写明的时长不一致；已按起止时间计算，请核对。';
                if ($endDay !== $day) $warnings[] = '结束时间早于开始时间，已按次日结束处理，请核对。';
                $duration = $minutes;
            } else {
                $warnings[] = '未能确认结束时间，请检查时长。';
            }
        }
    }
    $repeatWord = $take('~(?:重复\s*)?(每天|每日|每周|每星期|每月)~u')[1] ?? '';
    $repeat = ($weekday[1] ?? '') === '每' ? 'weekly' : (['每天'=>'daily','每日'=>'daily','每周'=>'weekly','每星期'=>'weekly','每月'=>'monthly'][$repeatWord] ?? 'none');
    $kind = $take('~^[\s，,。；;、:：“”「」]*(待办|TODO)\s*[:：]?~iu') ? 'todo' : 'meeting';
    $title = preg_replace('~^[\s，,。；;、:：“”「」（）()【】]+|[\s，,。；;、:：“”「」（）()【】]+$~u', '', $rest);
    $title = mb_substr(preg_replace('/\s{2,}/u', ' ', trim($title)), 0, 200);
    if ($title === '' && !$metadataOnly) $warnings[] = '请填写标题。';
    return [
        'title' => $title, 'kind' => $kind, 'timezone' => $zone, 'starts_local' => $local, 'fold' => 0, 'duration_minutes' => $duration,
        'reminders' => $reminders, 'meeting_url' => $url, 'location' => $location, 'repeat_rule' => $repeat,
        'repeat_until' => $repeat !== 'none' && $local ? schedule_date($day)->modify('+1 year')->format('Y-m-d') : null,
        'warnings' => $warnings,
    ];
}
