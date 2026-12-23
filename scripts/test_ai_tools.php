<?php
/**
 * Comprehensive AI Assistant tools tests.
 *   php scripts/test_ai_tools.php --unit   # schema, protocol, JS UI sync & pure helper checks (no DB)
 *   php scripts/test_ai_tools.php          # unit + DB integration checks (disposable users, cleaned up)
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$testUid = 0;
$testIsAdmin = false;
function current_user_id(): int { global $testUid; return $testUid; }
function is_admin(): bool { global $testIsAdmin; return $testIsAdmin; }

require_once __DIR__ . '/../includes/ai_tools_registry.php';

$unitOnly = in_array('--unit', $argv, true);
$checks = 0;
function ait_check(bool $ok, string $msg): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL: ' . $msg);
    $checks++;
}

// ===== 1. Schema, Registry, Protocol & Frontend Consistency Unit Checks =====
$tools = ai_all_tool_definitions();
ait_check(count($tools) >= 85 && count($tools) <= 128, 'tool count within provider limit (got ' . count($tools) . ')');

$byName = [];
foreach ($tools as $t) {
    $name = $t['name'] ?? '';
    ait_check(is_string($name) && preg_match('/^[a-z][a-z0-9_]{1,63}$/', $name) === 1, "valid tool name: $name");
    ait_check(!isset($byName[$name]), "unique tool name: $name");
    $byName[$name] = $t;
    ait_check(is_string($t['description'] ?? null) && trim($t['description']) !== '', "non-empty description: $name");
    ait_check(is_bool($t['requires_confirmation'] ?? null), "boolean requires_confirmation: $name");
    ait_check(is_string($t['handler'] ?? null) && function_exists($t['handler']), "handler exists: {$t['handler']}");
    $params = $t['parameters'] ?? null;
    ait_check(is_array($params) && ($params['type'] ?? '') === 'object' && isset($params['properties']) && is_array($params['properties']), "valid object schema: $name");
    foreach ($params['required'] ?? [] as $req) {
        ait_check(array_key_exists($req, $params['properties']), "required field '$req' defined in properties of $name");
    }
    foreach ($params['properties'] as $pName => $pSpec) {
        ait_check(isset($pSpec['type']), "property $name.$pName has type");
        if ($pSpec['type'] === 'array') {
            ait_check(isset($pSpec['items']) && is_array($pSpec['items']), "array property $name.$pName has items");
        }
        if (isset($pSpec['enum'])) {
            ait_check(is_array($pSpec['enum']) && count($pSpec['enum']) > 0, "enum non-empty on $name.$pName");
        }
    }
}

// Verify key task fields that were previously missing (deadline, importance, necessity, priority, result_ids)
foreach (['create_task', 'update_task'] as $tn) {
    $props = $byName[$tn]['parameters']['properties'];
    foreach (['deadline', 'priority', 'importance', 'necessity', 'stage_number', 'location', 'task_type', 'routine_freq', 'routine_time', 'routine_weekdays', 'routine_month_day', 'people_ids', 'tag_ids', 'result_ids'] as $field) {
        ait_check(array_key_exists($field, $props), "$tn exposes $field");
    }
}
// Verify stats tools expose period/ref_date/bounded
foreach (['get_workload_stats', 'get_results_stats'] as $tn) {
    $props = $byName[$tn]['parameters']['properties'];
    foreach (['period', 'ref_date', 'bounded'] as $field) {
        ait_check(array_key_exists($field, $props), "$tn exposes $field");
    }
}
// Verify all major new tool groups exist
foreach ([
    'reorder_tasks', 'snooze_routine_task', 'ignore_routine_task', 'match_task_mails', 'link_task_mail',
    'list_plans', 'update_plan', 'complete_plan', 'delete_plan',
    'get_worklogs_by_task', 'delete_worklog_note',
    'list_diary_entries', 'add_diary_entry', 'update_diary_entry', 'delete_diary_entry',
    'delete_person', 'delete_tag',
    'get_result', 'create_result', 'update_result', 'delete_result', 'list_result_logs', 'delete_result_log',
    'get_workload_detail', 'get_results_detail',
    'list_reports', 'get_report', 'generate_report', 'delete_report',
    'list_attachments', 'get_attachment_text', 'delete_attachment',
    'set_weather_location', 'save_calendar_meta', 'list_skills', 'toggle_skill',
    'update_user_profile', 'update_profile_document', 'delete_profile_document',
    'get_impression_snapshots', 'generate_impression_snapshot', 'delete_impression_snapshot',
    'list_mail_folders', 'get_daily_emails', 'delete_email',
] as $expectedTool) {
    ait_check(isset($byName[$expectedTool]), "tool registered: $expectedTool");
}

// Verify wire-format serialization for DeepSeek, OpenAI, and Anthropic
$toolSchemas = array_map(function ($t) {
    $params = $t['parameters'];
    if (isset($params['properties']) && empty($params['properties'])) $params['properties'] = new stdClass();
    return ['type' => 'function', 'function' => ['name' => $t['name'], 'description' => $t['description'], 'parameters' => $params]];
}, $tools);
$sampleMsgs = [['role' => 'system', 'content' => 'sys'], ['role' => 'user', 'content' => 'hi']];
foreach ([
    ['provider' => 'deepseek', 'endpoint' => 'https://api.deepseek.com/v1', 'model' => 'deepseek-chat', 'api_key' => 'k'],
    ['provider' => 'openai', 'endpoint' => 'https://api.openai.com/v1', 'model' => 'gpt-5', 'api_key' => 'k'],
    ['provider' => 'anthropic', 'endpoint' => 'https://api.anthropic.com/v1', 'model' => 'claude-sonnet-4-5', 'api_key' => 'k'],
] as $cfg) {
    $req = ai_build_request($cfg, $sampleMsgs, $toolSchemas);
    $encoded = json_encode($req['body'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    ait_check(is_string($encoded) && strlen($encoded) > 1000, "serializes cleanly for {$cfg['provider']}");
    if ($cfg['provider'] === 'anthropic') {
        ait_check(count($req['body']['tools']) === count($tools), 'anthropic receives all tools');
    }
}

// Cross-check frontend assets/js/ai-assistant.js labels & icons
$js = file_get_contents(__DIR__ . '/../assets/js/ai-assistant.js');
ait_check(is_string($js) && $js !== '', 'readable assets/js/ai-assistant.js');
preg_match('/_toolIcons:\s*\{(.*?)\n\s*\},/s', $js, $mIcons);
preg_match('/_toolNames:\s*\{(.*?)\n\s*\},/s', $js, $mNames);
preg_match('/const names = \{(.*?)\n\s*\};/s', $js, $mSteps);
ait_check(!empty($mIcons[1]) && !empty($mNames[1]) && !empty($mSteps[1]), 'parsed frontend tool maps');
foreach ($tools as $t) {
    $n = $t['name'];
    ait_check(preg_match('/\b' . preg_quote($n, '/') . '\s*:/', $mSteps[1]) === 1, "frontend _showStep names has $n");
    if ($t['requires_confirmation']) {
        ait_check(preg_match('/\b' . preg_quote($n, '/') . '\s*:/', $mIcons[1]) === 1, "frontend _toolIcons has $n");
        ait_check(preg_match('/\b' . preg_quote($n, '/') . '\s*:/', $mNames[1]) === 1, "frontend _toolNames has $n");
    }
}

// Validation helper unit tests
ait_check(ai_validate_deadline('') === '', 'empty deadline valid');
ait_check(ai_validate_deadline('尽快') === '尽快', 'ASAP deadline valid');
ait_check(ai_validate_deadline('自由') === '自由', 'free deadline valid');
ait_check(ai_validate_deadline('2026-12-31') === '2026-12-31', 'ISO date deadline valid');
ait_check(ai_validate_deadline('2026-02-30') === null, 'impossible date deadline rejected');
ait_check(ai_validate_deadline('next friday') === null, 'freeform string deadline rejected');
ait_check(ai_validate_hhmm('') && ai_validate_hhmm('09:30') && ai_validate_hhmm('23:59') && !ai_validate_hhmm('24:00') && !ai_validate_hhmm('9:00'), 'time validation');
ait_check(ai_diary_normalize_content("  hello\r\nworld ") === "hello\nworld", 'diary content normalization');
ait_check(ai_diary_normalize_content("   \n\t ") === null && ai_diary_normalize_content(str_repeat('字', 10001)) === null, 'diary content validation');

if ($unitOnly) {
    $schemaBytes = strlen(json_encode($toolSchemas, JSON_UNESCAPED_UNICODE));
    echo "PASS: $checks AI tool unit/schema/UI-sync checks (" . count($tools) . " tools, {$schemaBytes} bytes schema)\n";
    exit(0);
}

// ===== 2. Database Integration Checks =====
require_once __DIR__ . '/../includes/db.php';
$db = get_db();
$users = [];

function ait_insert(string $table, array $data): int {
    global $db;
    $s = $db->prepare('INSERT INTO ' . $table . ' (' . implode(',', array_keys($data)) . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')');
    $s->execute(array_values($data));
    return (int)$db->lastInsertId();
}

try {
    $uid = ait_insert('users', ['username' => 'aitool_test_' . bin2hex(random_bytes(8)), 'password_hash' => 'not-a-login']);
    $users[] = $uid;
    $other = ait_insert('users', ['username' => 'aitool_other_' . bin2hex(random_bytes(8)), 'password_hash' => 'not-a-login']);
    $users[] = $other;
    $testUid = $uid;
    $testIsAdmin = false;

    // People (incl. closeness + is_me protection) + Relationships
    $meId = ait_insert('people', ['user_id' => $uid, 'name' => '测试本人', 'relationship' => '本人', 'is_me' => 1]);
    $p = handle_create_person($db, ['name' => '合作教授', 'relationship' => '导师', 'bio' => 'AI方向', 'importance' => 5, 'usefulness' => 4, 'closeness' => 4]);
    ait_check((int)$p['closeness'] === 4 && (int)$p['importance'] === 5, 'create_person stores closeness');
    $pid = (int)$p['id'];
    ait_check(isset(handle_update_person($db, ['id' => $meId, 'archived' => 1])['error']), 'cannot archive is_me');
    ait_check(isset(handle_delete_person($db, ['id' => $meId])['error']), 'cannot delete is_me');

    // Tags
    $tg = handle_create_tag($db, ['name' => '基金申报', 'color' => '#10B981']);
    $tgId = (int)$tg['id'];
    ait_check($tg['name'] === '基金申报', 'create_tag');

    // Results
    $res = handle_create_result($db, ['name' => '青年基金申请书', 'quantity' => 1, 'level' => '国家级', 'tag_ids' => [$tgId]]);
    $resId = (int)$res['id'];
    ait_check($res['level'] === '国家级' && count($res['tags']) === 1, 'create_result with tags');
    $resUpd = handle_update_result($db, ['id' => $resId, 'quantity' => 2, 'level' => '国家级重点']);
    ait_check((int)$resUpd['quantity'] === 2 && $resUpd['level'] === '国家级重点', 'update_result');

    // Tasks with deadline, importance, necessity, priority, people, tags, results
    $t1 = handle_create_task($db, [
        'name' => '撰写基金本子', 'description' => '第一稿', 'deadline' => '2026-12-31',
        'importance' => 5, 'necessity' => 5, 'location' => '实验室302',
        'people_ids' => [$pid], 'tag_ids' => [$tgId], 'result_ids' => [$resId],
    ]);
    ait_check($t1['deadline'] === '2026-12-31' && (int)$t1['importance'] === 5 && (int)$t1['necessity'] === 5 && count($t1['results']) === 1, 'create_task sets deadline/importance/necessity/results');
    $t1Id = (int)$t1['id'];
    ait_check(isset(handle_create_task($db, ['name' => '坏日期', 'deadline' => '2026-02-30'])['error']), 'create_task rejects invalid deadline');

    $t2 = handle_create_task($db, ['name' => '每周组会', 'task_type' => 'routine', 'routine_freq' => 'weekly', 'routine_time' => '10:00', 'routine_weekdays' => [1, 3], 'deadline' => '尽快']);
    $t2Id = (int)$t2['id'];
    ait_check($t2['deadline'] === '尽快' && $t2['routine_weekdays'] === '1,3', 'create_task routine + ASAP deadline');

    $t3 = handle_create_task($db, ['name' => '自由探索任务', 'deadline' => '自由']);
    $t3Id = (int)$t3['id'];

    // list_tasks returns deadline, tags, people, query filter
    $listed = handle_list_tasks($db, ['query' => '基金']);
    ait_check(count($listed) === 1 && $listed[0]['deadline'] === '2026-12-31' && count($listed[0]['tags']) === 1, 'list_tasks returns deadline/tags and filters by query');

    // update_task deadline + stage_changed_at
    $t1Upd = handle_update_task($db, ['id' => $t1Id, 'deadline' => '2027-01-15', 'stage' => 'stage_complete', 'stage_number' => 2]);
    ait_check($t1Upd['deadline'] === '2027-01-15' && !empty($t1Upd['stage_changed_at']) && (int)$t1Upd['stage_number'] === 2, 'update_task updates deadline and stage_changed_at');
    $t1Cleared = handle_update_task($db, ['id' => $t1Id, 'deadline' => '', 'stage' => 'in_progress']);
    ait_check($t1Cleared['deadline'] === '', 'update_task clears deadline');

    // reorder_tasks (subset + position)
    $re1 = handle_reorder_tasks($db, ['task_id' => $t3Id, 'position' => 1]);
    ait_check(!empty($re1['updated']) && $re1['ids'][0] === $t3Id, 'reorder_tasks moves task to position 1');
    $re2 = handle_reorder_tasks($db, ['ids' => [$t2Id, $t1Id]]);
    ait_check(!empty($re2['updated']) && $re2['ids'] === [$t3Id, $t2Id, $t1Id], 'reorder_tasks partial subset preserves unlisted slot');

    // routine snooze + ignore
    $snz = handle_snooze_routine_task($db, ['id' => $t2Id, 'days' => 1, 'hours' => 2]);
    ait_check(!empty($snz['snoozed']), 'snooze_routine_task');
    $ign = handle_ignore_routine_task($db, ['id' => $t2Id]);
    ait_check(!empty($ign['ignored']), 'ignore_routine_task');

    // Plans: add, list, update, complete, delete
    $today = today();
    $pl = handle_add_plan($db, ['task_id' => $t1Id, 'planned_date' => $today, 'plan_time' => '09:00', 'plan_end_time' => '11:00']);
    $plId = (int)$pl['id'];
    ait_check(count(handle_list_plans($db, ['task_id' => $t1Id])) === 1, 'list_plans');
    $plUpd = handle_update_plan($db, ['id' => $plId, 'plan_time' => '10:00', 'plan_end_time' => '12:00']);
    ait_check($plUpd['plan_time'] === '10:00' && $plUpd['plan_end_time'] === '12:00', 'update_plan');
    $plDone = handle_complete_plan($db, ['id' => $plId]);
    ait_check((int)$plDone['is_completed'] === 1 && $plDone['work_log_id'] > 0, 'complete_plan creates worklog');
    $pl2 = handle_add_plan($db, ['task_id' => $t1Id, 'planned_date' => $today]);
    ait_check(!empty(handle_delete_plan($db, ['id' => (int)$pl2['id']])['deleted']), 'delete_plan');

    // Worklogs + notes (by task_id + date, delete note)
    ait_check(count(handle_get_worklogs_by_task($db, ['task_id' => $t1Id])) === 1, 'get_worklogs_by_task');
    $noteAdd = handle_add_worklog_note($db, ['task_id' => $t1Id, 'date' => $today, 'content' => '完成引言初稿']);
    ait_check(!empty($noteAdd['id']), 'add_worklog_note via task_id+date');
    $taskNotes = handle_get_worklog_notes($db, ['task_id' => $t1Id]);
    ait_check(count($taskNotes) >= 2, 'get_worklog_notes via task_id');
    ait_check(!empty(handle_delete_worklog_note($db, ['id' => (int)$noteAdd['id']])['deleted']), 'delete_worklog_note');

    // Work Diary
    $d1 = handle_add_diary_entry($db, ['entry_date' => $today, 'content' => '今天思路很清晰']);
    $d1Id = (int)$d1['id'];
    ait_check($d1['content'] === '今天思路很清晰' && $d1['version'] === 1, 'add_diary_entry');
    $dList = handle_list_diary_entries($db, ['date' => $today]);
    ait_check($dList['total'] === 1, 'list_diary_entries');
    $dUpd = handle_update_diary_entry($db, ['id' => $d1Id, 'content' => '今天思路很清晰，完成了引言']);
    ait_check($dUpd['version'] === 2, 'update_diary_entry increments version');
    $dailyStatus = handle_get_daily_status($db, ['date' => $today]);
    ait_check(count($dailyStatus['diary_entries']) === 1, 'get_daily_status includes diary_entries');

    // Result logs + Stats + Relationships
    $rl = handle_add_result_log($db, ['task_id' => $t1Id, 'result_id' => $resId, 'date' => $today]);
    $rlId = (int)$rl['id'];
    ait_check(count(handle_list_result_logs($db, ['task_id' => $t1Id])) === 1, 'list_result_logs');
    ait_check(count(handle_get_workload_stats($db, ['period' => 'month', 'ref_date' => $today, 'bounded' => true])) === 1, 'get_workload_stats bounded');
    ait_check(count(handle_get_results_stats($db, ['period' => 'month', 'ref_date' => $today, 'bounded' => true])) === 1, 'get_results_stats bounded');
    ait_check(count(handle_get_workload_detail($db, ['tag_id' => $tgId])['tasks']) === 1, 'get_workload_detail');
    ait_check(count(handle_get_results_detail($db, ['tag_id' => $tgId])['results']) === 1, 'get_results_detail');
    $rel = handle_get_relationships($db, []);
    ait_check(count($rel['nodes']) === 2 && count($rel['edges']) === 1 && $rel['edges'][0]['workload'] === 1, 'get_relationships returns full graph');

    // get_task full detail
    $detail = handle_get_task($db, ['id' => $t1Id]);
    ait_check(isset($detail['work_logs'], $detail['work_log_stats'], $detail['plans'], $detail['result_logs'], $detail['attachments'], $detail['related_mails']), 'get_task returns complete detail');

    // Reports + Attachments
    $repId = ait_insert('reports', ['user_id' => $uid, 'period_type' => 'daily', 'period_key' => $today, 'period_start' => $today, 'period_end' => $today, 'title' => '测试日报', 'content_md' => '# 日报内容', 'stats_json' => '{}']);
    ait_check(count(handle_list_reports($db, ['period_type' => 'daily'])) === 1, 'list_reports');
    ait_check(handle_get_report($db, ['id' => $repId])['title'] === '测试日报', 'get_report by id');
    ait_check(handle_get_report($db, ['period_type' => 'daily', 'period_key' => $today])['id'] == $repId, 'get_report by period');
    $attId = ait_insert('attachments', ['user_id' => $uid, 'entity_type' => 'task', 'entity_id' => $t1Id, 'file_name' => 'spec.txt', 'stored_name' => '', 'mime' => 'text/plain', 'size' => 12, 'extracted_text' => '附件正文内容']);
    ait_check(count(handle_list_attachments($db, ['entity_type' => 'task', 'entity_id' => $t1Id])) === 1, 'list_attachments');
    ait_check(handle_get_attachment_text($db, ['id' => $attId])['text'] === '附件正文内容', 'get_attachment_text');
    ait_check(!empty(handle_delete_attachment($db, ['id' => $attId])['deleted']), 'delete_attachment');
    ait_check(!empty(handle_delete_report($db, ['id' => $repId])['deleted']), 'delete_report');

    // Profile docs & Impression snapshots
    $docId = ait_insert('profile_documents', ['user_id' => $uid, 'kind' => 'cv', 'title' => '旧简历', 'file_name' => 'cv.pdf', 'stored_name' => '', 'is_primary' => 0, 'extracted_text' => '研究员简历']);
    $docUpd = handle_update_profile_document($db, ['id' => $docId, 'title' => '2026简历', 'is_primary' => true]);
    ait_check($docUpd['title'] === '2026简历' && (int)$docUpd['is_primary'] === 1, 'update_profile_document');
    ait_check(!empty(handle_delete_profile_document($db, ['id' => $docId])['deleted']), 'delete_profile_document');
    $snapId = ait_insert('profile_impression_snapshots', ['user_id' => $uid, 'kind' => 'base', 'content_md' => '基础侧写测试', 'sources_json' => '{}']);
    ait_check(handle_get_impression_snapshots($db, ['id' => $snapId])['content_md'] === '基础侧写测试', 'get_impression_snapshots by id');
    ait_check(isset(handle_get_impression_snapshots($db, [])['latest']['base']), 'get_impression_snapshots status');
    ait_check(!empty(handle_delete_impression_snapshot($db, ['id' => $snapId])['deleted']), 'delete_impression_snapshot');

    // Mail folders, daily queue, search flagged/folder_id, single highlight removal, link_task_mail, delete_email
    $accId = ait_insert('mail_accounts', ['user_id' => $uid, 'name' => '工作邮', 'email' => 'test@example.invalid', 'signature_text' => '祝好', 'signature_enabled' => 1, 'enabled' => 1]);
    $fldId = ait_insert('mail_folders', ['user_id' => $uid, 'account_id' => $accId, 'path' => 'INBOX', 'display_name' => '收件箱', 'kind' => 'inbox']);
    $msgId = ait_insert('mail_messages', ['user_id' => $uid, 'account_id' => $accId, 'folder_id' => $fldId, 'uid' => 101, 'subject' => '基金通知', 'is_seen' => 0, 'is_flagged' => 1, 'body_text' => '第一句重点。第二句重点。']);
    $accs = handle_list_mail_accounts($db, []);
    ait_check(count($accs) === 1 && $accs[0]['signature_text'] === '祝好', 'list_mail_accounts includes signature');
    $flds = handle_list_mail_folders($db, ['account_id' => $accId]);
    ait_check(count($flds) === 1 && count($flds[0]['folders']) === 1, 'list_mail_folders');
    $dailyMail = handle_get_daily_emails($db, ['date' => $today]);
    ait_check($dailyMail['total'] === 1 && $dailyMail['unread'] === 1, 'get_daily_emails');
    $srch = handle_search_emails($db, ['folder_id' => $fldId, 'flagged_only' => true]);
    ait_check($srch['total'] === 1, 'search_emails flagged_only & folder_id');
    $h1 = ait_insert('mail_highlights', ['user_id' => $uid, 'message_id' => $msgId, 'snippet' => '第一句重点', 'source' => 'ai']);
    $h2 = ait_insert('mail_highlights', ['user_id' => $uid, 'message_id' => $msgId, 'snippet' => '第二句重点', 'source' => 'ai']);
    ait_check(handle_clear_text_highlights($db, ['id' => $msgId, 'highlight_id' => $h1])['removed'] === 1, 'clear single text highlight');
    ait_check(count(mail_get_highlights($db, $uid, $msgId)) === 1, 'other highlight remains');
    ait_check(handle_clear_text_highlights($db, ['id' => $msgId])['removed'] === 1, 'clear all text highlights');
    $lnk = handle_link_task_mail($db, ['task_id' => $t1Id, 'message_id' => $msgId, 'status' => 'confirmed', 'reason' => '通知邮件']);
    ait_check(!empty($lnk['ok']) && count($lnk['items']) === 1, 'link_task_mail confirmed');
    $delMail = handle_delete_email($db, ['id' => $msgId]);
    ait_check(!empty($delMail['deleted']), 'delete_email');

    // Profile + Calendar Meta + BaZi + Skills
    $prof = handle_update_user_profile($db, ['name' => '张研究员', 'goals' => '今年中青年基金']);
    ait_check($prof['name'] === '张研究员' && $prof['goals'] === '今年中青年基金', 'update_user_profile');
    ait_check(handle_save_calendar_meta($db, ['dates' => [['date' => '2099-01-01', 'holiday_name' => '元旦', 'is_holiday' => 1]]])['saved'] === 1, 'save_calendar_meta');
    ait_check(count(handle_get_calendar_meta($db, ['month' => '2099-01'])) >= 1, 'get_calendar_meta by month');
    $db->prepare("DELETE FROM calendar_meta WHERE date = '2099-01-01'")->execute();
    ait_check(!empty(handle_save_bazi_analysis($db, ['date' => $today, 'type' => 'liuri', 'gan_zhi' => '丙午', 'analysis' => '测试解析'])['saved']), 'save_bazi_analysis');
    $lk = handle_get_bazi_analysis($db, ['lookup' => 'liuri:丙午']);
    ait_check(isset($lk['liuri']) && $lk['liuri']['analysis'] === '测试解析', 'get_bazi_analysis lookup');
    ait_check(is_array(handle_list_skills($db, [])), 'list_skills');
    ait_check(isset(handle_toggle_skill($db, ['id' => 1, 'enabled' => true])['error']), 'non-admin toggle_skill rejected');

    // Cross-user isolation check
    $testUid = $other;
    ait_check(isset(handle_get_task($db, ['id' => $t1Id])['error']), 'cross-user get_task blocked');
    ait_check(isset(handle_update_diary_entry($db, ['id' => $d1Id, 'content' => 'hack'])['error']), 'cross-user update_diary_entry blocked');
    ait_check(isset(handle_delete_result_log($db, ['id' => $rlId])['error']), 'cross-user delete_result_log blocked');

    // Cleanup via delete handlers as original user
    $testUid = $uid;
    ait_check(!empty(handle_delete_diary_entry($db, ['id' => $d1Id])['deleted']), 'delete_diary_entry');
    ait_check(!empty(handle_delete_result_log($db, ['id' => $rlId])['deleted']), 'delete_result_log');
    ait_check(!empty(handle_delete_result($db, ['id' => $resId])['deleted']), 'delete_result');
    ait_check(!empty(handle_delete_task($db, ['id' => $t1Id])['deleted']), 'delete_task');
    ait_check(!empty(handle_delete_person($db, ['id' => $pid])['deleted']), 'delete_person');
    ait_check(!empty(handle_delete_tag($db, ['id' => $tgId])['deleted']), 'delete_tag');

    echo "PASS: $checks AI tool unit + DB integration checks\n";
} finally {
    foreach ($users as $id) {
        $db->prepare('DELETE FROM attachments WHERE user_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    }
}
