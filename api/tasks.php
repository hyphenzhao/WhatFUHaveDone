<?php
/**
 * Tasks API — CRUD + stage changes + people/tag/result association
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/response.php';
require_once __DIR__ . '/../includes/helpers.php';

$method = get_method();
$db = get_db();

// Helpers
function ensure_task_sort_order(PDO $db): void {
    $stmt = $db->query("SHOW COLUMNS FROM tasks LIKE 'sort_order'");
    if (!$stmt->fetch()) {
        $db->exec('ALTER TABLE tasks ADD COLUMN sort_order INT NOT NULL DEFAULT 0 AFTER stage_number');
        $db->exec('UPDATE tasks SET sort_order = id WHERE sort_order = 0');
    }
}

ensure_task_sort_order($db);

function attach_people(PDO $db, int $task_id, array $people_ids): void {
    $db->prepare('DELETE FROM task_people WHERE task_id = ?')->execute([$task_id]);
    $stmt = $db->prepare('INSERT INTO task_people (task_id, people_id) VALUES (?, ?)');
    foreach ($people_ids as $pid) $stmt->execute([$task_id, (int)$pid]);
}
function attach_task_tags(PDO $db, int $task_id, array $tag_ids): void {
    $db->prepare('DELETE FROM task_tags WHERE task_id = ?')->execute([$task_id]);
    $stmt = $db->prepare('INSERT INTO task_tags (task_id, tag_id) VALUES (?, ?)');
    foreach ($tag_ids as $tid) $stmt->execute([$task_id, (int)$tid]);
}
function attach_results(PDO $db, int $task_id, array $result_ids): void {
    $db->prepare('DELETE FROM task_results WHERE task_id = ?')->execute([$task_id]);
    $stmt = $db->prepare('INSERT INTO task_results (task_id, result_id) VALUES (?, ?)');
    foreach ($result_ids as $rid) $stmt->execute([$task_id, (int)$rid]);
}
function get_task_full(PDO $db, int $id): ?array {
    $stmt = $db->prepare('SELECT * FROM tasks WHERE id = ?');
    $stmt->execute([$id]);
    $task = $stmt->fetch();
    if (!$task) return null;

    // People
    $stmt = $db->prepare('SELECT p.* FROM people p JOIN task_people tp ON p.id = tp.people_id WHERE tp.task_id = ?');
    $stmt->execute([$id]);
    $task['people'] = $stmt->fetchAll();

    // Tags
    $stmt = $db->prepare('SELECT t.* FROM tags t JOIN task_tags tt ON t.id = tt.tag_id WHERE tt.task_id = ?');
    $stmt->execute([$id]);
    $task['tags'] = $stmt->fetchAll();

    // Results
    $stmt = $db->prepare('SELECT r.* FROM results r JOIN task_results tr ON r.id = tr.result_id WHERE tr.task_id = ?');
    $stmt->execute([$id]);
    $task['results'] = $stmt->fetchAll();

    return $task;
}

// PUT /api/tasks/reorder — persist the order of all tasks in one stage
$parts = get_path_parts();
if ($method === 'PUT' && ($parts[2] ?? '') === 'reorder') {
    $data = get_json_input();
    $stage = optional_string($data, 'stage');
    $ordered_ids = array_values(array_unique(array_map('intval', optional_array($data, 'ordered_ids'))));
    $valid_stages = ['in_progress', 'stage_complete', 'completed', 'failed'];
    if (!in_array($stage, $valid_stages, true)) json_error('Invalid stage');
    if (!$ordered_ids) json_error('ordered_ids is required');

    $placeholders = implode(',', array_fill(0, count($ordered_ids), '?'));
    $check = $db->prepare("SELECT id FROM tasks WHERE archived = 0 AND stage = ? AND id IN ($placeholders)");
    $check->execute(array_merge([$stage], $ordered_ids));
    if (count($check->fetchAll()) !== count($ordered_ids)) json_error('Task list contains an invalid task');

    $db->beginTransaction();
    try {
        $update = $db->prepare('UPDATE tasks SET sort_order = ? WHERE id = ? AND stage = ? AND archived = 0');
        foreach ($ordered_ids as $position => $task_id) {
            $update->execute([$position + 1, $task_id, $stage]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    json_success(['ordered_ids' => $ordered_ids], 'Task order updated');
}

// GET /api/tasks[/{id}]
if ($method === 'GET') {
    $id = isset($parts[2]) ? (int)$parts[2] : null;

    if ($id) {
        $task = get_task_full($db, $id);
        if (!$task) json_error('Not found', 404);
        json_success($task);
    } else {
        $archived = isset($_GET['archived']) ? (int)$_GET['archived'] : 0;
        $stage = $_GET['stage'] ?? null;
        $sql = 'SELECT * FROM tasks WHERE archived = ?';
        $params = [$archived];
        if ($stage) {
            $sql .= ' AND stage = ?';
            $params[] = $stage;
        }
        $sql .= ' ORDER BY CASE WHEN sort_order = 0 THEN 1 ELSE 0 END, sort_order ASC, updated_at DESC';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $tasks = $stmt->fetchAll();
        foreach ($tasks as &$t) {
            $stmtP = $db->prepare('SELECT p.* FROM people p JOIN task_people tp ON p.id = tp.people_id WHERE tp.task_id = ?');
            $stmtP->execute([$t['id']]);
            $t['people'] = $stmtP->fetchAll();
            $stmt2 = $db->prepare('SELECT t.* FROM tags t JOIN task_tags tt ON t.id = tt.tag_id WHERE tt.task_id = ?');
            $stmt2->execute([$t['id']]);
            $t['tags'] = $stmt2->fetchAll();
            $stmt3 = $db->prepare('SELECT r.* FROM results r JOIN task_results tr ON r.id = tr.result_id WHERE tr.task_id = ?');
            $stmt3->execute([$t['id']]);
            $t['results'] = $stmt3->fetchAll();
        }
        json_success($tasks);
    }
}

// POST /api/tasks — create
if ($method === 'POST') {
    $data = get_json_input();
    $name = optional_string($data, 'name');
    if (!$name) json_error('Name is required');

    $stmt = $db->prepare('INSERT INTO tasks (name, description, stage, stage_number, sort_order) SELECT ?, ?, ?, ?, COALESCE(MAX(sort_order), 0) + 1 FROM tasks WHERE stage = ? AND archived = 0');
    $stage = optional_string($data, 'stage', 'in_progress');
    $stmt->execute([
        $name,
        optional_string($data, 'description'),
        $stage,
        optional_int($data, 'stage_number', 1),
        $stage,
    ]);
    $id = $db->lastInsertId();

    if (isset($data['people_ids'])) attach_people($db, $id, optional_array($data, 'people_ids'));
    if (isset($data['tag_ids'])) attach_task_tags($db, $id, optional_array($data, 'tag_ids'));
    if (isset($data['result_ids'])) attach_results($db, $id, optional_array($data, 'result_ids'));

    json_success(get_task_full($db, $id), 'Task created');
}

// PUT /api/tasks/{id} — update (partial updates supported)
if ($method === 'PUT') {
    $id = isset($parts[2]) ? (int)$parts[2] : 0;
    if (!$id) json_error('ID required');

    $data = get_json_input();
    if (array_key_exists('stage', $data) && !array_key_exists('sort_order', $data)) {
        $new_stage = optional_string($data, 'stage', 'in_progress');
        $current = $db->prepare('SELECT stage FROM tasks WHERE id = ?');
        $current->execute([$id]);
        if ($current->fetchColumn() !== $new_stage) {
            $next = $db->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM tasks WHERE stage = ? AND archived = 0');
            $next->execute([$new_stage]);
            $data['sort_order'] = (int)$next->fetchColumn();
        }
    }
    $fields = [];
    $params = [];
    foreach (['name', 'description', 'stage', 'stage_number', 'sort_order', 'archived'] as $f) {
        if (array_key_exists($f, $data)) {
            $fields[] = "$f = ?";
            if ($f === 'stage_number' || $f === 'sort_order') $params[] = optional_int($data, $f, $f === 'stage_number' ? 1 : 0);
            elseif ($f === 'archived') $params[] = (int)$data[$f];
            else $params[] = optional_string($data, $f, $f === 'stage' ? 'in_progress' : '');
        }
    }
    if ($fields) {
        $params[] = $id;
        $db->prepare('UPDATE tasks SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
    }

    if (isset($data['people_ids'])) attach_people($db, $id, optional_array($data, 'people_ids'));
    if (isset($data['tag_ids'])) attach_task_tags($db, $id, optional_array($data, 'tag_ids'));
    if (isset($data['result_ids'])) attach_results($db, $id, optional_array($data, 'result_ids'));

    json_success(get_task_full($db, $id), 'Task updated');
}

// DELETE /api/tasks/{id} — hard delete
if ($method === 'DELETE') {
    $id = isset($parts[2]) ? (int)$parts[2] : 0;
    if (!$id) json_error('ID required');

    $db->prepare('DELETE FROM tasks WHERE id = ?')->execute([$id]);
    json_success(null, 'Task deleted permanently');
}

json_error('Method not allowed', 405);
