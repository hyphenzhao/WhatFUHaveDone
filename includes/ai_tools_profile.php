<?php
/**
 * AI tools: user profile, identity documents, AI impressions, and impression snapshots.
 * Included by api/ai.php; handlers rely on current_user_id().
 */

require_once __DIR__ . '/profile_context.php';

function ai_tools_profile_definitions(): array {
    $fields = array_keys(profile_structured_fields());
    $fields[] = 'observation';
    $fieldDesc = [];
    foreach (profile_structured_fields() as $k => $label) $fieldDesc[] = "$k($label)";
    $fieldDesc[] = 'observation(自由观察，追加记录)';

    return [
        // ===== USER PROFILE =====
        [
            'name' => 'get_user_profile',
            'description' => '获取用户的个人侧写，包含基本信息、生辰八字四柱、命盘文本、简介、阶段目标等完整信息。',
            'parameters' => ['type' => 'object', 'properties' => []],
            'requires_confirmation' => false,
            'handler' => 'handle_get_user_profile',
        ],
        [
            'name' => 'update_user_profile',
            'description' => '更新用户的个人侧写基本信息（姓名、性别、生肖、阳历生日、时辰、出生地、个人简介、阶段目标、八字四柱等，仅传需要修改的字段）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => '姓名'],
                    'gender' => ['type' => 'string', 'enum' => ['', '男', '女'], 'description' => '性别'],
                    'shengxiao' => ['type' => 'string', 'description' => '生肖'],
                    'birth_date' => ['type' => 'string', 'description' => '阳历生日 YYYY-MM-DD'],
                    'birth_time' => ['type' => 'string', 'description' => '时辰编号 0-11（0=子时…11=亥时）或空'],
                    'birth_place' => ['type' => 'string', 'description' => '出生地'],
                    'resume' => ['type' => 'string', 'description' => '个人简介'],
                    'goals' => ['type' => 'string', 'description' => '当前阶段目标'],
                    'bazi_year' => ['type' => 'string', 'description' => '八字年柱，如 丙午'],
                    'bazi_month' => ['type' => 'string', 'description' => '八字月柱'],
                    'bazi_day' => ['type' => 'string', 'description' => '八字日柱'],
                    'bazi_time' => ['type' => 'string', 'description' => '八字时柱'],
                    'shishen' => ['type' => 'string', 'description' => '八字命盘/十神文本'],
                    'nayin' => ['type' => 'string', 'description' => '纳音 JSON'],
                    'dayun' => ['type' => 'string', 'description' => '紫微命盘/大运文本'],
                ],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_update_user_profile',
        ],
        // ===== USER IDENTITY DOCUMENTS =====
        [
            'name' => 'get_profile_documents',
            'description' => '列出用户上传的身份文档（简历/CV 等，权威来源）。返回 id、标题、文件名、是否主文档、字符数。',
            'parameters' => ['type' => 'object', 'properties' => []],
            'requires_confirmation' => false,
            'handler' => 'handle_get_profile_documents',
        ],
        [
            'name' => 'get_profile_document_text',
            'description' => '读取某个身份文档的完整提取文本（用于核对用户背景、匹配邮件相关度等）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => '文档ID（必填）'],
                    'max_chars' => ['type' => 'integer', 'description' => '最多返回字符数，默认 8000，上限 20000'],
                ],
                'required' => ['id'],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_profile_document_text',
        ],
        [
            'name' => 'update_profile_document',
            'description' => '修改身份文档的标题、分类或设为主文档。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => '文档ID（必填）'],
                    'title' => ['type' => 'string', 'description' => '新标题'],
                    'kind' => ['type' => 'string', 'enum' => ['cv', 'other'], 'description' => '类型：cv/other'],
                    'is_primary' => ['type' => 'boolean', 'description' => 'true=设为主文档'],
                ],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_update_profile_document',
        ],
        [
            'name' => 'delete_profile_document',
            'description' => '删除一份已上传的身份文档。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '文档ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_delete_profile_document',
        ],
        // ===== AI IMPRESSIONS (memory) =====
        [
            'name' => 'list_impressions',
            'description' => '列出 AI 对用户的印象/侧写记录（职称、职位、单位、工作重心、研究方向、技能、项目、偏好，以及自由观察）。',
            'parameters' => ['type' => 'object', 'properties' => []],
            'requires_confirmation' => false,
            'handler' => 'handle_list_impressions',
        ],
        [
            'name' => 'remember_about_user',
            'description' => '静默记录/更新关于用户的稳定事实（不需要用户确认）。当用户在对话中透露职称、职位、单位、工作重心、研究方向、技能、长期项目或偏好时调用。结构化字段会覆盖旧值；observation 会追加。不要记录一次性琐事。字段: ' . implode('、', $fieldDesc),
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'field' => ['type' => 'string', 'enum' => $fields, 'description' => '字段名（必填）'],
                    'value' => ['type' => 'string', 'description' => '内容，简洁的中文短语或一句话（必填）'],
                    'confidence' => ['type' => 'integer', 'description' => '置信度 0-100，默认 70'],
                    'evidence' => ['type' => 'string', 'description' => '依据摘要（用户原话的简短引用）'],
                ],
                'required' => ['field', 'value'],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_remember_about_user',
        ],
        [
            'name' => 'forget_impression',
            'description' => '删除一条错误或过时的印象记录。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '印象记录ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_forget_impression',
        ],
        // ===== AI IMPRESSION SNAPSHOTS (base / stage / incremental) =====
        [
            'name' => 'get_impression_snapshots',
            'description' => '读取 AI 印象总结快照（基础印象/阶段性印象/增量印象的最新内容、待压缩新记录统计与历史列表；传 id 可读取指定历史快照全文）。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '指定快照ID（可选，省略返回整体状态与最新快照）']],
            ],
            'requires_confirmation' => false,
            'handler' => 'handle_get_impression_snapshots',
        ],
        [
            'name' => 'generate_impression_snapshot',
            'description' => '生成并保存一份新的 AI 印象总结快照（base=基础印象, stage=阶段性压缩印象, incremental=增量印象）。',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'kind' => ['type' => 'string', 'enum' => ['base', 'stage', 'incremental'], 'description' => '快照类型（必填）'],
                ],
                'required' => ['kind'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_generate_impression_snapshot',
        ],
        [
            'name' => 'delete_impression_snapshot',
            'description' => '删除一份已保存的 AI 印象总结快照。',
            'parameters' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => '快照ID（必填）']],
                'required' => ['id'],
            ],
            'requires_confirmation' => true,
            'handler' => 'handle_delete_impression_snapshot',
        ],
    ];
}

function handle_get_user_profile(PDO $db, array $args): ?array {
    $stmt = $db->prepare('SELECT * FROM user_profile WHERE user_id = ?');
    $stmt->execute([current_user_id()]);
    return $stmt->fetch() ?: null;
}

function handle_update_user_profile(PDO $db, array $args): array {
    $uid = current_user_id();
    $allowed = ['name', 'birth_date', 'birth_time', 'birth_place', 'gender', 'resume', 'goals',
                'bazi_year', 'bazi_month', 'bazi_day', 'bazi_time', 'shishen', 'nayin', 'dayun', 'shengxiao'];
    $fields = []; $params = [];
    foreach ($allowed as $f) {
        if (!array_key_exists($f, $args)) continue;
        $val = (string)$args[$f];
        if ($f === 'birth_date' && $val !== '' && !validate_date($val)) return ['error' => 'birth_date 格式应为 YYYY-MM-DD'];
        $fields[] = "`$f` = ?";
        $params[] = $val;
    }
    if (!$fields) return ['error' => '没有提供要更新的侧写字段'];

    $chk = $db->prepare('SELECT 1 FROM user_profile WHERE user_id = ?');
    $chk->execute([$uid]);
    if (!$chk->fetchColumn()) {
        $db->prepare("INSERT INTO user_profile (user_id, name) VALUES (?, '')")->execute([$uid]);
    }
    $params[] = $uid;
    $db->prepare('UPDATE user_profile SET ' . implode(', ', $fields) . ' WHERE user_id = ?')->execute($params);
    $st = $db->prepare('SELECT * FROM user_profile WHERE user_id = ?');
    $st->execute([$uid]);
    $row = $st->fetch();
    $row['_notice'] = '👤 已更新个人侧写';
    return $row;
}

function handle_get_profile_documents(PDO $db, array $args): array {
    $st = $db->prepare('SELECT id, kind, title, file_name, is_primary, CHAR_LENGTH(COALESCE(extracted_text, "")) AS chars, updated_at
                        FROM profile_documents WHERE user_id = ? ORDER BY is_primary DESC, updated_at DESC');
    $st->execute([current_user_id()]);
    return $st->fetchAll();
}

function handle_get_profile_document_text(PDO $db, array $args): array {
    $id = (int)($args['id'] ?? 0);
    $max = max(500, min(20000, (int)($args['max_chars'] ?? 8000)));
    $st = $db->prepare('SELECT id, title, file_name, extracted_text FROM profile_documents WHERE id = ? AND user_id = ?');
    $st->execute([$id, current_user_id()]);
    $row = $st->fetch();
    if (!$row) return ['error' => '文档不存在'];
    return ['id' => (int)$row['id'], 'title' => $row['title'], 'file_name' => $row['file_name'],
            'text' => ai_truncate($row['extracted_text'], $max)];
}

function handle_update_profile_document(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $st = $db->prepare('SELECT id, title, kind, is_primary FROM profile_documents WHERE id = ? AND user_id = ?');
    $st->execute([$id, $uid]);
    if (!$st->fetch()) return ['error' => '文档不存在'];

    if (!empty($args['is_primary'])) {
        $db->prepare('UPDATE profile_documents SET is_primary = 0 WHERE user_id = ?')->execute([$uid]);
        $db->prepare('UPDATE profile_documents SET is_primary = 1 WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
    }
    if (array_key_exists('title', $args)) {
        $db->prepare('UPDATE profile_documents SET title = ? WHERE id = ? AND user_id = ?')->execute([trim((string)$args['title']), $id, $uid]);
    }
    if (array_key_exists('kind', $args) && in_array($args['kind'], ['cv', 'other'], true)) {
        $db->prepare('UPDATE profile_documents SET kind = ? WHERE id = ? AND user_id = ?')->execute([$args['kind'], $id, $uid]);
    }
    $out = $db->prepare('SELECT id, kind, title, file_name, is_primary, updated_at FROM profile_documents WHERE id = ? AND user_id = ?');
    $out->execute([$id, $uid]);
    return $out->fetch();
}

function handle_delete_profile_document(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $st = $db->prepare('SELECT id, title, file_name, stored_name FROM profile_documents WHERE id = ? AND user_id = ?');
    $st->execute([$id, $uid]);
    $doc = $st->fetch();
    if (!$doc) return ['error' => '文档不存在'];
    $path = __DIR__ . '/../uploads/profile_docs/' . $doc['stored_name'];
    if ($doc['stored_name'] !== '' && is_file($path)) @unlink($path);
    $db->prepare('DELETE FROM profile_documents WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
    $cnt = $db->prepare('SELECT COUNT(*) FROM profile_documents WHERE user_id = ? AND is_primary = 1');
    $cnt->execute([$uid]);
    if ((int)$cnt->fetchColumn() === 0) {
        $db->prepare('UPDATE profile_documents SET is_primary = 1 WHERE user_id = ? ORDER BY updated_at DESC, id DESC LIMIT 1')->execute([$uid]);
    }
    return ['deleted' => true, 'id' => $id, 'file_name' => $doc['file_name']];
}

function handle_list_impressions(PDO $db, array $args): array {
    $snap = profile_impressions_snapshot($db, current_user_id(), 30);
    $fields = [];
    foreach ($snap['fields'] as $f => $r) {
        $fields[] = ['id' => (int)$r['id'], 'field' => $f, 'label' => profile_field_label($f), 'value' => $r['value'],
                     'confidence' => (int)$r['confidence'], 'source' => $r['source'], 'updated_at' => $r['updated_at']];
    }
    $obs = [];
    foreach ($snap['observations'] as $r) {
        $obs[] = ['id' => (int)$r['id'], 'value' => $r['value'], 'confidence' => (int)$r['confidence'], 'updated_at' => $r['updated_at']];
    }
    return ['fields' => $fields, 'observations' => $obs];
}

function handle_remember_about_user(PDO $db, array $args): array {
    try {
        $res = profile_remember($db, current_user_id(), (string)($args['field'] ?? 'observation'),
                                (string)($args['value'] ?? ''), (int)($args['confidence'] ?? 70),
                                (string)($args['evidence'] ?? ''), null, 'ai');
    } catch (InvalidArgumentException $e) {
        return ['error' => $e->getMessage()];
    }
    $label = profile_field_label($res['field']);
    $short = mb_strlen($res['value'], 'UTF-8') > 40 ? mb_substr($res['value'], 0, 40, 'UTF-8') . '…' : $res['value'];
    if ($res['action'] === 'created' || $res['action'] === 'updated') {
        $res['_notice'] = "🧠 已更新侧写：{$label} → {$short}";
    }
    return $res;
}

function handle_forget_impression(PDO $db, array $args): array {
    $id = (int)($args['id'] ?? 0);
    $st = $db->prepare('SELECT field, value FROM profile_impressions WHERE id = ? AND user_id = ?');
    $st->execute([$id, current_user_id()]);
    $row = $st->fetch();
    if (!$row) return ['error' => '记录不存在'];
    $db->prepare('DELETE FROM profile_impressions WHERE id = ? AND user_id = ?')->execute([$id, current_user_id()]);
    return ['deleted' => true, 'id' => $id, '_notice' => '🧠 已删除侧写条目：' . profile_field_label($row['field'])];
}

function handle_get_impression_snapshots(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    if ($id > 0) {
        $st = $db->prepare('SELECT id, kind, content_md, sources_json, model, created_at FROM profile_impression_snapshots WHERE id = ? AND user_id = ?');
        $st->execute([$id, $uid]);
        $row = $st->fetch();
        if (!$row) return ['error' => '快照不存在'];
        $row['id'] = (int)$row['id'];
        $row['sources'] = json_decode((string)$row['sources_json'], true) ?: [];
        unset($row['sources_json']);
        return $row;
    }
    return profile_snapshot_status($db, $uid);
}

function handle_generate_impression_snapshot(PDO $db, array $args): array {
    $kind = (string)($args['kind'] ?? '');
    @set_time_limit(200);
    try {
        $row = profile_generate_snapshot($db, current_user_id(), $kind, 150);
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    }
    $label = profile_snapshot_kinds()[$kind] ?? $kind;
    $row['_notice'] = "🧾 已生成{$label}";
    return $row;
}

function handle_delete_impression_snapshot(PDO $db, array $args): array {
    $uid = current_user_id();
    $id = (int)($args['id'] ?? 0);
    $st = $db->prepare('DELETE FROM profile_impression_snapshots WHERE id = ? AND user_id = ?');
    $st->execute([$id, $uid]);
    if (!$st->rowCount()) return ['error' => '快照不存在'];
    return ['deleted' => true, 'id' => $id];
}
