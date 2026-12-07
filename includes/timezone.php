<?php
/** Resolve a browser's preference for this request, without changing stored dates. */
function worklog_timezone_settings(mixed $cookie): array {
    $value = is_string($cookie) ? $cookie : '';
    $automatic = str_starts_with($value, 'auto:');
    $zone = $automatic ? substr($value, 5) : $value;
    if ($zone !== 'UTC' && (!str_contains($zone, '/') || !in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true))) {
        return ['preference' => 'auto', 'zone' => TIMEZONE];
    }
    return ['preference' => $automatic ? 'auto' : $zone, 'zone' => $zone];
}
