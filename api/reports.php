<?php
/**
 * Periodic Reports API — daily / weekly / monthly / yearly.
 *
 * GET    /api/reports                 — list saved reports (metadata only)
 * GET    /api/reports/{id}            — get one full report (content_md + stats)
 * POST   /api/reports                 — generate/regenerate { period_type, period_key, note }
 * DELETE /api/reports/{id}            — delete a saved report
 *
 * A report = computed stats tables (real data) + an AI narrative that also
 * references text extracted from files attached to the period's notes/results
 * and to the report itself (entity_type='report').
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/response.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/attachments_util.php';
require_once __DIR__ . '/../includes/reports_service.php';
require_once __DIR__ . '/../includes/auth.php';

$method = get_method();
$parts  = get_path_parts();
$db     = get_db();
$uid    = current_user_id();

// ---------- list / get ----------
if ($method === 'GET') {
    $id = isset($parts[2]) ? (int)$parts[2] : 0;
    if ($id) {
        $stmt = $db->prepare('SELECT * FROM reports WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $uid]);
        $r = $stmt->fetch();
        if (!$r) json_error('Not found', 404);
        // attachment count for this report
        $cs = $db->prepare('SELECT COUNT(*) FROM attachments WHERE entity_type = "report" AND entity_id = ? AND user_id = ?');
        $cs->execute([$id, $uid]);
        $r['attachment_count'] = (int)$cs->fetchColumn();
        json_success($r);
    }

    // Lookup by period (normalizes the key). Returns {exists:false, ...computed} if none yet.
    if (isset($_GET['period_type'], $_GET['period_key'])) {
        $pt = (string)$_GET['period_type'];
        if (!in_array($pt, ['daily', 'weekly', 'monthly', 'yearly'], true)) json_error('bad period_type');
        [$pk, $start, $end, $title] = compute_period($pt, (string)$_GET['period_key']);
        $st = $db->prepare('SELECT * FROM reports WHERE period_type = ? AND period_key = ? AND user_id = ?');
        $st->execute([$pt, $pk, $uid]);
        $r = $st->fetch();
        if ($r) {
            $cs = $db->prepare('SELECT COUNT(*) FROM attachments WHERE entity_type = "report" AND entity_id = ? AND user_id = ?');
            $cs->execute([$r['id'], $uid]);
            $r['attachment_count'] = (int)$cs->fetchColumn();
            $r['exists'] = true;
            json_success($r);
        }
        json_success(['exists' => false, 'period_type' => $pt, 'period_key' => $pk, 'period_start' => $start, 'period_end' => $end, 'title' => $title]);
    }

    $stmt = $db->prepare('SELECT id, period_type, period_key, period_start, period_end, title, model, created_at, updated_at FROM reports WHERE user_id = ? ORDER BY period_start DESC, id DESC');
    $stmt->execute([$uid]);
    json_success($stmt->fetchAll());
}

// ---------- delete ----------
if ($method === 'DELETE') {
    $id = isset($parts[2]) ? (int)$parts[2] : 0;
    if (!$id) json_error('ID required');
    $chk = $db->prepare('SELECT 1 FROM reports WHERE id = ? AND user_id = ?');
    $chk->execute([$id, $uid]);
    if (!$chk->fetchColumn()) json_error('Not found', 404);
    // Clean up this report's reference attachments (rows + files on disk).
    delete_attachments($db, 'report', [$id]);
    $db->prepare('DELETE FROM reports WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
    json_success(null, '报告已删除');
}

// ---------- generate ----------
if ($method === 'POST') {
    $data        = get_json_input();
    $period_type = optional_string($data, 'period_type');
    $period_in   = optional_string($data, 'period_key');
    $note        = optional_string($data, 'note');
    try {
        $report = reports_generate($db, $uid, $period_type, $period_in, $note);
    } catch (InvalidArgumentException $e) {
        json_error($e->getMessage());
    }
    $aiError = $report['ai_error'] ?? '';
    json_success($report, $aiError ? '报告已生成（AI 部分失败）' : '报告已生成');
}

json_error('Method not allowed', 405);
