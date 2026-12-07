<?php
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/response.php';
require_once __DIR__ . '/../includes/schedule_calendar.php';

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$action = get_path_parts()[2] ?? '';
$method = get_method();
$config = schedule_google_config();
$authorized = $config && schedule_calendar_access($config);
if ($method === 'GET' && $action === '' && !$authorized) {
    json_success(['configured' => false, 'connected' => false, 'pending' => 0]);
}
if (!$authorized) json_error('此站点没有为当前访问配置 Google Calendar。', 403);
if ($method !== 'GET' && (!schedule_same_origin() || (isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN'] !== $config['origin'])
    || !str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json'))) {
    json_error('不允许跨站请求。', 403);
}

function schedule_oauth_session(array $config): void {
    session_name('worklog_calendar_oauth');
    if (!session_start([
        'use_strict_mode' => 1, 'use_only_cookies' => 1, 'cookie_httponly' => 1, 'cookie_samesite' => 'Lax',
        'cookie_secure' => $config['scheme'] === 'https', 'cookie_path' => '/api/schedule_calendar',
    ])) throw new RuntimeException('无法建立 OAuth 会话。');
}

function schedule_oauth_redirect(string $result): never {
    header('Location: /schedule?calendar=' . $result, true, 303);
    exit;
}

try {
    if ($method === 'POST' && $action === 'connect') {
        schedule_oauth_session($config);
        session_regenerate_id(true);
        $state = bin2hex(random_bytes(32));
        $verifier = rtrim(strtr(base64_encode(random_bytes(64)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $_SESSION['google'] = compact('state', 'verifier') + ['expires' => time() + 600];
        session_write_close();
        json_success(['url' => 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => $config['client'], 'redirect_uri' => $config['redirect'],
            'response_type' => 'code', 'scope' => ScheduleGoogleProvider::SCOPE,
            'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state,
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986)]);
    }
    if ($method === 'GET' && $action === 'callback') {
        schedule_oauth_session($config);
        $saved = $_SESSION['google'] ?? null;
        $state = $_GET['state'] ?? null;
        $code = $_GET['code'] ?? null;
        $matches = $saved && is_string($state) && hash_equals($saved['state'], $state);
        if ($matches) unset($_SESSION['google']);
        session_write_close();
        if (!$matches || $saved['expires'] < time() || !is_string($code) || $code === '' || strlen($code) > 4096) schedule_oauth_redirect('error');
        $tokens = schedule_google_token($config, [
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $config['redirect'], 'code_verifier' => $saved['verifier'],
        ]);
        if (empty($tokens['refresh_token']) || !is_string($tokens['refresh_token'])
            || !in_array(ScheduleGoogleProvider::SCOPE, explode(' ', $tokens['scope'] ?? ''), true)) {
            schedule_oauth_redirect('error');
        }
        $db = schedule_calendar_db();
        schedule_calendar_locked($db, static function() use ($db, $config, $tokens) {
            $calendar = schedule_google_target(schedule_google_connection($db), schedule_google_request($tokens['access_token']));
            $sql = "INSERT INTO schedule_calendar_connections (provider, calendar_id, encrypted_token) VALUES ('google', ?, ?)
                    ON DUPLICATE KEY UPDATE calendar_id = VALUES(calendar_id), encrypted_token = VALUES(encrypted_token)";
            $db->prepare($sql)->execute([$calendar, schedule_google_encrypt($tokens['refresh_token'], $config, $calendar)]);
        }, 2);
        schedule_oauth_redirect('connected');
    }
    if ($method === 'GET' && $action === '') {
        $db = schedule_calendar_db();
        $connection = schedule_google_connection($db);
        $connected = !empty($connection['encrypted_token']);
        $pending = $connected ? schedule_calendar_pending($db, 'google', $connection['calendar_id'], null, 0) : 0;
        json_success(['configured' => true, 'connected' => $connected, 'pending' => $pending]);
    }
    if ($method === 'POST' && $action === 'sync') {
        json_success(schedule_google_sync($config));
    }
    if ($method === 'POST' && $action === 'disconnect') {
        $db = schedule_calendar_db();
        schedule_calendar_locked($db, static fn() =>
            $db->exec("UPDATE schedule_calendar_connections SET encrypted_token = NULL WHERE provider = 'google'"), 2);
        json_success();
    }
    json_error('同步接口不存在或请求方法不支持。', 404);
} catch (Throwable $error) {
    error_log('Calendar request failed: ' . get_class($error));
    if ($action === 'callback') schedule_oauth_redirect('error');
    // Only explicitly authored RuntimeException messages are safe to show here.
    json_error(get_class($error) === RuntimeException::class ? $error->getMessage() : '日历同步操作失败，请重试。', 502);
}
