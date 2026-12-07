<?php
/**
 * Shared data builder for the review dashboard and AI review reports.
 */

function review_mood_meta(string $mood): array {
    $map = [
        '开心' => ['score' => 5, 'emoji' => '😄'],
        '平静' => ['score' => 4, 'emoji' => '😌'],
        '一般' => ['score' => 3, 'emoji' => '😐'],
        '疲惫' => ['score' => 2, 'emoji' => '😮‍💨'],
        '难过' => ['score' => 1, 'emoji' => '😔'],
    ];
    return $map[$mood] ?? ['score' => null, 'emoji' => ''];
}

function review_period_bounds(int $days, string $endDate): array {
    $days = max(1, min(90, $days));
    if (!validate_date($endDate)) $endDate = today();
    $end = new DateTimeImmutable($endDate);
    $start = $end->modify('-' . ($days - 1) . ' days');
    $previousEnd = $start->modify('-1 day');
    $previousStart = $previousEnd->modify('-' . ($days - 1) . ' days');
    return [
        'mode' => 'rolling_' . $days,
        'label' => '近 ' . $days . ' 天',
        'days' => $days,
        'observed_days' => $days,
        'start' => $start->format('Y-m-d'),
        'end' => $end->format('Y-m-d'),
        'data_end' => $end->format('Y-m-d'),
        'previous_start' => $previousStart->format('Y-m-d'),
        'previous_end' => $previousEnd->format('Y-m-d'),
        'comparison_label' => '上一周期',
        'anchor' => $end->format('Y-m-d'),
        'previous_anchor' => $previousEnd->format('Y-m-d'),
        'next_anchor' => $end->modify('+' . $days . ' days')->format('Y-m-d'),
        'is_current' => $end->format('Y-m-d') === today(),
        'can_next' => $end->format('Y-m-d') < today(),
    ];
}

/**
 * Resolve rolling windows and calendar-aligned review periods.
 * Natural weeks start on Monday. Current natural periods are summarized up to
 * today while retaining their full calendar boundary as the report cache key.
 */
function review_resolve_period(string $mode = 'week', string $anchorDate = ''): array {
    $allowed = ['week', 'month', 'rolling_7', 'rolling_30'];
    if (!in_array($mode, $allowed, true)) $mode = 'week';
    if (!validate_date($anchorDate)) $anchorDate = today();
    if ($anchorDate > today()) $anchorDate = today();

    if (str_starts_with($mode, 'rolling_')) {
        $days = $mode === 'rolling_30' ? 30 : 7;
        return review_period_bounds($days, $anchorDate);
    }

    $todayDate = new DateTimeImmutable(today());
    $anchor = new DateTimeImmutable($anchorDate);
    if ($mode === 'week') {
        $start = $anchor->modify('-' . ((int)$anchor->format('N') - 1) . ' days');
        $end = $start->modify('+6 days');
        $previousStart = $start->modify('-7 days');
        $previousBoundaryEnd = $start->modify('-1 day');
        $previousAnchor = $previousStart;
        $nextAnchor = $start->modify('+7 days');
        $label = $start->format('o年') . '第' . (int)$start->format('W') . '周';
        $comparisonLabel = '上一自然周';
    } else {
        $start = $anchor->modify('first day of this month');
        $end = $anchor->modify('last day of this month');
        $previousStart = $start->modify('-1 month');
        $previousBoundaryEnd = $previousStart->modify('last day of this month');
        $previousAnchor = $previousStart;
        $nextAnchor = $start->modify('+1 month');
        $label = $start->format('Y年') . (int)$start->format('n') . '月';
        $comparisonLabel = '上一自然月';
    }

    $isCurrent = $todayDate >= $start && $todayDate <= $end;
    $dataEnd = $isCurrent ? $todayDate : $end;
    $observedDays = (int)$start->diff($dataEnd)->format('%a') + 1;
    $previousEnd = $previousBoundaryEnd;
    if ($isCurrent && $dataEnd < $end) {
        $previousEnd = $previousStart->modify('+' . ($observedDays - 1) . ' days');
        if ($previousEnd > $previousBoundaryEnd) $previousEnd = $previousBoundaryEnd;
        $comparisonLabel .= '同期';
    }

    return [
        'mode' => $mode,
        'label' => $label,
        'days' => (int)$start->diff($end)->format('%a') + 1,
        'observed_days' => $observedDays,
        'start' => $start->format('Y-m-d'),
        'end' => $end->format('Y-m-d'),
        'data_end' => $dataEnd->format('Y-m-d'),
        'previous_start' => $previousStart->format('Y-m-d'),
        'previous_end' => $previousEnd->format('Y-m-d'),
        'comparison_label' => $comparisonLabel,
        'anchor' => $start->format('Y-m-d'),
        'previous_anchor' => $previousAnchor->format('Y-m-d'),
        'next_anchor' => $nextAnchor->format('Y-m-d'),
        'is_current' => $isCurrent,
        'can_next' => $nextAnchor <= $todayDate,
    ];
}

function review_count_for_period(PDO $db, string $start, string $end): array {
    $queries = [
        'work_count' => 'SELECT COUNT(*) FROM work_logs WHERE log_date BETWEEN ? AND ?',
        'result_count' => 'SELECT COUNT(*) FROM result_logs WHERE log_date BETWEEN ? AND ?',
        'plan_count' => 'SELECT COUNT(DISTINCT task_id, planned_date) FROM plans WHERE planned_date BETWEEN ? AND ?',
    ];
    $counts = [];
    foreach ($queries as $key => $sql) {
        $stmt = $db->prepare($sql);
        $stmt->execute([$start, $end]);
        $counts[$key] = (int)$stmt->fetchColumn();
    }
    return $counts;
}

function review_percent_change(int $current, int $previous): ?float {
    if ($previous === 0) return $current === 0 ? 0.0 : null;
    return round((($current - $previous) / $previous) * 100, 1);
}

function build_review_stats(PDO $db, int $days = 7, string $endDate = '', string $mode = ''): array {
    $period = $mode
        ? review_resolve_period($mode, $endDate ?: today())
        : review_period_bounds($days, $endDate ?: today());
    $start = $period['start'];
    $end = $period['data_end'];

    $daily = [];
    $cursor = new DateTimeImmutable($start);
    $last = new DateTimeImmutable($end);
    while ($cursor <= $last) {
        $date = $cursor->format('Y-m-d');
        $daily[$date] = [
            'date' => $date,
            'work_count' => 0,
            'result_count' => 0,
            'plan_count' => 0,
            'realized_count' => 0,
            'mood' => '',
            'mood_score' => null,
            'mood_emoji' => '',
            'mood_note' => '',
            'tasks' => [],
            'results' => [],
            'plans' => [],
            'tag_counts' => [],
        ];
        $cursor = $cursor->modify('+1 day');
    }

    $workStmt = $db->prepare(
        'SELECT wl.id AS work_log_id, wl.log_date, t.id AS task_id, t.name AS task_name
         FROM work_logs wl
         JOIN tasks t ON t.id = wl.task_id
         WHERE wl.log_date BETWEEN ? AND ? AND t.archived = 0
         ORDER BY wl.log_date, t.name'
    );
    $workStmt->execute([$start, $end]);
    $workRows = $workStmt->fetchAll();

    $taskIds = array_values(array_unique(array_map(fn($row) => (int)$row['task_id'], $workRows)));
    $workLogIds = array_values(array_unique(array_map(fn($row) => (int)$row['work_log_id'], $workRows)));
    $tagsByTask = [];
    if ($taskIds) {
        $placeholders = implode(',', array_fill(0, count($taskIds), '?'));
        $tagStmt = $db->prepare(
            "SELECT tt.task_id, tg.id, tg.name, tg.color
             FROM task_tags tt JOIN tags tg ON tg.id = tt.tag_id
             WHERE tt.task_id IN ($placeholders) AND tg.archived = 0
             ORDER BY tg.id"
        );
        $tagStmt->execute($taskIds);
        foreach ($tagStmt->fetchAll() as $tag) {
            $tagsByTask[(int)$tag['task_id']][] = [
                'id' => (int)$tag['id'],
                'name' => $tag['name'],
                'color' => $tag['color'] ?: '#64748b',
            ];
        }
    }

    $notesByWorkLog = [];
    if ($workLogIds) {
        $placeholders = implode(',', array_fill(0, count($workLogIds), '?'));
        $noteStmt = $db->prepare(
            "SELECT worklog_id, content FROM worklog_notes
             WHERE worklog_id IN ($placeholders) ORDER BY created_at"
        );
        $noteStmt->execute($workLogIds);
        foreach ($noteStmt->fetchAll() as $note) {
            $notesByWorkLog[(int)$note['worklog_id']][] = $note['content'];
        }
    }

    $workedKeys = [];
    $tagTotals = [];
    foreach ($workRows as $row) {
        $date = $row['log_date'];
        if (!isset($daily[$date])) continue;
        $taskId = (int)$row['task_id'];
        $workLogId = (int)$row['work_log_id'];
        $tags = $tagsByTask[$taskId] ?? [];
        $primaryTag = $tags[0] ?? ['id' => 0, 'name' => '未分类', 'color' => '#94a3b8'];
        $daily[$date]['tasks'][] = [
            'id' => $taskId,
            'name' => $row['task_name'],
            'tags' => $tags,
            'notes' => $notesByWorkLog[$workLogId] ?? [],
        ];
        $daily[$date]['work_count']++;
        $workedKeys[$date . ':' . $taskId] = true;
        $tagKey = (string)$primaryTag['id'];
        if (!isset($daily[$date]['tag_counts'][$tagKey])) {
            $daily[$date]['tag_counts'][$tagKey] = $primaryTag + ['count' => 0];
        }
        $daily[$date]['tag_counts'][$tagKey]['count']++;
        if (!isset($tagTotals[$tagKey])) $tagTotals[$tagKey] = $primaryTag + ['count' => 0];
        $tagTotals[$tagKey]['count']++;
    }

    $resultStmt = $db->prepare(
        'SELECT rl.log_date, rl.task_id, t.name AS task_name, r.name AS result_name
         FROM result_logs rl
         JOIN tasks t ON t.id = rl.task_id
         JOIN results r ON r.id = rl.result_id
         WHERE rl.log_date BETWEEN ? AND ? AND t.archived = 0
         ORDER BY rl.log_date, t.name'
    );
    $resultStmt->execute([$start, $end]);
    foreach ($resultStmt->fetchAll() as $row) {
        $date = $row['log_date'];
        if (!isset($daily[$date])) continue;
        $daily[$date]['results'][] = [
            'task_id' => (int)$row['task_id'],
            'task_name' => $row['task_name'],
            'name' => $row['result_name'],
        ];
        $daily[$date]['result_count']++;
    }

    $planStmt = $db->prepare(
        'SELECT DISTINCT p.planned_date, p.task_id, t.name AS task_name
         FROM plans p JOIN tasks t ON t.id = p.task_id
         WHERE p.planned_date BETWEEN ? AND ? AND t.archived = 0
         ORDER BY p.planned_date, t.name'
    );
    $planStmt->execute([$start, $end]);
    foreach ($planStmt->fetchAll() as $row) {
        $date = $row['planned_date'];
        if (!isset($daily[$date])) continue;
        $taskId = (int)$row['task_id'];
        $realized = isset($workedKeys[$date . ':' . $taskId]);
        $daily[$date]['plans'][] = [
            'task_id' => $taskId,
            'task_name' => $row['task_name'],
            'realized' => $realized,
        ];
        $daily[$date]['plan_count']++;
        if ($realized) $daily[$date]['realized_count']++;
    }

    $moodStmt = $db->prepare(
        'SELECT note_date, mood, content FROM daily_mood_notes
         WHERE note_date BETWEEN ? AND ? ORDER BY note_date'
    );
    $moodStmt->execute([$start, $end]);
    foreach ($moodStmt->fetchAll() as $row) {
        $date = $row['note_date'];
        if (!isset($daily[$date])) continue;
        $meta = review_mood_meta($row['mood']);
        $daily[$date]['mood'] = $row['mood'];
        $daily[$date]['mood_score'] = $meta['score'];
        $daily[$date]['mood_emoji'] = $meta['emoji'];
        $daily[$date]['mood_note'] = $row['content'];
    }

    $current = review_count_for_period($db, $start, $end);
    $previous = review_count_for_period($db, $period['previous_start'], $period['previous_end']);
    $moodScores = array_values(array_filter(
        array_map(fn($day) => $day['mood_score'], $daily),
        fn($score) => $score !== null
    ));
    $planCount = array_sum(array_column($daily, 'plan_count'));
    $realizedCount = array_sum(array_column($daily, 'realized_count'));

    $streak = 0;
    $reverseDays = array_reverse(array_values($daily));
    foreach ($reverseDays as $day) {
        $hasRecord = $day['work_count'] > 0 || $day['result_count'] > 0
            || $day['mood_score'] !== null || trim($day['mood_note']) !== '';
        if (!$hasRecord) break;
        $streak++;
    }

    usort($tagTotals, fn($a, $b) => $b['count'] <=> $a['count']);
    foreach ($daily as &$day) $day['tag_counts'] = array_values($day['tag_counts']);
    unset($day);

    return [
        'period' => $period,
        'summary' => [
            'work_count' => $current['work_count'],
            'result_count' => $current['result_count'],
            'plan_count' => $planCount,
            'realized_count' => $realizedCount,
            'plan_rate' => $planCount > 0 ? round($realizedCount / $planCount * 100, 1) : null,
            'mood_average' => $moodScores ? round(array_sum($moodScores) / count($moodScores), 1) : null,
            'mood_days' => count($moodScores),
            'streak' => $streak,
            'comparison' => [
                'work_count' => $previous['work_count'],
                'work_change' => review_percent_change($current['work_count'], $previous['work_count']),
                'result_count' => $previous['result_count'],
                'result_change' => review_percent_change($current['result_count'], $previous['result_count']),
            ],
        ],
        'daily' => array_values($daily),
        'tag_totals' => array_values($tagTotals),
    ];
}
