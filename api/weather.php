<?php
/**
 * Weather API — uses Open-Meteo (free, no API key)
 *
 * GET /api/weather?date=YYYY-MM-DD&city=Beijing&lat=39.9&lon=116.4
 *   Returns cached or freshly fetched weather for a date.
 *   If date is today, auto-fetches. Past/future dates return cache or empty.
 *
 * POST /api/weather?action=fetch&date=YYYY-MM-DD&city=Beijing&lat=39.9&lon=116.4
 *   Force fetch weather for a specific date (past/future on-demand).
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/response.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/weather_service.php';

$method = get_method();
$db = get_db();

$date = $_GET['date'] ?? today();
$action = $_GET['action'] ?? '';

$loc = get_server_location($db);
$lat = (float)(!empty($_GET['lat']) ? $_GET['lat'] : ($loc['lat'] ?? 39.9042));
$lon = (float)(!empty($_GET['lon']) ? $_GET['lon'] : ($loc['lon'] ?? 116.4074));
$city = !empty($_GET['city']) ? $_GET['city'] : ($loc['city'] ?? 'Beijing');

// GET: return weather for a date
if ($method === 'GET') {
    // Try cache first
    $stmt = $db->prepare('SELECT data_json, updated_at FROM weather_cache WHERE date = ? AND city = ?');
    $stmt->execute([$date, $city]);
    $row = $stmt->fetch();

    // Auto-fetch if today and no cache or cache is older than 1 hour
    $isToday = ($date === today());
    $cacheStale = !$row || (time() - strtotime($row['updated_at']) > 3600);

    if ($isToday && $cacheStale) {
        try {
            $weather = fetch_weather($lat, $lon, $date, $city);
            weather_cache_save($db, $date, $city, $weather);
            json_success($weather);
        } catch (Exception $e) {
            // Return stale cache if fetch fails
            if ($row) {
                json_success(json_decode($row['data_json'], true));
            }
            json_error($e->getMessage());
        }
    }

    if ($row) {
        json_success(json_decode($row['data_json'], true));
    } else {
        json_success(null); // No data for this date
    }
}

// POST: force fetch
if ($method === 'POST' && $action === 'fetch') {
    try {
        $weather = fetch_weather($lat, $lon, $date, $city);
        weather_cache_save($db, $date, $city, $weather);
        json_success($weather, 'Weather fetched');
    } catch (Exception $e) {
        json_error($e->getMessage());
    }
}

// POST /api/weather?action=set_location — save location config
if ($method === 'POST' && $action === 'set_location') {
    $data = get_json_input();
    $newCity = $data['city'] ?? $city;
    $newLat = (float)($data['lat'] ?? $lat);
    $newLon = (float)($data['lon'] ?? $lon);
    $loc = ['lat' => $newLat, 'lon' => $newLon, 'city' => $newCity, 'ts' => time()];
    save_server_location($db, $loc);
    // Clear weather cache for new city
    $db->exec("DELETE FROM weather_cache WHERE date != '2000-01-01'");
    json_success($loc, 'Location saved');
}

json_error('Method not allowed', 405);
