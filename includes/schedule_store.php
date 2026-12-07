<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/schedule.php';

function schedule_db(): PDO {
    static $db;
    if ($db) return $db;
    $db = get_db();
    // Install this additive migration on first use for existing databases.
    $db->exec("CREATE TABLE IF NOT EXISTS schedule_events (
        id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
        title VARCHAR(200) NOT NULL,
        kind VARCHAR(10) NOT NULL,
        timezone VARCHAR(64) NOT NULL,
        starts_at DATETIME NOT NULL,
        duration_minutes SMALLINT UNSIGNED NOT NULL,
        reminders JSON NOT NULL,
        meeting_url VARCHAR(2000) NULL,
        location VARCHAR(2000) NULL,
        repeat_rule VARCHAR(10) NOT NULL,
        repeat_until DATE NULL,
        revision INT UNSIGNED NOT NULL DEFAULT 1,
        deleted TINYINT(1) NOT NULL DEFAULT 0,
        updated_at DATETIME NOT NULL,
        INDEX schedule_range (deleted, starts_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!$db->query("SHOW COLUMNS FROM schedule_events LIKE 'location'")->fetch()) {
        try {
            $db->exec('ALTER TABLE schedule_events ADD COLUMN location VARCHAR(2000) NULL AFTER meeting_url');
        } catch (PDOException $error) {
            // Multiple PHP workers may see the old table before one adds the column.
            if ((int)($error->errorInfo[1] ?? 0) !== 1060) throw $error;
        }
    }
    return $db;
}

function schedule_find(PDO $db, string $id, bool $includeDeleted = false): ?array {
    $stmt = $db->prepare('SELECT * FROM schedule_events WHERE id = ?' . ($includeDeleted ? '' : ' AND deleted = 0'));
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function schedule_list(PDO $db, DateTimeImmutable $from, DateTimeImmutable $to, bool $summaryOnly = false): array {
    $earliest = $from->setTimezone(schedule_utc())->modify('-24 hours');
    $query = $db->prepare(
        "SELECT * FROM schedule_events WHERE deleted = 0 AND starts_at < ?
         AND ((repeat_rule = 'none' AND starts_at >= ?) OR (repeat_rule <> 'none' AND repeat_until >= ?))"
    );
    $query->execute([
        $to->setTimezone(schedule_utc())->format('Y-m-d H:i:s'),
        $earliest->format('Y-m-d H:i:s'),
        min($earliest->setTimezone(schedule_zone(SCHEDULE_PRIMARY))->format('Y-m-d'), $earliest->setTimezone(schedule_zone(SCHEDULE_SECONDARY))->format('Y-m-d')),
    ]);
    $events = [];
    $occurrences = [];
    foreach ($query->fetchAll() as $row) {
        $instances = schedule_occurrences($row, $from, $to);
        if (!$instances) continue;
        $events[$row['id']] = $summaryOnly ? ['title' => $row['title'], 'kind' => $row['kind']] : schedule_serialize($row);
        foreach ($instances as [$start, $finish]) {
            $occurrences[] = [
                'id' => $row['id'], 'start' => $start->setTimezone(schedule_utc())->format(DATE_ATOM),
                'end' => $finish->setTimezone(schedule_utc())->format(DATE_ATOM),
            ];
        }
    }
    usort($occurrences, static fn($a, $b) => [$a['start'], $a['id']] <=> [$b['start'], $b['id']]);
    return ['events' => (object)$events, 'occurrences' => $occurrences];
}
