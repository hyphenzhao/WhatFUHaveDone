<?php
/**
 * Complete AI tool registry shared by api/ai.php and CLI tests.
 * Does not dispatch HTTP routes when included.
 */

require_once __DIR__ . '/ai_tools_work.php';
require_once __DIR__ . '/ai_tools_profile.php';
if (is_file(__DIR__ . '/ai_tools_mail.php')) {
    require_once __DIR__ . '/ai_tools_mail.php';
}

function ai_all_tool_definitions(): array {
    $tools = array_merge(
        ai_tools_work_definitions(),
        ai_tools_profile_definitions()
    );
    if (function_exists('ai_tools_mail_definitions')) {
        $tools = array_merge($tools, ai_tools_mail_definitions());
    }
    return $tools;
}
