<?php
/**
 * Blood Kings Status Monitoring - Distributed Node API
 * 
 * Endpoint for talking to remote monitoring nodes.
 * Lets them download the monitor list to test and store measurement results.
 */

// Show errors for API debugging
ini_set('display_errors', 0);
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');

// db.php loads config.php itself, after it has set the session cookie flags.
// Requiring config.php first let its session start before them, and the
// admin cookie went out without HttpOnly and SameSite.
require_once __DIR__ . '/db.php';
// functions.php (through bootstrap.php) for is_in_maintenance(), as cron applies it.
require_once __DIR__ . '/bootstrap.php';

// monitor_logs.checked_from comes from schema.sql and the migrations;
// this file no longer adds it again on every request.

// API key security check - no hardcoded fallback key.
// An empty cron_key means the endpoint is switched off entirely (fail closed),
// not that some publicly known default applies (a real hole: the PHP node
// node_client.php, deleted since, published the same literal as its
// copy-paste default).
$node_key = trim((string)get_setting('cron_key', ''));
$client_key = isset($_GET['key']) ? (string)$_GET['key'] : (isset($_SERVER['HTTP_X_NODE_KEY']) ? (string)$_SERVER['HTTP_X_NODE_KEY'] : '');

if ($node_key === '' || $client_key === '' || !hash_equals($node_key, $client_key)) {
    http_response_code(403);
    echo json_encode(['error' => 'Neautorizovaný přístup. Neplatný, chybějící nebo nenastavený API klíč (key).']);
    exit;
}

$action = isset($_GET['action']) ? $_GET['action'] : '';

// --- ACTION: fetch the list of monitors to test ---
if ($action === 'get_monitors') {
    try {
        $stmt = $pdo->query("SELECT id, name, type, target, port FROM monitors WHERE archived_at IS NULL");
        $monitors = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['monitors' => $monitors]);
    } catch (PDOException $e) {
        // The database's own words name its tables and its account. They go to
        // the log, not to a node.
        error_log('[node_api] get_monitors: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Chyba databáze při načítání monitorů.']);
    }
    exit;
}

// --- ACTION: store measurement results from a node ---
if ($action === 'post_results') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        echo json_encode(['error' => 'Výsledky přijímá jen metoda POST.']);
        exit;
    }
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);
    
    if (!$data || !isset($data['results']) || !is_array($data['results'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Neplatná data. Očekáván JSON formát s polem "results".']);
        exit;
    }
    
    $node_location = isset($data['location']) ? trim($data['location']) : 'AUTO';
    
    if ($node_location === 'AUTO' || empty($node_location)) {
        $ip = $_SERVER['REMOTE_ADDR'];
        $cache_key = 'ip_loc_' . str_replace('.', '_', $ip);
        
        // Try the settings cache for the location
        $stmt_cache = $pdo->prepare("SELECT key_value FROM settings WHERE key_name = ?");
        $stmt_cache->execute([$cache_key]);
        $node_location = $stmt_cache->fetchColumn();
        
        if (empty($node_location)) {
            // When missing from the cache, ask the GeoIP API with a 2 s timeout
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, "https://ipapi.co/{$ip}/json/");
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 2);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0');
            $res = curl_exec($ch);
            
            if ($res) {
                $geo = json_decode($res, true);
                if ($geo && isset($geo['country_code'])) {
                    $cc = $geo['country_code'];
                    $city = $geo['city'] ?? '';
                    
                    // ISO country code to an emoji flag
                    $c1 = ord($cc[0]) - 65 + 127462;
                    $c2 = ord($cc[1]) - 65 + 127462;
                    $flag = html_entity_decode("&#$c1;&#$c2;", ENT_NOQUOTES, 'UTF-8');
                    
                    $node_location = $flag . ' ' . ($city ? $city . ', ' : '') . $cc;
                    
                    // Store into settings as a cache
                    bk_setting_set($pdo, $cache_key, $node_location);
                }
            }
            
            if (empty($node_location)) {
                $node_location = '📍 Vzdálený uzel';
            }
        }
    }
    $results = $data['results'];
    $success_count = 0;
    
    foreach ($results as $res) {
        $mid = isset($res['id']) ? (int)$res['id'] : 0;
        $status = isset($res['status']) && is_string($res['status']) ? $res['status'] : '';
        // No value is NULL, not 0 ms, and so is a 0 on a failed check (what
        // the deleted PHP node, node_client.php, sent there). The live
        // sender, the Cloudflare Worker, times an 'up' result only after the
        // answer arrived, so a 0 there is an answer under 1 ms: 1 ms, as a
        // measured 0.4 ms is (bk_response_ms).
        $response_time = bk_response_ms($res['response_time'] ?? null, $status === 'up');
        // Store NULL (not empty string) so incidents query works correctly
        $raw_error = isset($res['error']) ? trim((string)$res['error']) : '';
        $error_message = !empty($raw_error) ? $raw_error : null;

        // A result without a status is not a measurement, and a probe
        // measures only 'up' or 'down' (all the Worker sends): a probe's
        // 'warning' would reach the public failure list, its 'maintenance' or
        // 'unknown' would turn availability seconds into time nobody measured.
        if ($mid <= 0 || !in_array($status, ['up', 'down'], true)) continue;

        try {
            $stmt_old = $pdo->prepare("SELECT archived_at, maintenance, maintenance_start, maintenance_end FROM monitors WHERE id = ?");
            $stmt_old->execute([$mid]);
            $old_row = $stmt_old->fetch();
            // An unknown or archived monitor gets no measurement from a probe.
            if (!$old_row || !empty($old_row['archived_at'])) {
                continue;
            }
            // Nor does one in maintenance: cron logs the window as
            // 'maintenance' rows and checks nothing. A probe's 'down' there
            // (the planned work's 503) was an outage in availability and in
            // sla_report that no alert or incident ever had.
            if (is_in_maintenance($old_row)) {
                continue;
            }

            // Write the measurement log including the node's location. That
            // is all a probe writes: the monitor's status, last_checked and
            // last_details stay with cron.php, which applies maintenance,
            // alert_confirm_failures, notifications and the incident
            // lifecycle. A probe writing them skipped all of that - a 'down'
            // nobody was alerted about, maintenance-start re-sent after every
            // post - and its NULL details wiped cron's latches (last_ssl_warn,
            // latency_alert_sent), so the SSL warning went out every 5 min.
            //
            // The row is source 'probe', set here and never read from the
            // post. Like any measurement it counts in availability, the
            // history and regions. It never confirms an outage, splits one or
            // gives it its reason: it is not in the alert_confirm_failures
            // streak or the latency alert's window, does not bound
            // sla_report's last outage or the monitor timeline, is never
            // action=events' statusChange or its fromStatus, and the reason
            // of a status (findings, the admin diagnostics, the daily
            // reminder, an incident card) is never a probe's words. A row
            // from before schema r024 has no source and counts as before.
            $stmt_log = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, error_message, checked_from, source) VALUES (?, ?, ?, ?, ?, 'probe')");
            $stmt_log->execute([$mid, $status, $response_time, $error_message, $node_location]);

            $success_count++;
        } catch (PDOException $e) {
            // Log per-monitor errors and continue
            continue;
        }
    }
    
    echo json_encode([
        'status' => 'success',
        'message' => "Úspěšně zpracováno $success_count z " . count($results) . " výsledků.",
        'location' => $node_location
    ]);
    exit;
}

// Invalid action
http_response_code(400);
echo json_encode(['error' => 'Neplatná akce. Použijte action=get_monitors nebo action=post_results.']);
