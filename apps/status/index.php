<?php
/**
 * Deprecated address: the public status page is /app/public since the legacy
 * pages gave way to /app (owner decision D1). Links to /status/ and its query
 * strings live on in bookmarks, old mails and other sites:
 *
 * - no ?page= (whatever else the query says): 301 to /app/public
 * - ?page=SLUG of a public status page: 301 to /app/public?page=SLUG
 * - a hidden page: a 302 there, never stored, for the administrator who may
 *   open it; anyone else gets the 404 a missing page gets, so hidden pages
 *   still cannot be found by trying addresses
 * - ?view=metric&monitor=N&metric=K, the metric page: the metric's page in
 *   /app, or the monitor's for a key /app does not chart; ?expand=N, the card
 *   old digest mails opened: the monitor's page. Both by monitor.php's rule
 *   (bk_legacy_monitor_hidden).
 */
require_once __DIR__ . '/bootstrap.php';
// After bootstrap.php: db.php sets the session cookie's flags first.
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    @session_start();
}

$bk_legacy_metric_view = ($_GET['view'] ?? '') === 'metric';
if ($bk_legacy_metric_view || isset($_GET['expand'])) {
    $bk_legacy_raw = $bk_legacy_metric_view ? ($_GET['monitor'] ?? 0) : $_GET['expand'];
    $bk_legacy_id = is_scalar($bk_legacy_raw) ? (int)$bk_legacy_raw : 0;
    if ($bk_legacy_id <= 0 || bk_legacy_monitor_hidden($pdo, $bk_legacy_id)) {
        bk_legacy_not_found();
    }
    $bk_legacy_metric = $bk_legacy_metric_view && is_string($_GET['metric'] ?? null) ? $_GET['metric'] : '';
    bk_legacy_moved('/infrastructure/' . $bk_legacy_id . (array_key_exists($bk_legacy_metric, bk_metric_column_map())
        ? '/metric/' . $bk_legacy_id . '/' . rawurlencode($bk_legacy_metric) : ''));
}

$bk_legacy_slug = is_string($_GET['page'] ?? null) ? trim($_GET['page']) : '';
if ($bk_legacy_slug === '') {
    bk_legacy_moved('/public');
}
try {
    $stmt_page = $pdo->prepare("SELECT is_public FROM status_pages WHERE slug = ? LIMIT 1");
    $stmt_page->execute([$bk_legacy_slug]);
    $bk_legacy_public = $stmt_page->fetchColumn();
} catch (PDOException $e) {
    // No status_pages table (a migration that has not run): the parameter
    // is ignored, as the legacy page ignored it.
    bk_legacy_moved('/public');
}
if ($bk_legacy_public === false || ((int)$bk_legacy_public !== 1 && !bk_viewer()['is_admin'])) {
    bk_legacy_not_found();
}
$bk_legacy_target = '/public?' . http_build_query(['page' => $bk_legacy_slug]);
if ((int)$bk_legacy_public !== 1) {
    header('Cache-Control: no-store');
    header('Location: ' . bk_app_url($bk_legacy_target), true, 302);
    exit;
}
bk_legacy_moved($bk_legacy_target);
