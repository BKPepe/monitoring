<?php
/**
 * Whether a newer release of the monitoring is out.
 *
 * A copy installed from the released ZIP asks GitHub once a day. The
 * administrators see a newer release in /app and get one e-mail about it.
 * Nothing is downloaded, and the question says nothing about the copy. The
 * setting update_notice switches it off.
 *
 * It asks for the address the website offers for the download. GitHub answers
 * by a redirect that names the release. Its API would do too, but it takes only
 * 60 questions an hour from one address, and all customers of a shared hosting
 * have the same one.
 */

// Included only. Requested directly it has nothing to show.
if (count(get_included_files()) === 1) {
    http_response_code(404);
    exit;
}

const BK_RELEASES = 'https://github.com/BKPepe/monitoring/releases';
const BK_RELEASE_ZIP = 'bloodkings-monitoring.zip';

/** The only tags release.yml publishes: an installed copy does not understand any other and would stay silent. */
const BK_RELEASE_TAG = 'v[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?';

/** The release this copy was installed from, null when it was not installed from a released ZIP. */
function bk_release_running(): ?string {
    if (!defined('APP_RELEASE') && is_file(__DIR__ . '/version.php')) {
        include_once __DIR__ . '/version.php';
    }
    return defined('APP_RELEASE') ? (string)constant('APP_RELEASE') : null;
}

/**
 * Where an address leads. The certificate is verified and the redirect is only read.
 *
 * @return array{code: int, to: string, errno: int}
 */
function bk_release_head(string $address): array {
    $ch = curl_init($address);
    if ($ch === false) {
        return ['code' => 0, 'to' => '', 'errno' => -1];
    }
    curl_setopt_array($ch, [
        CURLOPT_NOBODY => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'status-monitor/1.0',
    ]);
    curl_exec($ch);
    return ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'to' => (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL), 'errno' => curl_errno($ch)];
}

/**
 * The newest release that can be downloaded, or why nobody knows:
 *
 *  - refused: GitHub turned the question down, as it does with too many of them.
 *  - no_package: the release is there and its ZIP is not.
 *  - no_answer: anything else.
 *
 * @param callable(string): array{code: int, to: string, errno: int} $head
 * @return array{0: ?string, 1: ?string} the tag and the reason
 */
function bk_release_newest(callable $head): array {
    $address = BK_RELEASES . '/latest/download/' . BK_RELEASE_ZIP;
    $tag = null;
    // One question for the release and one for its file. A repository that has moved leads to its new address first.
    for ($asked = 0; $asked < 4; $asked++) {
        ['code' => $code, 'to' => $to, 'errno' => $errno] = $head($address);
        $code = $errno === 0 ? $code : 0;
        $leads = in_array($code, [301, 302, 307, 308], true);
        if ($code === 403 || $code === 429) {
            return [null, 'refused'];
        }
        if ($tag !== null) {
            // The files are stored elsewhere, so GitHub redirects to one it has.
            return $leads || $code === 200 ? [$tag, null] : [null, $code === 404 ? 'no_package' : 'no_answer'];
        }
        if (!$leads || !str_starts_with($to, 'https://github.com/')) {
            break;
        }
        $address = $to;
        if (preg_match('~/releases/download/(' . BK_RELEASE_TAG . ')/' . preg_quote(BK_RELEASE_ZIP, '~') . '$~D', $to, $found) === 1) {
            $tag = $found[1];
        }
    }
    return [null, 'no_answer'];
}

/**
 * What is known of the releases: the newest one, when GitHub was asked and when
 * it answered, why the last question failed, the release the e-mail was about
 * and the day somebody last tried to send one.
 *
 * @return array{newest: ?string, askedAt: ?int, answeredAt: ?int, problem: ?string, told: ?string, triedOn: string}
 */
function bk_release_state(): array {
    $kept = json_decode((string)get_setting('update_state', ''), true);
    $kept = is_array($kept) ? $kept : [];
    return [
        'newest' => $kept['newest'] ?? null, 'askedAt' => $kept['askedAt'] ?? null, 'answeredAt' => $kept['answeredAt'] ?? null,
        'problem' => $kept['problem'] ?? null, 'told' => $kept['told'] ?? null, 'triedOn' => $kept['triedOn'] ?? '',
    ];
}

/** The newest release when it is newer than the running one, else null. */
function bk_release_newer(?string $running, ?string $newest): ?string {
    return $running !== null && $newest !== null && version_compare(substr($newest, 1), substr($running, 1), '>') ? $newest : null;
}

/**
 * Cron's turn with the question: once a day, and after six hours again when the
 * last one failed. $head replaces the network in tests.
 *
 * @param ?callable(string): array{code: int, to: string, errno: int} $head
 * @return bool whether it was asked now
 */
function bk_release_ask(PDO $pdo, ?string $running, int $now, ?callable $head = null): bool {
    if ($running === null || get_setting('update_notice', '1') !== '1') {
        return false;
    }
    $state = bk_release_state();
    $next = (int)$state['askedAt'] + ($state['problem'] === null ? 86400 : 6 * 3600);
    // A clock that was once wrong may have left a time in the future.
    if ($state['askedAt'] !== null && $now < $next && $state['askedAt'] <= $now) {
        return false;
    }
    // Written down first, as a question that failed: one that ends the run must not come back every minute.
    $state = ['askedAt' => $now, 'problem' => 'no_answer'] + $state;
    bk_setting_set($pdo, 'update_state', (string)json_encode($state));
    [$newest, $problem] = bk_release_newest($head ?? 'bk_release_head');
    $state = ($newest === null ? ['problem' => $problem] : ['newest' => $newest, 'answeredAt' => $now, 'problem' => null]) + $state;
    bk_setting_set($pdo, 'update_state', (string)json_encode($state));
    return true;
}

/**
 * The e-mail about a newer release, as subject, HTML and short text, in the
 * language set when it is called.
 *
 * @return array{0: string, 1: string, 2: string}
 */
function bk_release_message(string $running, string $newer): array {
    $subject = '📦 ' . sprintf(t('update_subject'), $newer);
    $about = BK_RELEASES . '/tag/' . $newer;
    $lines = [sprintf(t('update_running'), $running), sprintf(t('update_about'), $about), t('update_how')];
    $html = array_map(fn (string $line): string => '<p style="font-size:14px;">'
        . str_replace($about, '<a href="' . $about . '" style="color:#1ec773;word-break:break-all;">' . $about . '</a>', htmlspecialchars($line)) . '</p>', $lines);
    return [$subject, render_email_wrapper($subject, '', '#1ec773', implode('', $html)), implode("\n", [$subject, ...$lines])];
}

/**
 * Cron's turn with the e-mail: one to every administrator about each newer
 * release, at most one a day. It waits for the hour of the daily reminder and
 * for the end of the quiet hours. When no address took it, it goes out the next
 * day. $notify replaces the mailer in tests.
 *
 * @param ?callable(string, callable, int): array{attempted: int, sent: int, unknown: int, failed: int} $notify
 * @return ?string the release the administrators were told about
 */
function bk_release_tell(PDO $pdo, ?string $running, int $now, ?callable $notify = null): ?string {
    $state = bk_release_state();
    $newer = get_setting('update_notice', '1') === '1' ? bk_release_newer($running, $state['newest']) : null;
    if ($newer === null || $newer === $state['told'] || bk_quiet_until($now) !== null
        || !bk_daily_reminder_due($state['triedOn'], (int)get_setting('daily_reminder_hour', '8'), $now)) {
        return null;
    }
    // Written down before it is sent: an e-mail that ends the run must not come back every minute.
    $state['triedOn'] = date('Y-m-d', $now);
    bk_setting_set($pdo, 'update_state', (string)json_encode($state));
    $notify ??= fn (string $status, callable $render, int $priority): array => bk_send_admin_notice($pdo, $status, $render, $priority, mail_only: true);
    $sent = $notify('update_available', fn (): array => bk_release_message((string)$running, $newer), 0);
    if ($sent['sent'] + $sent['unknown'] === 0) {
        return null;
    }
    $state['told'] = $newer;
    bk_setting_set($pdo, 'update_state', (string)json_encode($state));
    return $newer;
}

/**
 * What /app shows an administrator. `build` is the version of a copy that was
 * not installed from a released ZIP, null for one without any. Such a copy asks
 * nobody, as one with the notice switched off, and `newer` is null then.
 *
 * @return array{running: ?string, build: ?string, watched: bool, newer: ?string, askedAt: ?string, answeredAt: ?string, problem: ?string}
 */
function bk_release_out(?string $running): array {
    $state = bk_release_state();
    $watched = $running !== null && get_setting('update_notice', '1') === '1';
    $time = fn (?int $at): ?string => $at === null ? null : date('c', $at);
    return [
        'running' => $running,
        'build' => $running === null && defined('APP_VERSION_LABEL') ? (string)constant('APP_VERSION_LABEL') : null,
        'watched' => $watched,
        'newer' => $watched ? bk_release_newer($running, $state['newest']) : null,
        'askedAt' => $time($state['askedAt']),
        'answeredAt' => $time($state['answeredAt']),
        'problem' => $state['problem'],
    ];
}
