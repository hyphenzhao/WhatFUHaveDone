<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../includes/schedule_calendar.php';

$config = schedule_google_config();
if (!$config) {
    fwrite(STDERR, "Google Calendar 尚未配置。\n");
    exit(2);
}
try {
    $result = schedule_google_sync($config, null, 20);
    printf("Synced: %d; failed: %d\n", $result['synced'], $result['failed']);
    exit($result['failed'] ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, "Google Calendar 同步未完成，请检查授权和日志。\n");
    exit(1);
}
