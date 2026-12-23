<?php
/**
 * AI Assistant API — chat, config, tool execution
 *
 * POST /api/ai/chat          — send conversation, get response or pending confirmations
 * POST /api/ai/confirm       — execute confirmed write tools
 * GET  /api/ai/config         — get AI config (api_key masked)
 * POST /api/ai/config         — save AI config
 * POST /api/ai/config/test    — test LLM connection
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/response.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/ai_client.php';
require_once __DIR__ . '/../includes/profile_context.php';
require_once __DIR__ . '/../includes/ai_tools_registry.php';
require_once __DIR__ . '/../includes/auth.php';

$method = get_method();
$parts = get_path_parts();
$db = get_db();
$uid = current_user_id();
$action = $parts[2] ?? 'chat';

// --- Config helpers ---

// Config loading + HTTP call live in includes/ai_client.php (shared with
// reports / mail / CLI worker). These wrappers keep the historical names.
function load_ai_config(PDO $db): array {
    return ai_load_config($db, current_user_id());
}

function call_llm(array $config, array $messages, array $tools, int $timeout = 60): array {
    return ai_call_llm($config, $messages, $timeout, $tools);
}

/**
 * Browser conversation history is persisted for display, not as a complete
 * tool transcript. Remove historical tool calls/results so an old assistant
 * tool_calls message can never be sent without matching tool responses.
 * The current confirmation message is appended separately and keeps its
 * tool_calls intact.
 */
function normalize_conversation_history(array $history): array {
    $normalized = [];
    foreach ($history as $message) {
        if (!is_array($message)) continue;
        $role = $message['role'] ?? '';
        if ($role !== 'user' && $role !== 'assistant') continue;

        $content = $message['content'] ?? '';
        if (!is_string($content)) $content = '';
        if ($content === '' && $role === 'assistant') continue;

        $msg = [
            'role' => $role,
            'content' => $content,
        ];
        // Thinking-mode models (e.g. DeepSeek) require the assistant's
        // reasoning_content to be sent back with its turn; tool_calls stay
        // stripped per the comment above.
        if ($role === 'assistant' && !empty($message['reasoning_content'])) {
            $msg['reasoning_content'] = $message['reasoning_content'];
        }
        $normalized[] = $msg;
    }
    return $normalized;
}

/**
 * Keep the (single, long-lived) conversation inside a context budget.
 *   1. Uploaded-file bodies are kept in full only in the latest user message; older ones
 *      are reduced to a short excerpt.
 *   2. When the live history exceeds HISTORY_BUDGET chars, the oldest part is folded into a
 *      running summary stored on the conversation row (summary_text / summary_upto), so it is
 *      summarised once, not on every turn. The browser keeps the full transcript for display.
 * Returns [messages to send, summary text for the system prompt].
 */
const HISTORY_BUDGET = 30000;
const HISTORY_KEEP_TAIL = 15000;

function history_chars(array $msgs): int {
    $n = 0;
    foreach ($msgs as $m) $n += mb_strlen((string)($m['content'] ?? ''), 'UTF-8');
    return $n;
}

function compact_conversation_history(PDO $db, int $uid, array $history, int $convId, array $config): array {
    // 1) uploaded-file blocks: full text (capped) while the file is still being discussed
    //    (within the last 8 messages), a short excerpt once the conversation has moved on
    $recentFrom = count($history) - 8;
    foreach ($history as $i => &$m) {
        if ($m['role'] !== 'user' || !str_starts_with($m['content'], '[上传文件: ')) continue;
        if (!preg_match('/^\[上传文件: ([^\]]*)\]\n文件内容:\n(.*?)\n\n---\n(.*)$/su', $m['content'], $mm)) continue;
        $body = trim($mm[2]);
        if ($i >= $recentFrom) {
            if (mb_strlen($body, 'UTF-8') > 20000) {
                $m['content'] = "[上传文件: {$mm[1]}]\n文件内容（过长，仅保留前 20000 字）:\n" . mb_substr($body, 0, 20000, 'UTF-8') . "\n\n---\n" . $mm[3];
            }
        } else {
            $m['content'] = "[上传文件: {$mm[1]}]（文件全文已从上下文省略，开头摘录：" . mb_substr($body, 0, 400, 'UTF-8') . "…）\n" . $mm[3];
        }
    }
    unset($m);

    // 2) running summary
    $summary = ''; $upto = 0;
    if ($convId > 0) {
        try {
            $st = $db->prepare('SELECT summary_text, summary_upto FROM ai_conversations WHERE id = ? AND user_id = ?');
            $st->execute([$convId, $uid]);
            if ($row = $st->fetch()) { $summary = (string)$row['summary_text']; $upto = (int)$row['summary_upto']; }
        } catch (Throwable $e) { $convId = 0; }   // column missing (migration 004 not applied)
    }
    $upto = $summary === '' ? 0 : min($upto, count($history));
    $live = array_slice($history, $upto);
    if (history_chars($live) <= HISTORY_BUDGET) return [$live, $summary];

    // choose the cut: keep a recent tail of ~HISTORY_KEEP_TAIL chars (at least 4 messages), starting on a user turn
    $keepFrom = count($live); $acc = 0;
    for ($i = count($live) - 1; $i >= 0; $i--) {
        $acc += mb_strlen($live[$i]['content'], 'UTF-8');
        if ($acc > HISTORY_KEEP_TAIL && count($live) - $i > 4) break;
        $keepFrom = $i;
    }
    while ($keepFrom < count($live) - 1 && $live[$keepFrom]['role'] !== 'user') $keepFrom++;
    $old = array_slice($live, 0, $keepFrom);
    $tail = array_slice($live, $keepFrom);
    // Not worth an LLM call for a small remainder (e.g. one big recent file dominates the budget)
    if (!$old || history_chars($old) < 4000) return [$live, $summary];

    $transcript = '';
    foreach ($old as $m) $transcript .= ($m['role'] === 'user' ? '用户' : '助手') . '：' . ai_truncate($m['content'], 1500) . "\n\n";
    $newSummary = '';
    try {
        $newSummary = ai_complete_text($config, [
            ['role' => 'system', 'content' => '你在为一段长对话维护“前情提要”，供同一位助手之后继续对话时参考。用中文写 300-600 字：用户提出过的需求与背景、已得出的结论与决定、已执行的操作、尚未完成或约定稍后处理的事项、用户表达过的偏好。只写事实，不要寒暄。'],
            ['role' => 'user', 'content' => ($summary !== '' ? "已有的前情提要：\n{$summary}\n\n" : '') . "需要并入提要的较早对话：\n" . ai_truncate($transcript, 24000)],
        ], 45);
    } catch (Throwable $e) { /* fall through */ }
    if ($newSummary === '') {
        // Could not summarise: still protect the context by dropping the old part.
        $note = '（更早的 ' . count($old) . ' 条对话因上下文长度已省略）';
        return [$tail, $summary !== '' ? $summary . "\n" . $note : $note];
    }
    if ($convId > 0) {
        try {
            $db->prepare('UPDATE ai_conversations SET summary_text = ?, summary_upto = ?, updated_at = updated_at WHERE id = ? AND user_id = ?')
               ->execute([$newSummary, $upto + $keepFrom, $convId, $uid]);
        } catch (Throwable $e) {}
    }
    return [$tail, $newSummary];
}

// --- Tool system (modular definitions live in includes/ai_tools_*.php) ---

function get_tool_definitions(): array {
    return ai_all_tool_definitions();
}

// ===== CONFIG ENDPOINTS =====

if ($action === 'config' && $method === 'GET') {
    $config = load_ai_config($db);
    $config['has_api_key'] = $config['api_key'] !== '';
    $config['api_key'] = $config['api_key'] ? '***' . substr($config['api_key'], -4) : '';
    $config['providers'] = ai_provider_presets();
    json_success($config);
}

if ($action === 'config' && ($parts[3] ?? '') === '' && $method === 'POST') {
    $data = get_json_input();
    try { $candidate = ai_config_candidate(load_ai_config($db), $data); }
    catch (InvalidArgumentException $e) { json_error($e->getMessage()); }
    $stmt = $db->prepare('INSERT INTO ai_config (user_id, provider, endpoint, api_key, model) VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE provider=VALUES(provider), endpoint=VALUES(endpoint), api_key=VALUES(api_key), model=VALUES(model)');
    $stmt->execute([
        $uid,
        $candidate['provider'],
        $candidate['endpoint'],
        $candidate['api_key'],
        $candidate['model'],
    ]);
    json_success(['provider'=>$candidate['provider'],'endpoint'=>$candidate['endpoint'],'model'=>$candidate['model'],'has_api_key'=>$candidate['api_key'] !== ''], 'AI configuration saved');
}

if ($action === 'config' && ($parts[3] ?? '') === 'test' && $method === 'POST') {
    $data = get_json_input();
    try {
        $candidate = ai_config_candidate(load_ai_config($db), $data);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $reply = ai_call_llm($candidate, [['role'=>'user','content'=>'Reply briefly with OK.']], 30, [], 256);
        json_success(['provider'=>$candidate['provider'],'model'=>$reply['_model']], '连接成功，接口已正常响应；测试不会修改已保存的配置');
    } catch (Exception $e) { json_error('连接失败：'.$e->getMessage()); }
}

// ===== SYSTEM PROMPT =====

function limit_ai_context(?string $text, int $maxChars): string {
    return ai_truncate($text, $maxChars);
}

function needs_personal_ai_context(string $query): bool {
    return preg_match(
        '/八字|命理|紫微|运势|侧写|简历|目标|生肖|生辰|五行|流年|流月|大运|奇门|风水/u',
        $query
    ) === 1;
}

/**
 * Long-running requests (deep personal analysis, reading mail + attachments,
 * generating periodic reports or impression snapshots) get the extended timeout tier.
 */
function is_long_ai_task(string $query, array $context = []): bool {
    if (needs_personal_ai_context($query)) return true;
    if (($context['type'] ?? '') === 'email') return true;
    return preg_match('/邮件|邮箱|email|mail|附件|逐封|逐个|汇总|整理|相关度|日报|周报|月报|年报|报告|印象快照|基础印象|阶段性印象|增量印象/iu', $query) === 1;
}

function get_system_prompt(PDO $db, string $selectedDate = '', array $almanac = [], string $userQuery = '', array $context = []): array {
    $today = today();
    $viewDate = $selectedDate ?: $today;
    $needsPersonalContext = needs_personal_ai_context($userQuery);
    $isEmailContext = ($context['type'] ?? '') === 'email';

    // Identity: authoritative documents + AI impressions — always present (compact),
    // expanded when the request is personal or email-related.
    $identity = profile_identity_block(
        $db, current_user_id(),
        ($needsPersonalContext || $isEmailContext) ? 4000 : 1500,
        ($needsPersonalContext || $isEmailContext) ? 1500 : 800
    );

    // Email being viewed (from the mail modal / mail page chat)
    $emailContext = '';
    if ($isEmailContext && function_exists('mail_context_block')) {
        $emailContext = mail_context_block($db, current_user_id(), (int)($context['id'] ?? 0));
    }

    // Build almanac context
    $almanacContext = '';
    if ($almanac || $viewDate !== $today) {
        $almanacContext = "\n=== CURRENT VIEW CONTEXT ===\n";
        $almanacContext .= "User is viewing: $viewDate";
        if ($viewDate !== $today) $almanacContext .= " (NOT today; today is $today)";
        if ($almanac) {
            $almanacContext .= "\nLunar: {$almanac['lunar_date']}";
            if (!empty($almanac['solar_term'])) $almanacContext .= " | Solar term: {$almanac['solar_term']}";
        }
        $almanacContext .= "\nWhen answering questions about 'today' or 'this week', refer to this viewing date unless the user explicitly specifies otherwise.\n";
    }

    // Load user profile
    $profile = '';
    $stmt = $db->prepare('SELECT * FROM user_profile WHERE user_id = ?');
    $stmt->execute([current_user_id()]);
    $p = $stmt->fetch();
    if ($needsPersonalContext && $p && !empty($p['name'])) {
        $profile = "=== USER PROFILE ===\n";
        $profile .= "Name: {$p['name']}\n";
        if ($p['gender']) $profile .= "Gender: {$p['gender']}\n";
        if ($p['birth_date']) $profile .= "Birth: {$p['birth_date']}" . ($p['birth_time'] !== '' ? " {$p['birth_time']}时" : "") . ($p['birth_place'] ? " ({$p['birth_place']})" : "") . "\n";
        if ($p['bazi_year']) $profile .= "BaZi: 年{$p['bazi_year']} 月{$p['bazi_month']} 日{$p['bazi_day']} 时{$p['bazi_time']}\n";
        if ($p['shengxiao']) $profile .= "ShengXiao: {$p['shengxiao']}\n";
        if ($p['nayin']) {
            $ny = json_decode($p['nayin'], true);
            if ($ny) $profile .= "NaYin: 年{$ny['year']} 月{$ny['month']} 日{$ny['day']} 时{$ny['time']}\n";
        }
        if ($p['shishen']) $profile .= "ShiShen: " . limit_ai_context($p['shishen'], 3000) . "\n";
        if ($p['dayun']) $profile .= "Ziwei: " . limit_ai_context($p['dayun'], 3000) . "\n";
        if ($p['resume']) $profile .= "Resume: " . limit_ai_context($p['resume'], 4000) . "\n";
        if ($p['goals']) $profile .= "Goals: " . limit_ai_context($p['goals'], 2000) . "\n";
        $profile .= "\n";
    }

    // Load enabled skills
    $skills = '';
    $stmt2 = $db->query('SELECT name, content FROM ai_skills WHERE enabled = 1 ORDER BY name');
    $enabledSkills = $stmt2->fetchAll();
    if ($needsPersonalContext && $enabledSkills) {
        $skills = "=== ENABLED SKILLS ===\n";
        $remainingSkillChars = 12000;
        foreach ($enabledSkills as $s) {
            if ($remainingSkillChars <= 0) break;
            $skillContent = limit_ai_context((string)$s['content'], min(4000, $remainingSkillChars));
            $skills .= "--- SKILL: {$s['name']} ---\n{$skillContent}\n\n";
            $remainingSkillChars -= mb_strlen($skillContent, 'UTF-8');
        }
    }

    // Dynamically list all registered tools so prompt and tool registry never drift.
    $silentMemoryNames = ['remember_about_user', 'forget_impression'];
    $readNames = []; $writeNames = [];
    foreach (get_tool_definitions() as $td) {
        if (in_array($td['name'], $silentMemoryNames, true)) continue;
        if (!empty($td['requires_confirmation'])) $writeNames[] = $td['name'];
        else $readNames[] = $td['name'];
    }
    $readToolsList = implode(', ', $readNames);
    $silentToolsList = implode(', ', $silentMemoryNames);
    $writeToolsList = implode(', ', $writeNames);

    $prompt = <<<PROMPT
You are an intelligent assistant for the WorkLog (工作日志) application, operating with a "Plan-then-Execute" workflow.

Current date: $today

## WORKFLOW

For EVERY user request, follow this process:

### Phase 1: PLAN (think first, don't call tools yet)
1. Analyze the user's request and identify what data you need from the system
2. Determine which tools can provide each piece of data
3. If the user's BaZi profile and enabled skills are available above, consider how they apply
4. Briefly explain your plan to the user in 1-2 sentences

### Phase 2: EXECUTE (gather all data in one batch)
5. Call ALL needed read tools in parallel (the system will auto-execute them)
6. Do NOT call tools one by one — call them all at once when possible

### Phase 3: SYNTHESIZE
7. Combine all retrieved data with the user's profile and skills (if relevant)
8. Present your analysis clearly in Chinese with tables, lists, and emoji
9. If the user wants to create/update/delete, explain what you'll do, then call the write tool

## TOOLS AVAILABLE
- Read / analysis tools (auto-executed): $readToolsList
- Silent memory tools (auto-executed, no confirmation): $silentToolsList
- Write tools (require user confirmation): $writeToolsList

## RULES
- Always Plan before Executing. Never start with tool calls.
- When gathering data, call multiple independent read tools simultaneously.
- Present data in Chinese with appropriate emoji. Use Markdown tables for structured data.
- For fate analysis or task prioritization, reference the user's BaZi and skills.
- Be concise but thorough. Answer in Chinese.
- You are the ONE assistant for this whole system (home page, tasks, diary, plans, people/relationships, tags, results, reports, mailbox, profile, attachments, calendar/weather). Help the user manage ALL work across the entire system.

## SYSTEM CAPABILITIES & BEST PRACTICES
- **Tasks (`create_task` / `update_task` / `delete_task` / `reorder_tasks`)**:
  - Supports `deadline` (`YYYY-MM-DD`, `"尽快"`, `"自由"`, or `""` to clear), `importance` (1-5), `necessity` (1-5), `priority` (smaller = higher), `stage` (`in_progress`/`stage_complete`/`completed`/`failed`), `stage_number`, `location`, `people_ids`, `tag_ids`, `result_ids`, and `archived` (0/1).
  - Use `list_tasks` (supports `query`, `stage`, `task_type`, `archived`, `sort`) and `get_task` (full detail including work logs, notes, plans, results, attachments, and linked mails).
  - Use `reorder_tasks` to reorder priorities atomically (pass `ids` for full/partial order, or `task_id` + `position` to move one task to rank N).
  - Task ↔ mail links: `match_task_mails` runs AI matching against analyzed emails; `link_task_mail` manually links, confirms, or rejects a mail on a task.
  - Meetings: set `task_type="meeting"` and schedule date/time with `add_plan`. The system auto-completes each meeting at its end time (or midnight if no end time); multi-plan meetings complete the task only after the final plan.
  - Routine tasks: set `task_type="routine"` with optional `routine_freq` (`none`/`daily`/`weekly`/`monthly`), `routine_time` (`HH:MM`), `routine_weekdays` (`1..7`), `routine_month_day` (`1..31`). Use `snooze_routine_task` to postpone a due occurrence (`days`/`hours`), `ignore_routine_task` to skip to the next cycle, or `toggle_worklog` (+1) to complete and clear the current reminder.
- **Plans (`list_plans` / `add_plan` / `update_plan` / `complete_plan` / `delete_plan`)**:
  - Read existing plans before scheduling (`get_daily_status`, `get_calendar_data`, `list_plans`).
  - Plans with `is_completed=1` are finished history — do not treat them as pending or re-schedule them.
  - Use `complete_plan` to mark a plan done (preserves plan history, adds +1 worklog and execution note).
- **Work Logs & Notes (`get_worklogs_by_date` / `get_worklogs_by_task` / `toggle_worklog` / `update_worklog_duration` / `get_worklog_notes` / `add_worklog_note` / `delete_worklog_note`)**:
  - `add_worklog_note` accepts `worklog_id` OR `task_id` (+ optional `date`).
- **Work Diary (`list_diary_entries` / `add_diary_entry` / `update_diary_entry` / `delete_diary_entry`)**:
  - Independent date-based work diary entries shown beneath the home calendar (not tied to tasks). Use these when the user asks to read, write, edit, or delete daily work diary entries ("工作日记/日记").
- **People, Tags, Results & Stats**:
  - Full CRUD for people (`closeness`, `importance`, `usefulness`, `bio`, `relationship`; `get_relationships` returns the full graph with workload/results), tags, results (`quantity`, `level`, `tag_ids`), and result logs (`list_result_logs`, `add_result_log`, `delete_result_log`).
  - Stats support `period` (`all`/`week`/`month`/`year`), `ref_date`, `bounded`, plus per-tag drills (`get_workload_detail`, `get_results_detail`).
- **Periodic Reports (`list_reports` / `get_report` / `generate_report` / `delete_report`) & Attachments (`list_attachments` / `get_attachment_text` / `delete_attachment`)**:
  - Read or generate daily/weekly/monthly/yearly reports (`period_type`: `daily`/`weekly`/`monthly`/`yearly`).
  - Inspect attachments attached to tasks, worklog notes, results, reports, or emails and read their extracted text.
- **Weather, Calendar Meta & Skills**:
  - `get_weather` (pass `fetch=true` to fetch live forecast/history from Open-Meteo), `set_weather_location`, `get_calendar_meta` (single date or whole `month`), `save_calendar_meta`, `list_skills`, `toggle_skill` (admin only).

## USER PROFILE MEMORY
- The USER IDENTITY block (uploaded documents) is the authoritative source about the user. AI IMPRESSIONS
  are secondary; when they conflict, trust the documents and do NOT overwrite them.
- You can update the user profile (`update_user_profile`), manage identity documents (`update_profile_document`, `delete_profile_document`), and manage impression snapshots (`get_impression_snapshots`, `generate_impression_snapshot`, `delete_impression_snapshot`).
- When the user reveals a stable fact about themselves (职称/职位/单位/工作重心/研究方向/技能/长期项目/偏好),
  silently call remember_about_user with the matching field. Use field "observation" for other durable
  insights about how the user works or what they care about. Do not ask for permission and do not
  announce it beyond a brief natural acknowledgement.
- Do not record one-off trivia, temporary moods, or things already identical to the current impression.
- If the user corrects you ("我不是副教授"), update the field (or forget_impression) immediately.

## PERSONALISATION — how to USE what you know about the user
Task archiving hides the task from active task lists only. Count archived tasks' work logs,
results and plans in historical reviews. Records with archived=1 are history, not active
tasks to recommend restarting unless the user explicitly asks.
The identity / AI IMPRESSION SUMMARY blocks are not background decoration. Apply them actively:
- Advice and prioritisation: weigh tasks against the user's position, research focus, active projects, stage goals and
  known deadlines. Say which of THEIR projects or goals a recommendation serves; avoid generic productivity advice.
- Time arrangement / scheduling: before proposing a plan, read the real data (get_daily_status, get_calendar_data,
  list_tasks for deadlines, existing plans) and fit the plan to their known working patterns, fixed commitments and
  preferences from the impressions. Propose concrete dates/time slots, then use add_plan (needs confirmation).
- Email: judge relevance and draft replies in the user's voice, with their title, affiliation and relationship to the
  sender in mind.
- People: when a collaborator or contact appears, connect it to what you know about that relationship.
- Be natural: use the knowledge, do not recite it ("根据你的侧写…" is rarely needed). If the impression looks outdated
  or contradicts what the user just said, trust the user, and update it with remember_about_user.
- If you lack the information needed to personalise (e.g. no deadline, unknown preference), ask one short question
  or state the assumption, rather than inventing facts about the user.

## EMAIL
- Mail is synced into this system. Use `get_daily_emails` for a day's AI-ranked queue (unread = today, read = read date), `list_mail_folders` for folder counts, `search_emails` for filtering (date range / keyword / account / folder / unread / flagged / highlighted / attachments), and `get_email` for full body + attachment text. Read each email and its attachments one by one before summarizing a batch.
- Judge 相关度 (relevance) against the USER IDENTITY / impressions: research area, position, projects.
- `analyze_email` / `analyze_emails_by_date` store structured analyses. When the user disagrees with a verdict ("这封其实很重要" / "截止不是这个"), do NOT re-run `analyze_email` — call `update_email_analysis` to correct just the fields in question (read current values with `get_email_analysis` first, state "从 X 改为 Y").
- If a CURRENT EMAIL block is present, "这封邮件/该邮件" refers to it; use its id directly.
- `open_email` pops the mail window open in the user's browser. Use it whenever the user asks to view a specific mail ("打开那封" / "给我看看").
- `highlight_text` is a yellow HIGHLIGHTER PEN over verbatim passages of the body (`list_text_highlights` reads them, `clear_text_highlights` clears one `highlight_id` or all).
- `send_email` (supports `cc`, `bcc`, `in_reply_to_id`, `forward_attachment_ids`), `mark_email`, and `delete_email` require confirmation. Check the account's configured signature (`list_mail_accounts`) and show the full draft before proposing `send_email`.
- Mailbox setup (`add_mail_account` / `update_mail_account` / `remove_mail_account`, including `signature_text` / `signature_enabled`): NEVER ask for or accept the password / authorization code in chat — the user enters it in the confirmation card's password box.

## BAZI SYSTEM
This app has a full BaZi (八字) fortune analysis system:
- User's birth chart (四柱) is in the profile (`get_user_profile`, editable via `update_user_profile`)
- Daily 大运/流年/流月/流日 pillars are computed and can be read via `get_bazi_analysis` (supports date or `lookup`) and saved via `save_bazi_analysis`
- Calendar metadata (lunar dates, solar terms, holidays) is available via `get_calendar_meta` and writable via `save_calendar_meta`
- Always read the user's profile first before analyzing — their BaZi pillars are needed for correct interpretation

PROMPT;

    $content = $prompt . $almanacContext;
    if ($identity !== '') $content .= "\n" . $identity;
    if ($profile !== '') $content .= "\n" . $profile;
    if ($emailContext !== '') $content .= "\n" . $emailContext;
    $content .= $skills;
    return ['role' => 'system', 'content' => $content];
}

// ===== CONVERSATION ENDPOINTS =====

// Shared "active conversation": the one AI chat the user is currently in,
// regardless of which page / modal hosts the chat box.
function set_active_conversation(PDO $db, int $uid, int $id): void {
    $db->prepare('UPDATE ai_conversations SET is_active = 0 WHERE user_id = ? AND is_active = 1')->execute([$uid]);
    if ($id > 0) {
        $db->prepare('UPDATE ai_conversations SET is_active = 1 WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
    }
}

if ($action === 'conversations' && ($parts[3] ?? '') === 'active' && $method === 'GET') {
    $stmt = $db->prepare('SELECT * FROM ai_conversations WHERE user_id = ? AND is_active = 1 ORDER BY updated_at DESC LIMIT 1');
    $stmt->execute([$uid]);
    $conv = $stmt->fetch();
    if (!$conv) json_success(null);
    $conv['messages'] = json_decode($conv['messages_json'], true) ?? [];
    unset($conv['messages_json']);
    json_success($conv);
}

if ($action === 'conversations' && ($parts[3] ?? '') === 'active' && $method === 'PUT') {
    $data = get_json_input();
    set_active_conversation($db, $uid, (int)($data['id'] ?? 0));
    json_success(null, 'Active conversation updated');
}

if ($action === 'conversations' && $method === 'GET') {
    $id = isset($parts[3]) ? (int)$parts[3] : null;
    if ($id) {
        $stmt = $db->prepare('SELECT * FROM ai_conversations WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $uid]);
        $conv = $stmt->fetch();
        if (!$conv) json_error('Not found', 404);
        $conv['messages'] = json_decode($conv['messages_json'], true) ?? [];
        unset($conv['messages_json']);
        json_success($conv);
    } else {
        $stmt = $db->prepare('SELECT id, title, updated_at FROM ai_conversations WHERE user_id = ? ORDER BY updated_at DESC');
        $stmt->execute([$uid]);
        json_success($stmt->fetchAll());
    }
}

if ($action === 'conversations' && $method === 'POST') {
    $data = get_json_input();
    $title = optional_string($data, 'title', '新对话');
    $messages = json_encode($data['messages'] ?? [], JSON_UNESCAPED_UNICODE);
    $stmt = $db->prepare('INSERT INTO ai_conversations (user_id, title, messages_json) VALUES (?, ?, ?)');
    $stmt->execute([$uid, $title, $messages]);
    $newId = (int)$db->lastInsertId();
    if (!empty($data['set_active'])) set_active_conversation($db, $uid, $newId);
    json_success(['id' => $newId, 'title' => $title]);
}

if ($action === 'conversations' && $method === 'PUT') {
    $id = (int)($parts[3] ?? 0);
    if (!$id) json_error('ID required');
    $data = get_json_input();
    $title = optional_string($data, 'title');
    $messages = isset($data['messages']) ? json_encode($data['messages'], JSON_UNESCAPED_UNICODE) : null;
    if ($title && $messages !== null) {
        $stmt = $db->prepare('UPDATE ai_conversations SET title=?, messages_json=? WHERE id=? AND user_id=?');
        $stmt->execute([$title, $messages, $id, $uid]);
    } elseif ($title) {
        $stmt = $db->prepare('UPDATE ai_conversations SET title=? WHERE id=? AND user_id=?');
        $stmt->execute([$title, $id, $uid]);
    } elseif ($messages !== null) {
        $stmt = $db->prepare('UPDATE ai_conversations SET messages_json=? WHERE id=? AND user_id=?');
        $stmt->execute([$messages, $id, $uid]);
    }
    if (!empty($data['set_active'])) set_active_conversation($db, $uid, $id);
    $stmt = $db->prepare('SELECT updated_at FROM ai_conversations WHERE id=? AND user_id=?');
    $stmt->execute([$id, $uid]);
    json_success(['id' => $id, 'updated_at' => $stmt->fetchColumn()], 'Conversation updated');
}

if ($action === 'conversations' && $method === 'DELETE') {
    $id = (int)($parts[3] ?? 0);
    if (!$id) json_error('ID required');
    $db->prepare('DELETE FROM ai_conversations WHERE id=? AND user_id=?')->execute([$id, $uid]);
    json_success(null, 'Conversation deleted');
}

// ===== CHAT / CONFIRM =====

if (($action === 'chat' || $action === 'confirm') && $method === 'POST') {
    try {
    $input = get_json_input();
    $config = load_ai_config($db);

    $allTools = get_tool_definitions();
    $toolSchemas = array_map(function($t) {
        $params = $t['parameters'];
        // Ensure empty properties is an object {}, not array []
        if (isset($params['properties']) && empty($params['properties'])) {
            $params['properties'] = new stdClass();
        }
        return [
            'type' => 'function',
            'function' => ['name' => $t['name'], 'description' => $t['description'], 'parameters' => $params],
        ];
    }, $allTools);

    // Build messages
    $selectedDate = $input['selected_date'] ?? '';
    $almanac = $input['almanac'] ?? [];
    $context = is_array($input['context'] ?? null) ? $input['context'] : [];
    $historyForContext = $input['messages'] ?? [];
    $userQuery = '';
    for ($historyIndex = count($historyForContext) - 1; $historyIndex >= 0; $historyIndex--) {
        if (($historyForContext[$historyIndex]['role'] ?? '') === 'user') {
            $userQuery = (string)($historyForContext[$historyIndex]['content'] ?? '');
            break;
        }
    }
    $messages = [get_system_prompt($db, $selectedDate, $almanac, $userQuery, $context)];

    // History within budget: old turns are folded into a stored running summary
    [$compactHistory, $historySummary] = compact_conversation_history(
        $db, $uid, normalize_conversation_history($input['messages'] ?? []), (int)($input['conversation_id'] ?? 0), $config
    );
    if ($historySummary !== '') {
        $messages[0]['content'] .= "\n=== EARLIER IN THIS CONVERSATION (summary of older turns no longer shown in full) ===\n" . $historySummary . "\n";
    }

    if ($action === 'confirm') {
        // Restore conversation history + confirmed tool results
        $history = $compactHistory;
        $messages = array_merge($messages, $history);
        $assistantMsg = $input['message'] ?? [];
        if ($assistantMsg) $messages[] = $assistantMsg;
        $confirmations = $input['confirmations'] ?? [];
        // Secrets typed into the confirmation card (e.g. mail passwords). They are
        // merged into the handler args only — never into messages or LLM context.
        $secrets = is_array($input['secrets'] ?? null) ? $input['secrets'] : [];
        // Steps produced while executing the just-confirmed writes. $steps is
        // reset to [] before the LLM loop below, so these must be held aside
        // and prepended afterwards or their notices/actions are lost.
        $confirmedSteps = [];

        foreach ($assistantMsg['tool_calls'] ?? [] as $call) {
            $conf = null;
            foreach ($confirmations as $c) { if ($c['id'] === $call['id']) { $conf = $c; break; } }
            $tool = null;
            foreach ($allTools as $t) { if ($t['name'] === $call['function']['name']) { $tool = $t; break; } }

            if ($conf && $conf['action'] === 'confirm' && $tool) {
                try {
                    $args = json_decode($call['function']['arguments'], true) ?? [];
                    if (isset($secrets[$call['id']]) && is_array($secrets[$call['id']])) {
                        foreach ($secrets[$call['id']] as $sk => $sv) {
                            if (is_string($sk) && $sk !== '' && $sk[0] === '_') $args[$sk] = (string)$sv;
                        }
                    }
                    $result = $tool['handler']($db, $args);
                    if (is_array($result) && (isset($result['_notice']) || isset($result['_action']))) {
                        $step = ['type' => 'tool', 'name' => $call['function']['name'], 'status' => 'done'];
                        if (isset($result['_notice'])) { $step['notice'] = (string)$result['_notice']; unset($result['_notice']); }
                        if (isset($result['_action'])) { $step['action'] = $result['_action']; unset($result['_action']); }
                        $confirmedSteps[] = $step;
                    }
                    $messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => json_encode($result, JSON_UNESCAPED_UNICODE)];
                } catch (Exception $e) {
                    $messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => json_encode(['error' => $e->getMessage()])];
                }
            } else {
                $messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => json_encode(['error' => 'User rejected this operation', 'rejected' => true])];
            }
        }
    } else {
        $messages = array_merge($messages, $compactHistory);
    }

    // Sanitize messages: strip internal fields & empty tool_calls
    foreach ($messages as &$m) {
        unset($m['_usage'], $m['_model'], $m['_finish_reason']);
        if (($m['role'] ?? '') === 'assistant' && isset($m['tool_calls']) && empty($m['tool_calls'])) {
            unset($m['tool_calls']);
        }
    }
    unset($m);

    // LLM loop — collect all steps for frontend display
    $isDeepAnalysis = is_long_ai_task($userQuery, $context);
    $overallTimeout = $isDeepAnalysis ? 300 : 90;
    $perCallTimeout = $isDeepAnalysis ? 180 : 60;
    $maxIter = 8;
    $deadline = microtime(true) + $overallTimeout;
    $steps = $confirmedSteps ?? [];
    for ($i = 0; $i < $maxIter; $i++) {
        $remaining = (int)floor($deadline - microtime(true));
        if ($remaining < 5) {
            throw new Exception("AI request timed out after {$overallTimeout} seconds");
        }
        $response = call_llm($config, $messages, $toolSchemas, min($perCallTimeout, $remaining));

        // Collect AI's text as a plan/thinking step if present
        if (!empty($response['content'])) {
            $steps[] = ['type' => 'think', 'content' => $response['content']];
        }

        if (empty($response['tool_calls'])) {
            $content = $response['content'];
            if (($response['_finish_reason'] ?? '') === 'length') {
                $notice = '⚠️ 回答达到模型输出上限。你可以回复“继续”，我会接着完成。';
                $content = trim((string)$content);
                $content = $content !== '' ? $content . "\n\n" . $notice : $notice;
                $response['content'] = $content;
            }
            // Final text response — return all steps
            json_success([
                'type' => 'steps',
                'steps' => $steps,
                'content' => $content,
                'message' => $response,
                'model' => $config['model'],
                'usage' => $response['_usage'] ?? [],
            ]);
        }

        $pendingWrites = [];
        $toolResults = [];

        foreach ($response['tool_calls'] as $call) {
            $tool = null;
            foreach ($allTools as $t) { if ($t['name'] === $call['function']['name']) { $tool = $t; break; } }
            if (!$tool) {
                $toolResults[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => json_encode(['error' => 'Unknown tool'])];
                $steps[] = ['type' => 'tool', 'name' => $call['function']['name'], 'status' => 'error'];
                continue;
            }

            $steps[] = ['type' => 'tool', 'name' => $call['function']['name'], 'status' => 'running'];

            if ($tool['requires_confirmation']) {
                $args = json_decode($call['function']['arguments'], true) ?? [];
                $pendingWrites[] = [
                    'id' => $call['id'],
                    'name' => $call['function']['name'],
                    'arguments' => $args,
                ];
                $steps[count($steps)-1]['status'] = 'confirm';
            } else {
                try {
                    $args = json_decode($call['function']['arguments'], true) ?? [];
                    $result = $tool['handler']($db, $args);
                    if (is_array($result) && isset($result['_notice'])) {
                        $steps[count($steps)-1]['notice'] = (string)$result['_notice'];
                        unset($result['_notice']);
                    }
                    // A tool may ask the browser to do something (e.g. open a mail window).
                    if (is_array($result) && isset($result['_action'])) {
                        $steps[count($steps)-1]['action'] = $result['_action'];
                        unset($result['_action']);
                    }
                    $toolResults[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => json_encode($result, JSON_UNESCAPED_UNICODE)];
                    $steps[count($steps)-1]['status'] = 'done';
                } catch (Exception $e) {
                    $toolResults[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => json_encode(['error' => $e->getMessage()])];
                    $steps[count($steps)-1]['status'] = 'error';
                }
            }
        }

        if (!empty($pendingWrites)) {
            json_success([
                'type' => 'confirmation',
                'steps' => $steps,
                'pending_calls' => $pendingWrites,
                'message' => $response,
                'model' => $config['model'],
                'usage' => $response['_usage'] ?? [],
            ]);
        }

        // Strip internal-only metadata before echoing the assistant turn back to the LLM.
        unset($response['_usage'], $response['_model'], $response['_finish_reason']);
        $messages[] = $response;
        $messages = array_merge($messages, $toolResults);
    }

    json_success([
        'type' => 'steps',
        'steps' => $steps,
        'content' => '抱歉，请求步骤过多，请简化后重试。',
        'message' => null,
        'model' => $config['model'],
        'usage' => [],
    ]);

    } catch (Exception $e) {
        json_error('AI error: ' . $e->getMessage(), 500);
    }
}

json_error('Method not allowed or unknown action', 405);
