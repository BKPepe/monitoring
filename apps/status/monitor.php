<?php
/**
 * Deprecated address: a monitor's page is /app/infrastructure/N since the
 * legacy pages gave way to /app (owner decision D1). An old link gets a 301
 * there. A signed-in viewer for whom the monitor is missing or not theirs
 * gets the 404 instead (bk_legacy_monitor_hidden), and so does an id that
 * is no id at all.
 */
require_once __DIR__ . '/bootstrap.php';
// After bootstrap.php: db.php sets the session cookie's flags first.
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    @session_start();
}
$bk_legacy_id = (int)($_GET['id'] ?? 0);
if ($bk_legacy_id <= 0 || bk_legacy_monitor_hidden($pdo, $bk_legacy_id)) {
    bk_legacy_not_found();
}
bk_legacy_moved('/infrastructure/' . $bk_legacy_id);
