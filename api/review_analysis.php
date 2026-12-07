<?php
/**
 * AI Review Analysis API
 * GET  /api/review_analysis?mode=week&anchor=YYYY-MM-DD — cached report
 * GET  /api/review_analysis?archive=1                  — natural-period archive
 * POST /api/review_analysis                            — generate report
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/response.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/review_stats.php';
require_once __DIR__ . '/../includes/bazi_review_context.php';

$db = get_db();
$method = get_method();

$db->exec(
    'CREATE TABLE IF NOT EXISTS ai_review_reports (
        id INT AUTO_INCREMENT PRIMARY KEY,
        period_start DATE NOT NULL,
        period_end DATE NOT NULL,
        period_days INT NOT NULL,
        period_mode VARCHAR(16) NOT NULL DEFAULT \'rolling_7\',
        analysis_version VARCHAR(64) NOT NULL DEFAULT \'legacy\',
        model VARCHAR(255) NOT NULL,
        content MEDIUMTEXT NOT NULL,
        generated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY unique_ai_review_period (period_mode, period_start, period_end, period_days)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);
$reviewVersionColumn = $db->query("SHOW COLUMNS FROM ai_review_reports LIKE 'analysis_version'")->fetch();
if (!$reviewVersionColumn) {
    $db->exec("ALTER TABLE ai_review_reports ADD COLUMN analysis_version VARCHAR(64) NOT NULL DEFAULT 'legacy' AFTER period_days");
}
$reviewModeColumn = $db->query("SHOW COLUMNS FROM ai_review_reports LIKE 'period_mode'")->fetch();
if (!$reviewModeColumn) {
    $db->exec("ALTER TABLE ai_review_reports ADD COLUMN period_mode VARCHAR(16) NOT NULL DEFAULT 'rolling_7' AFTER period_days");
}
$db->exec("UPDATE ai_review_reports SET period_mode = 'rolling_30' WHERE period_days = 30 AND period_mode = 'rolling_7'");
$reviewIndexRows = $db->query("SHOW INDEX FROM ai_review_reports WHERE Key_name = 'unique_ai_review_period'")->fetchAll();
$reviewIndexColumns = array_column($reviewIndexRows, 'Column_name');
if ($reviewIndexColumns !== ['period_mode', 'period_start', 'period_end', 'period_days']) {
    if ($reviewIndexRows) $db->exec('ALTER TABLE ai_review_reports DROP INDEX unique_ai_review_period');
    $db->exec('ALTER TABLE ai_review_reports ADD UNIQUE KEY unique_ai_review_period (period_mode, period_start, period_end, period_days)');
}

function review_ai_config(PDO $db): array {
    $stmt = $db->query('SELECT * FROM ai_config ORDER BY id DESC LIMIT 1');
    $config = $stmt->fetch();
    if (!$config) {
        return [
            'endpoint' => AI_DEFAULT_ENDPOINT,
            'api_key' => AI_DEFAULT_API_KEY,
            'model' => AI_DEFAULT_MODEL,
        ];
    }
    return $config;
}

function review_ai_requires_key(array $config): bool {
    $provider = strtolower((string)($config['provider'] ?? ''));
    $endpoint = strtolower((string)($config['endpoint'] ?? ''));
    if ($provider !== '' && $provider !== 'ollama') return true;
    return str_contains($endpoint, 'api.deepseek.com') || str_contains($endpoint, 'api.openai.com');
}

function review_ai_is_deepseek(array $config): bool {
    $provider = strtolower((string)($config['provider'] ?? ''));
    $endpoint = strtolower((string)($config['endpoint'] ?? ''));
    return $provider === 'deepseek' || str_contains($endpoint, 'api.deepseek.com');
}

function review_ai_call(array $config, array $messages, float $temperature = 0.3, int $maxTokens = 1800): array {
    $url = rtrim($config['endpoint'], '/') . '/chat/completions';
    if (review_ai_requires_key($config) && empty($config['api_key'])) {
        throw new RuntimeException('云端 AI 服务缺少 API Key，请先到 AI 配置页填写并保存。');
    }
    $body = [
        'model' => $config['model'],
        'messages' => $messages,
        'max_tokens' => min($maxTokens, AI_MAX_TOKENS),
        'temperature' => $temperature,
        'stream' => false,
    ];
    if (review_ai_is_deepseek($config) && str_starts_with((string)$config['model'], 'deepseek-v4-')) {
        $body['thinking'] = ['type' => 'disabled'];
    }
    $headers = ['Content-Type: application/json'];
    if (!empty($config['api_key'])) $headers[] = 'Authorization: Bearer ' . $config['api_key'];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($error) throw new RuntimeException('无法连接 AI 服务：' . $error);
    $decoded = json_decode((string)$response, true);
    if ($status !== 200) {
        $message = $decoded['error']['message'] ?? ('HTTP ' . $status);
        throw new RuntimeException('AI 服务返回错误：' . $message);
    }
    $choice = $decoded['choices'][0] ?? [];
    $message = $choice['message'] ?? [];
    $content = trim((string)($message['content'] ?? ''));
    if ($content === '') {
        $finishReason = (string)($choice['finish_reason'] ?? 'unknown');
        $reasoningLength = mb_strlen((string)($message['reasoning_content'] ?? ''), 'UTF-8');
        if ($finishReason === 'length' || $reasoningLength > 0) {
            throw new RuntimeException('AI 只返回了思考过程但没有生成正文，请重试；系统已关闭 DeepSeek 周报思考模式以节省输出预算。');
        }
        if ($finishReason === 'content_filter') {
            throw new RuntimeException('AI 输出被内容过滤拦截，请缩短周期或减少敏感表达后重试。');
        }
        if ($finishReason === 'insufficient_system_resource') {
            throw new RuntimeException('DeepSeek 当前推理资源不足，请稍后重试。');
        }
        throw new RuntimeException('AI 没有返回分析内容（finish_reason=' . $finishReason . '）');
    }
    return [
        'content' => $content,
        'model' => $decoded['model'] ?? $config['model'],
        'usage' => $decoded['usage'] ?? [],
    ];
}

function review_ai_skill_bundle(): array {
    $root = realpath(__DIR__ . '/..');
    $groups = [
        'bazi_classical' => [
            'skills/bazi-classical/SKILL.md',
            'skills/bazi-classical/references/wuxing-tables.md',
            'skills/bazi-classical/references/shichen-table.md',
            'skills/bazi-classical/references/dayun-rules.md',
            'skills/bazi-classical/references/classical-texts.md',
        ],
        'ququ_perspective' => [
            'skills/ququ-perspective-main/SKILL.md',
        ],
    ];
    $bundle = [];
    $hashSource = '';
    foreach ($groups as $name => $files) {
        $sections = [];
        foreach ($files as $relative) {
            $path = $root . '/' . $relative;
            if (!is_file($path)) throw new RuntimeException('缺少分析 Skill：' . $relative);
            $content = file_get_contents($path);
            if ($content === false) throw new RuntimeException('无法读取分析 Skill：' . $relative);
            $sections[] = "--- SOURCE: {$relative} ---\n" . $content;
            $hashSource .= $relative . "\n" . $content . "\n";
        }
        $bundle[$name] = implode("\n\n", $sections);
    }
    $bundle['version'] = 'bazi-ququ-v4-' . substr(hash('sha256', $hashSource), 0, 12);
    return $bundle;
}

function review_ai_compact_data(array $stats): array {
    return [
        'period' => $stats['period'],
        'summary' => $stats['summary'],
        'tag_totals' => $stats['tag_totals'],
        'daily' => array_map(function(array $day): array {
            return [
                'date' => $day['date'],
                'work_count' => $day['work_count'],
                'result_count' => $day['result_count'],
                'plan_count' => $day['plan_count'],
                'realized_count' => $day['realized_count'],
                'mood' => $day['mood'],
                'mood_score' => $day['mood_score'],
                'mood_note' => mb_substr((string)$day['mood_note'], 0, 500, 'UTF-8'),
                'tasks' => array_map(fn($task) => [
                    'name' => $task['name'],
                    'tags' => array_column($task['tags'], 'name'),
                    'notes' => array_map(fn($note) => mb_substr((string)$note, 0, 200, 'UTF-8'), $task['notes']),
                ], $day['tasks']),
                'results' => array_map(fn($result) => [
                    'name' => $result['name'],
                    'task_name' => $result['task_name'],
                ], $day['results']),
                'plans' => array_map(fn($plan) => [
                    'task_name' => $plan['task_name'],
                    'realized' => $plan['realized'],
                ], $day['plans']),
            ];
        }, $stats['daily']),
    ];
}

function review_ai_archive(PDO $db, string $analysisVersion): array {
    $stmt = $db->prepare(
        "SELECT period_mode, period_start, period_end, model, UNIX_TIMESTAMP(generated_at) AS generated_at_epoch
         FROM ai_review_reports
         WHERE analysis_version = ? AND period_mode IN ('week', 'month')
         ORDER BY period_end DESC"
    );
    $stmt->execute([$analysisVersion]);
    $cached = [];
    foreach ($stmt->fetchAll() as $row) {
        $cached[$row['period_mode'] . ':' . $row['period_start'] . ':' . $row['period_end']] = $row;
    }

    $buildItems = function(string $mode, int $count) use ($cached): array {
        $items = [];
        $anchor = today();
        for ($index = 0; $index < $count; $index++) {
            $period = review_resolve_period($mode, $anchor);
            $key = $mode . ':' . $period['start'] . ':' . $period['end'];
            $report = $cached[$key] ?? null;
            $items[] = [
                'mode' => $mode,
                'anchor' => $period['anchor'],
                'label' => $period['label'],
                'start' => $period['start'],
                'end' => $period['end'],
                'data_end' => $period['data_end'],
                'is_current' => $period['is_current'],
                'has_report' => $report !== null,
                'generated_at' => isset($report['generated_at_epoch']) ? date('Y-m-d H:i:s', (int)$report['generated_at_epoch']) : null,
                'model' => $report['model'] ?? null,
            ];
            $anchor = $period['previous_anchor'];
        }
        return $items;
    };

    return [
        'weeks' => $buildItems('week', 8),
        'months' => $buildItems('month', 6),
    ];
}

try {
    $skillBundle = review_ai_skill_bundle();
} catch (RuntimeException $error) {
    json_error($error->getMessage() . '。请先安装相应的 Skill，再运行 AI 复盘。', 503);
}
$analysisVersion = $skillBundle['version'];

if ($method === 'GET') {
    if (($_GET['archive'] ?? '') === '1') {
        json_success(review_ai_archive($db, $analysisVersion));
    }
    $mode = (string)($_GET['mode'] ?? '');
    if ($mode !== '' && !in_array($mode, ['week', 'month', 'rolling_7', 'rolling_30'], true)) {
        json_error('复盘周期无效');
    }
    $days = validate_int($_GET['days'] ?? 7, 7, 1, 90);
    $anchorDate = (string)($_GET['anchor'] ?? $_GET['end'] ?? today());
    if (!validate_date($anchorDate)) json_error('日期格式无效');
    $period = $mode ? review_resolve_period($mode, $anchorDate) : review_period_bounds($days, $anchorDate);
    $stmt = $db->prepare(
        'SELECT content, model, UNIX_TIMESTAMP(generated_at) AS generated_at_epoch, analysis_version, period_mode FROM ai_review_reports
         WHERE period_mode = ? AND period_start = ? AND period_end = ? AND period_days = ? AND analysis_version = ? LIMIT 1'
    );
    $stmt->execute([$period['mode'], $period['start'], $period['end'], $period['days'], $analysisVersion]);
    $cached = $stmt->fetch() ?: null;
    if ($cached) {
        $cached['mode'] = 'bazi-ququ';
        $cached['generated_at'] = date('Y-m-d H:i:s', (int)$cached['generated_at_epoch']);
        unset($cached['generated_at_epoch']);
    }
    json_success($cached);
}

if ($method === 'POST') {
    $input = get_json_input();
    $mode = optional_string($input, 'mode', '');
    if ($mode !== '' && !in_array($mode, ['week', 'month', 'rolling_7', 'rolling_30'], true)) {
        json_error('复盘周期无效');
    }
    $days = validate_int($input['days'] ?? 7, 7, 1, 90);
    $anchorDate = optional_string($input, 'anchor', optional_string($input, 'end_date', today()));
    if (!validate_date($anchorDate)) json_error('日期格式无效');
    try {
        $stats = build_review_stats($db, $days, $anchorDate, $mode);
        $compact = review_ai_compact_data($stats);
        $baziContext = build_bazi_review_context($db, $stats);
        if (empty($baziContext['available'])) {
            json_error($baziContext['message'] ?? '四柱信息不完整', 422);
        }
        $config = review_ai_config($db);
        $operationalPrompt = <<<'PROMPT'
你现在执行的不是普通数据总结，而是「四柱八字 × 曲曲视角」周期复盘。

## 不可改变的优先级
1. WORKLOG_DATA 是唯一现实事实。日期、任务、数量、心情和计划不得改写或虚构。
2. BAZI_CONTEXT 是程序计算的四柱、十神和干支关系，只能作为中国传统文化的观察视角，不能写成科学因果、确定预测或现实判决。
3. BAZI_SKILL 提供命理方法。必须按月令、根气、透干、调候、冲合刑害综合判断；不得数五行个数就断旺衰，不得机械套神煞。
4. QUQU_SKILL 提供表达和现实分析框架。直接用第一人称，以“姐妹”适度称呼；先共情，再从理性、感受、现实收益/成本三个角度拆解，最后给行动。不要说“曲曲认为”。

## 事实纪律
- 只能比较 summary.comparison 中存在的上一周期总推进数与总成果数；没有上一周期标签明细，不得比较标签变化。
- work_count 仅代表推进事项，不等于完成。result_count 为 0 只表示系统未登记成果。
- PROFILE_GOALS 是愿望和计划，不是已经发生的事实。没有浏览量、点赞、反馈数据时，禁止声称“有热度、爆款、正反馈、受到认可”。
- 不得声称“首次、长期、近几个月”，不得预测具体吉凶事件。
- 日志与干支只可写“在传统命理视角下可作为……的参照”或“与日志并置观察”，不能写“因为、所以、导致、证明、非常符合”。
- 心情样本不足时必须明确样本数；不得诊断心理或健康问题。
- 每条现实结论必须有数字或 [MM-DD]；每条命理解读必须注明使用的柱或关系，例如【乙木日主·丙午流年·乙未流月】。
- 曲曲式犀利只能针对可观察的行动选择。禁止把未完成推断成“逃避、舒适区、自我欺骗、缺乏意识”；反问句也不能把猜测伪装成事实。

## 输出结构
## 现实数据先说话
2-4 条，只讲硬数据。

## 四柱节奏参照
2-4 条，把原局、流年、流月、关键流日与本周期日志对照。明确这是文化视角，不做宿命判断。

## 姐妹，清醒拆解
2-4 条，使用曲曲的三棱镜：理性 / 感受 / 现实收益与成本。语气直接但不羞辱、不制造焦虑。

## 下一周期行动令
3-5 条，给具体、低摩擦、能检查完成与否的动作，优先服务 PROFILE_GOALS。

总长度控制在 850-1000 个汉字。不要复述这些规则，不要输出免责声明长段落。
PROMPT;
        // Put source skills first and the task-specific evidence rules last.
        // This preserves both skills while ensuring their general role-play and
        // fortune-telling guidance cannot override this report's fact boundary.
        $systemPrompt = "=== BAZI_SKILL（仓库原文）===\n" . $skillBundle['bazi_classical'];
        $systemPrompt .= "\n\n=== QUQU_SKILL（仓库原文）===\n" . $skillBundle['ququ_perspective'];
        $systemPrompt .= "\n\n=== 本次周期复盘的最终执行规则（优先级最高）===\n" . $operationalPrompt;
        $messages = [
            [
                'role' => 'system',
                'content' => $systemPrompt,
            ],
            [
                'role' => 'user',
                'content' => "WORKLOG_DATA:\n" . json_encode($compact, JSON_UNESCAPED_UNICODE)
                    . "\n\nBAZI_CONTEXT:\n" . json_encode($baziContext, JSON_UNESCAPED_UNICODE),
            ],
        ];
        $draft = review_ai_call($config, $messages, 0.3, 1800);
        $auditPrompt = <<<'PROMPT'
你是最终事实审校员。请把 DRAFT_REPORT 重写为最终报告，而不是点评草稿。

硬性要求：
1. WORKLOG_DATA 中的 summary 和 daily 是唯一现实事实。逐一核对每个数字、日期、任务名和状态；删除无法核对的句子。
2. result_count=0 只能写“系统未登记成果”，不能写“没有完成、没有抵达终点、项目空转”。
3. PROFILE_GOALS 只能用来定建议，不能当成已发生的事实或用户当前心理。
4. BAZI_CONTEXT 中的 pillar、ten_god、relations 是唯一允许使用的命理结构。不得自行改十神、宫位、旺衰、格局或喜忌。
5. 命理与日志只能“并置观察”，不得写成因果、应验或确定预测；删除“因此、导致、符合、应象、被引动所以”等句子。
6. 保留曲曲式第一人称、清醒、短句、高能量，但不能把猜测写成“回避、欺骗、没兴趣、舒服区、心理债务”。
7. 固定四个二级标题：现实数据先说话、四柱节奏参照、姐妹，清醒拆解、下一周期行动令。
8. 现实结论带数字或 [MM-DD]；命理结论带【柱或关系】。总长度 850-1100 个汉字。
9. 输出只有审校后的 Markdown 报告，不要解释审校过程。
PROMPT;
        $auditMessages = [
            ['role' => 'system', 'content' => $auditPrompt],
            [
                'role' => 'user',
                'content' => "WORKLOG_DATA:\n" . json_encode($compact, JSON_UNESCAPED_UNICODE)
                    . "\n\nBAZI_CONTEXT:\n" . json_encode($baziContext, JSON_UNESCAPED_UNICODE)
                    . "\n\nDRAFT_REPORT:\n" . $draft['content'],
            ],
        ];
        $analysis = review_ai_call($config, $auditMessages, 0.1, 1700);
        $stmt = $db->prepare(
            'INSERT INTO ai_review_reports (period_start, period_end, period_days, period_mode, analysis_version, model, content)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE period_mode = VALUES(period_mode), analysis_version = VALUES(analysis_version), model = VALUES(model), content = VALUES(content), generated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([
            $stats['period']['start'],
            $stats['period']['end'],
            $stats['period']['days'],
            $stats['period']['mode'],
            $analysisVersion,
            $analysis['model'],
            $analysis['content'],
        ]);
        json_success([
            'content' => $analysis['content'],
            'model' => $analysis['model'],
            'generated_at' => date('Y-m-d H:i:s'),
            'analysis_version' => $analysisVersion,
            'mode' => 'bazi-ququ',
            'period_mode' => $stats['period']['mode'],
            'period' => $stats['period'],
            'usage' => ['draft' => $draft['usage'], 'audit' => $analysis['usage']],
        ]);
    } catch (Throwable $error) {
        json_error($error->getMessage(), 502);
    }
}

json_error('Method not allowed', 405);
