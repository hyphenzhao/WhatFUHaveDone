<?php
require_once __DIR__ . '/schedule_store.php';
require_once __DIR__ . '/schedule_calendar_provider.php';

function schedule_google_config(): ?array {
    $client = getenv('WORKLOG_GOOGLE_CLIENT_ID');
    $secret = getenv('WORKLOG_GOOGLE_CLIENT_SECRET');
    $redirect = getenv('WORKLOG_GOOGLE_REDIRECT_URI');
    $key = base64_decode((string)getenv('WORKLOG_CALENDAR_TOKEN_KEY'), true);
    if (!$client || !$secret || !$redirect || !is_string($key) || strlen($key) !== 32 || !extension_loaded('openssl') || !extension_loaded('curl')) return null;
    $url = parse_url($redirect);
    if (!$url || ($url['path'] ?? '') !== '/api/schedule_calendar/callback' || !isset($url['host'])
        || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) return null;
    $scheme = $url['scheme'] ?? '';
    $local = in_array($url['host'], ['127.0.0.1', 'localhost', '[::1]'], true);
    if ($scheme !== 'https' && !($local && $scheme === 'http')) return null;
    $owner = (string)getenv('WORKLOG_CALENDAR_OWNER');
    if (!$local && $owner === '') return null;
    $host = $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
    return compact('client', 'secret', 'redirect', 'key', 'host', 'local', 'scheme', 'owner') + ['origin' => $scheme . '://' . $host];
}

function schedule_calendar_access(array $config): bool {
    if (PHP_SAPI === 'cli') return true;
    if (strcasecmp($_SERVER['HTTP_HOST'] ?? '', $config['host']) !== 0) return false;
    return $config['local']
        ? in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        : $config['scheme'] === 'https' && hash_equals($config['owner'], (string)($_SERVER['REMOTE_USER'] ?? ''));
}

function schedule_calendar_db(): PDO {
    static $db;
    if ($db) return $db;
    $db = schedule_db();
    $db->exec("CREATE TABLE IF NOT EXISTS schedule_calendar_connections (
        provider VARCHAR(20) CHARACTER SET ascii PRIMARY KEY,
        calendar_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        encrypted_token VARBINARY(8192) NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS schedule_calendar_state (
        provider VARCHAR(20) CHARACTER SET ascii NOT NULL,
        calendar_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        event_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        synced_revision INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (provider, calendar_id, event_id),
        FOREIGN KEY (event_id) REFERENCES schedule_events(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return $db;
}

function schedule_google_connection(PDO $db): ?array {
    return $db->query("SELECT * FROM schedule_calendar_connections WHERE provider = 'google'")->fetch() ?: null;
}

function schedule_google_encrypt(string $token, array $config, string $calendar): string {
    $iv = random_bytes(12);
    $cipher = openssl_encrypt($token, 'aes-256-gcm', $config['key'], OPENSSL_RAW_DATA, $iv, $tag, 'worklog-google:' . $calendar);
    if ($cipher === false) throw new RuntimeException('无法加密 Google 凭据。');
    return $iv . $tag . $cipher;
}

function schedule_google_decrypt(string $cipher, array $config, string $calendar): string {
    if (strlen($cipher) < 29) throw new RuntimeException('保存的 Google 凭据无效。');
    $plain = openssl_decrypt(substr($cipher, 28), 'aes-256-gcm', $config['key'], OPENSSL_RAW_DATA,
        substr($cipher, 0, 12), substr($cipher, 12, 16), 'worklog-google:' . $calendar);
    if ($plain === false || $plain === '') throw new RuntimeException('无法读取 Google 凭据，请重新授权。');
    return $plain;
}

/** All destinations are fixed Google endpoints; exceptions never include response bodies or credentials. */
function schedule_google_http(string $method, string $url, ?array $data = null, ?string $token = null): array {
    $curl = curl_init($url);
    $headers = ['Accept: application/json'];
    if ($token !== null) $headers[] = 'Authorization: Bearer ' . $token;
    $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false];
    if ($data !== null) {
        $headers[] = 'Content-Type: ' . ($token === null ? 'application/x-www-form-urlencoded' : 'application/json');
        $options[CURLOPT_POSTFIELDS] = $token === null ? http_build_query($data) : json_encode($data, JSON_THROW_ON_ERROR);
    }
    $options[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($curl, $options);
    $body = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if ($body === false || !$status) throw new RuntimeException('无法连接 Google Calendar；可稍后重试。');
    return [$status, json_decode($body, true) ?: []];
}

function schedule_google_token(array $config, array $authorization): array {
    [$status, $body] = schedule_google_http('POST', 'https://oauth2.googleapis.com/token', [
        'client_id' => $config['client'], 'client_secret' => $config['secret'], ...$authorization,
    ]);
    if ($status !== 200 || empty($body['access_token']) || !is_string($body['access_token'])) {
        throw new RuntimeException('Google 授权失败或已过期，请重新连接。');
    }
    return $body;
}

function schedule_google_request(string $token): Closure {
    return static fn(string $verb, string $path, ?array $body = null) =>
        schedule_google_http($verb, 'https://www.googleapis.com/calendar/v3' . $path, $body, $token);
}

function schedule_google_target(?array $previous, Closure $request): string {
    if ($previous) {
        [$status, $item] = $request('GET', '/users/me/calendarList/' . rawurlencode($previous['calendar_id']));
        if ($status === 200 && ($item['accessRole'] ?? '') === 'owner') return $previous['calendar_id'];
        if ($status !== 404 && $status !== 410) throw new RuntimeException('无法验证之前使用的 WorkLog 日历。');
    }
    [$status, $calendar] = $request('POST', '/calendars', [
        'summary' => 'WorkLog · 智能日程', 'timeZone' => SCHEDULE_PRIMARY,
        'description' => '由 WorkLog 管理的会议。请在 WorkLog 中改期或删除。',
    ]);
    if ($status !== 200 && $status !== 201) throw new RuntimeException('无法创建 WorkLog 日历。');
    if (!is_string($calendar['id'] ?? null) || !preg_match('/^[\x21-\x7e]{1,255}$/D', $calendar['id'])) {
        throw new RuntimeException('Google 返回的日历标识无效。');
    }
    return $calendar['id'];
}

function schedule_calendar_locked(PDO $db, Closure $work, int $timeout = 0): mixed {
    $name = 'worklog-calendar-' . substr(hash('sha256', DB_NAME), 0, 24);
    $lock = $db->prepare('SELECT GET_LOCK(?, ?)');
    $lock->execute([$name, $timeout]);
    if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('另一次日历同步正在运行，请稍后重试。');
    try { return $work(); }
    finally { $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]); }
}

function schedule_calendar_pending(PDO $db, string $provider, string $calendar, ?string $id = null, int $limit = 12): array|int {
    $count = $limit === 0;
    $sql = 'SELECT ' . ($count ? 'COUNT(*)' : 'e.*') . ' FROM schedule_events e
        LEFT JOIN schedule_calendar_state s ON s.provider = ? AND s.calendar_id = ? AND s.event_id = e.id
        WHERE ((e.kind = \'meeting\' AND e.deleted = 0) OR s.event_id IS NOT NULL)
        AND e.revision > COALESCE(s.synced_revision, 0)';
    if ($id !== null) $sql .= ' AND e.id = ?';
    if (!$count) $sql .= ' ORDER BY e.deleted DESC, e.updated_at, e.id LIMIT ' . max(1, min(50, $limit));
    $stmt = $db->prepare($sql);
    $stmt->execute($id === null ? [$provider, $calendar] : [$provider, $calendar, $id]);
    return $count ? (int)$stmt->fetchColumn() : $stmt->fetchAll();
}

function schedule_calendar_flush(PDO $db, ScheduleCalendarProvider $writer, string $provider, string $calendar, array $events): array {
    $mark = $db->prepare('INSERT INTO schedule_calendar_state (provider, calendar_id, event_id, synced_revision) VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE synced_revision = GREATEST(synced_revision, VALUES(synced_revision))');
    $synced = $failed = 0;
    foreach ($events as $event) {
        $keys = [$provider, $calendar, $event['id']];
        try {
            if ($event['deleted'] || $event['kind'] !== 'meeting') {
                $writer->remove($event['id']);
            } else {
                // Record intent before sending: even if Google commits but the response is lost,
                // a later deletion still knows to delete the deterministic remote ID.
                $mark->execute([...$keys, 0]);
                $writer->upsert($event);
            }
            $mark->execute([...$keys, $event['revision']]);
            ++$synced;
        } catch (Throwable $error) {
            ++$failed;
            error_log('Calendar event sync failed: ' . get_class($error));
        }
    }
    return compact('synced', 'failed');
}

function schedule_google_sync(array $config, ?string $id = null, int $limit = 4): array {
    $db = schedule_calendar_db();
    if (!$db->query("SELECT encrypted_token IS NOT NULL FROM schedule_calendar_connections WHERE provider = 'google'")->fetchColumn()) {
        return ['synced' => 0, 'failed' => 0];
    }
    return schedule_calendar_locked($db, static function() use ($db, $config, $id, $limit) {
        $connection = schedule_google_connection($db);
        if (empty($connection['encrypted_token'])) return ['synced' => 0, 'failed' => 0];
        $calendar = $connection['calendar_id'];
        $events = schedule_calendar_pending($db, 'google', $calendar, $id, $limit);
        if (!$events) return ['synced' => 0, 'failed' => 0];
        $refresh = schedule_google_decrypt($connection['encrypted_token'], $config, $calendar);
        $tokens = schedule_google_token($config, ['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
        if (!empty($tokens['refresh_token']) && is_string($tokens['refresh_token'])) {
            $db->prepare("UPDATE schedule_calendar_connections SET encrypted_token = ? WHERE provider = 'google'")
                ->execute([schedule_google_encrypt($tokens['refresh_token'], $config, $calendar)]);
        }
        $writer = new ScheduleGoogleProvider($calendar, schedule_google_request($tokens['access_token']));
        return schedule_calendar_flush($db, $writer, 'google', $calendar, $events);
    });
}

function schedule_calendar_after_change(?array $config, string $id): void {
    if (!$config) return;
    try { schedule_google_sync($config, $id, 1); }
    catch (Throwable $error) {
        // The local edit is already committed; ack it and leave it queued.
        error_log('Calendar auto-sync deferred: ' . get_class($error));
    }
}
