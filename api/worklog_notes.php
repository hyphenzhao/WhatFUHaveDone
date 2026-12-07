<?php
/**
 * Worklog Notes API
 *
 * GET    /api/worklog_notes?worklog_id=N — list notes for a worklog
 * POST   /api/worklog_notes              — add note { worklog_id, content }
 * PUT    /api/worklog_notes/{id}         — update note { content }
 * DELETE /api/worklog_notes/{id}          — delete note
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/response.php';
require_once __DIR__ . '/../includes/helpers.php';

$method = get_method();
$parts = get_path_parts();
$db = get_db();

if ($method === 'GET') {
    $worklog_id = (int)($_GET['worklog_id'] ?? 0);
    $latest_all = isset($_GET['latest_all']);

    if ($latest_all) {
        // Return the single most recent note per task (across all worklogs)
        $sql = "SELECT wl.task_id, wn.content as latest_note
                FROM worklog_notes wn
                JOIN work_logs wl ON wn.worklog_id = wl.id
                WHERE wn.id IN (
                    SELECT MAX(wn2.id) FROM worklog_notes wn2
                    JOIN work_logs wl2 ON wn2.worklog_id = wl2.id
                    GROUP BY wl2.task_id
                )
                ORDER BY wn.created_at DESC";
        json_success($db->query($sql)->fetchAll());
    } elseif ($worklog_id) {
        $stmt = $db->prepare('SELECT * FROM worklog_notes WHERE worklog_id = ? ORDER BY created_at ASC');
        $stmt->execute([$worklog_id]);
        json_success($stmt->fetchAll());
    } else {
        json_error('worklog_id or latest_all required');
    }
}

if ($method === 'POST') {
    $data = get_json_input();
    $worklog_id = (int)($data['worklog_id'] ?? 0);
    $content = trim(optional_string($data, 'content'));
    if (!$worklog_id || !$content) json_error('worklog_id and content required');
    $stmt = $db->prepare('INSERT INTO worklog_notes (worklog_id, content) VALUES (?, ?)');
    $stmt->execute([$worklog_id, $content]);
    json_success(['id' => (int)$db->lastInsertId(), 'content' => $content], 'Note added');
}

if ($method === 'PUT') {
    $id = (int)($parts[2] ?? 0);
    $data = get_json_input();
    $content = trim(optional_string($data, 'content'));
    if (!$id || !$content) json_error('ID and content required');

    $stmt = $db->prepare('UPDATE worklog_notes SET content = ? WHERE id = ?');
    $stmt->execute([$content, $id]);
    json_success(['id' => $id, 'content' => $content], 'Note updated');
}

if ($method === 'DELETE') {
    $id = (int)($parts[2] ?? 0);
    if (!$id) json_error('ID required');
    $db->prepare('DELETE FROM worklog_notes WHERE id = ?')->execute([$id]);
    json_success(null, 'Note deleted');
}

json_error('Method not allowed', 405);
