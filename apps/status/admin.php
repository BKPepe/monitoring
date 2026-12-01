<?php
/**
 * Deprecated address: the administration is /app since the legacy pages gave
 * way to it (owner decision D1). What admin.php still does:
 *
 * - it stays the OAuth callback the four providers have registered
 *   (bk_oauth_redirect_uri()): their answer goes on to api.php with its
 *   query, and so do the old start links (?login_oauth=, ?link_oauth=);
 * - ?action=logout ends the session, as it always did, and opens the sign-in;
 * - ?action=set_password&token= goes to the app's page for it, by a 302 that
 *   is never stored: the token is in the address;
 * - every other old address gets a 301 to its page in /app, the same for
 *   every visitor (/app signs in and checks the role), and a POST, which no
 *   form sends any more, a 303 to /app with nothing done.
 */
require_once __DIR__ . '/bootstrap.php';
// After bootstrap.php: db.php sets the session cookie's flags first.
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    @session_start();
}

if (isset($_GET['state']) && (isset($_GET['code']) || isset($_GET['error']))) {
    $oauth_forward = [];
    foreach (['code', 'state', 'error'] as $oauth_key) {
        if (isset($_GET[$oauth_key]) && is_string($_GET[$oauth_key])) {
            $oauth_forward[$oauth_key] = $_GET[$oauth_key];
        }
    }
    header('Location: api.php?action=oauth_callback&' . http_build_query($oauth_forward));
    exit;
}
if (isset($_GET['login_oauth']) || isset($_GET['link_oauth'])) {
    $oauth_link = isset($_GET['link_oauth']);
    $oauth_provider = $oauth_link ? $_GET['link_oauth'] : $_GET['login_oauth'];
    header('Location: api.php?action=oauth_start&' . http_build_query(
        ['provider' => is_string($oauth_provider) ? $oauth_provider : ''] + ($oauth_link ? ['link' => 1] : [])));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Location: ' . bk_app_url('/'), true, 303);
    exit;
}

$bk_legacy_action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
if ($bk_legacy_action === 'logout') {
    if (!empty($_SESSION['admin_logged_in'])) {
        bk_audit_log($pdo, 'logout');
    }
    unset($_SESSION['admin_logged_in']);
    session_destroy();
    header('Cache-Control: no-store');
    header('Location: ' . bk_app_url('/setup'), true, 303);
    exit;
}
if ($bk_legacy_action === 'set_password') {
    $bk_legacy_token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
    header('Cache-Control: no-store');
    header('Location: ' . bk_app_url('/set-password?' . http_build_query(['token' => $bk_legacy_token])), true, 302);
    exit;
}

$bk_legacy_id = is_scalar($_GET['id'] ?? null) ? (int)$_GET['id'] : 0;
$bk_legacy_agent = is_scalar($_GET['show_agent'] ?? null) ? (int)$_GET['show_agent'] : 0;
bk_legacy_moved(match (true) {
    in_array($bk_legacy_action, ['forgot_password', 'setup_wizard'], true) => '/setup',
    in_array($bk_legacy_action, ['preview_weekly_digest', 'preview_monthly_digest'], true) => '/reports',
    $bk_legacy_action === 'edit' && $bk_legacy_id > 0 => '/infrastructure/' . $bk_legacy_id,
    $bk_legacy_action === 'edit_user' || ($_GET['view'] ?? null) === 'audit_log' => '/users',
    $bk_legacy_agent > 0 => '/infrastructure/' . $bk_legacy_agent,
    default => '/',
});
