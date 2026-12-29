<?php
/**
 * What a machine's own report says that somebody should hear about: it has
 * restarted, its kernel ends processes for lack of memory, a disk fails its
 * own test, it runs on a battery, or a service has fallen over. The rules are
 * pure, agent_report.php gives them the report and sends what they say.
 *
 * The line of a router and its disks have rules of their own in functions.php
 * (bk_router_alert_eval, bk_storage_alert_eval).
 *
 * A file of its own so functions.php does not grow.
 */

// Included only. Requested directly it has nothing to show.
if (count(get_included_files()) === 1) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/service_restart.php';

/** How long a battery and a failed service wait. A test of the battery and a restart of the service are over sooner. */
const BK_MACHINE_HOLD_SECS = 120;
/** A service with a monitor of its own is left to it this long: the outage of the monitor says the same. */
const BK_SERVICE_WATCHED_SECS = 900;
/** One message about a restart and one about the memory in this time. The others are in the history. */
const BK_REBOOT_TOLD_SECS = 21600;
const BK_OOM_TOLD_SECS = 86400;
/** How long a failed unit is off the list before it counts as over. One started by a timer leaves it for each try. */
const BK_UNIT_GONE_SECS = 600;
/** The same once a unit has failed again after that: its try takes longer, a nightly backup for example. */
const BK_UNIT_AGAIN_SECS = 86400;
/** What systemd-detect-virt says of a machine that shares its kernel, and so the count of ended processes, with others. */
const BK_SHARED_KERNELS = ['openvz', 'lxc', 'lxc-libvirt', 'systemd-nspawn', 'docker', 'podman', 'rkt', 'pouch', 'proot', 'container-other'];

/**
 * One pass over the report of a machine. Pure.
 *
 * An event with a status is told, one without goes to the history only. What
 * the report does not say leaves its state as it was. While the agent's own
 * monitor is in maintenance only the history is written, and what is still
 * wrong when the window ends is judged then.
 *
 * @param array<string, mixed> $cur agent_type, uptime, oom_kills, virtualization, smart, btrfs_errors, ups_status, ups_battery_pct,
 *        restart_services, failed_units (bk_failed_units_read) and filesystems of this report
 * @param array<string, mixed> $state last_details
 * @param callable(): list<array<string, mixed>> $device the monitors of the device (bk_restart_device), read only when a rule asks
 * @param ?int $offline_secs bk_agent_offline_secs()
 * @return array{events: list<array{type: string, status: ?string, message: string, more?: string}>, state: array<string, mixed>, rebooted: bool}
 */
function bk_machine_alert_eval(array $cur, array $state, bool $in_window, callable $device, ?int $offline_secs, int $now): array {
    $at = static fn (string $key): ?int => bk_ranged_int($state[$key] ?? null, 1, 4102444800);
    $st = [
        'reboot_told_at' => $at('reboot_told_at'),
        'oom_kill_at' => $at('oom_kill_at'),
        'oom_told_at' => $at('oom_told_at'),
        'smart_told' => is_array($state['smart_told'] ?? null) ? $state['smart_told'] : null,
        'smart_hot' => is_array($state['smart_hot'] ?? null) ? $state['smart_hot'] : null,
        'ups_since' => $at('ups_since'),
        'ups_told' => in_array($state['ups_told'] ?? null, ['battery', 'low'], true) ? $state['ups_told'] : null,
        'services_failed' => is_array($state['services_failed'] ?? null) ? $state['services_failed'] : null,
        'units_failed' => is_array($state['units_failed'] ?? null) ? $state['units_failed'] : null,
        'fs_readonly' => is_array($state['fs_readonly'] ?? null) ? $state['fs_readonly'] : null,
        'btrfs_seen' => bk_btrfs_seen(bk_ranged_int($cur['btrfs_errors'] ?? null, 0, 2 ** 53), $state['btrfs_seen'] ?? null, $now),
    ];
    $router = ($cur['agent_type'] ?? null) === 'openwrt';
    $events = [];

    // A shorter time since the start is not enough. Windows counts it in local
    // time, so on the night that has one hour twice it is an hour shorter.
    $uptime = bk_ranged_int($cur['uptime'] ?? null, 0, 2 ** 40);
    $ran = bk_ranged_int($state['uptime'] ?? null, 0, 2 ** 40);
    $seen_at = $at('agent_last_seen');
    $rebooted = $uptime !== null && $ran !== null && $uptime < $ran
        && ($seen_at === null || $uptime <= $now - $seen_at + BK_MACHINE_HOLD_SECS);
    if ($rebooted) {
        $times = sprintf('(předchozí běh %s, nyní %s)', bk_format_duration_secs($ran), bk_format_duration_secs($uptime));
        if ($router) {
            // The weekly rule router_restarts is what reaches the e-mail. A
            // router that loses power every few days would otherwise send an
            // alert every few days.
            $events[] = bk_router_alert_event('router_rebooted', null, "Router se restartoval {$times}. Příčinu router nezaznamenává.");
        } else {
            $tell = !$in_window && $now - (int)$st['reboot_told_at'] >= BK_REBOOT_TOLD_SECS
                && !bk_restart_is_known($state, $device(), $offline_secs, $now);
            $events[] = bk_router_alert_event('server_rebooted', $tell ? 'server_rebooted' : null, "Server se restartoval {$times}. Příčinu monitoring nezná.")
                + ['more' => 'Další restart v příštích 6 hodinách uvidíte jen v historii.'];
            $st['reboot_told_at'] = $tell ? $now : $st['reboot_told_at'];
        }
    }

    // The count is of everything since the start, so a restart puts it back to zero.
    $kills = bk_ranged_int($cur['oom_kills'] ?? null, 0, 2 ** 40);
    $kills_before = bk_ranged_int($state['oom_kills'] ?? null, 0, 2 ** 40);
    $killed = $kills === null || $kills_before === null ? 0 : $kills - ($rebooted ? 0 : $kills_before);
    if ($killed > 0) {
        $processes = $killed . ' ' . ($killed === 1 ? 'proces' : ($killed < 5 ? 'procesy' : 'procesů'));
        if (in_array($cur['virtualization'] ?? null, BK_SHARED_KERNELS, true)) {
            $events[] = bk_router_alert_event('oom_kill_host', null,
                "Jádro hostitele ukončilo {$processes} pro nedostatek paměti. Tento server je kontejner, mohlo jít i o jiný.");
        } else {
            $tell = !$router && !$in_window && $now - (int)$st['oom_told_at'] >= BK_OOM_TOLD_SECS;
            $events[] = bk_router_alert_event('oom_kill', $tell ? 'oom_kill' : null, "Jádro ukončilo {$processes} pro nedostatek paměti.")
                + ['more' => 'Další v příštích 24 hodinách uvidíte jen v historii.'];
            $st['oom_told_at'] = $tell ? $now : $st['oom_told_at'];
            $st['oom_kill_at'] = $now;
        }
    }

    if (!$in_window) {
        [$st, $disk_events] = bk_smart_rule($st, is_string($cur['smart'] ?? null) ? $cur['smart'] : null);
        [$st, $power_events] = bk_ups_rule($st, $cur, $router ? 'router' : 'server', $now);
        [$st, $service_events] = bk_service_rule($st, is_array($cur['restart_services'] ?? null) ? $cur['restart_services'] : [], $device, $now);
        $events = [...$events, ...$disk_events, ...$power_events, ...$service_events];
    }
    // These two compare with the report before, so they follow a window too and only wait with the words.
    $offered = array_column(is_array($cur['restart_services'] ?? null) ? $cur['restart_services'] : [], 'name');
    [$st, $unit_events] = bk_unit_rule($st, $cur['failed_units'] ?? null, $offered, $in_window, $now);
    [$st, $mount_events] = bk_readonly_rule($st, $cur['filesystems'] ?? null, $state['filesystems'] ?? null, $in_window, $now);
    $events = [...$events, ...$unit_events, ...$mount_events];
    return ['events' => $events, 'state' => $st, 'rebooted' => $rebooted];
}

/**
 * The errors Btrfs has counted and when the count last changed. The disk keeps
 * it through restarts until somebody resets it, so the number alone says
 * nothing about now. A report without it changes nothing. The first number is
 * news as well, nobody can tell how old it is, and so is a smaller one: the
 * count was reset and there are errors again. Pure.
 *
 * @return array{errors: int, at: ?int}|null
 */
function bk_btrfs_seen(?int $errors, mixed $seen, int $now): ?array {
    $seen = is_array($seen) ? ['errors' => (int)($seen['errors'] ?? 0), 'at' => bk_ranged_int($seen['at'] ?? null, 1, 4102444800)] : null;
    if ($errors === null || $errors === ($seen['errors'] ?? null)) {
        return $seen;
    }
    return ['errors' => $errors, 'at' => $errors > 0 ? $now : null];
}

/**
 * Whether a restart is no news. It was planned: by a maintenance window or by
 * a system that asked for it. Or somebody has heard already that the device
 * was gone, as an outage or as a silent agent, or it was switched on through
 * the panel of its hosting (hosting_panel.php). Pure.
 *
 * Every monitor of the device counts, and one whose state has changed since
 * the report before was down or in a window meanwhile. Where the detection of
 * a silence is off, nobody wants to hear that the machine was away for long.
 *
 * @param array<string, mixed> $state last_details
 * @param list<array<string, mixed>> $monitors
 */
function bk_restart_is_known(array $state, array $monitors, ?int $offline_secs, int $now): bool {
    $seen_at = (int)($state['agent_last_seen'] ?? 0);
    if (($state['reboot_required'] ?? null) === true || !empty($state['agent_alert_sent']) || is_array($state['maintenance_held'] ?? null)
        || ($offline_secs === null && $now - $seen_at > BK_RESTART_SILENT_SECS)) {
        return true;
    }
    foreach ($monitors as $monitor) {
        // A few seconds are for the report before: it may have changed the state itself.
        if ($monitor['status'] === 'maintenance' || is_in_maintenance($monitor)
            || max((int)strtotime((string)$monitor['last_status_change']), (int)strtotime((string)$monitor['start_sent_at'])) > $seen_at + 5) {
            return true;
        }
    }
    return false;
}

/**
 * The disks that fail their own test, in the words of the agents: the name of
 * each with a sentence about it. Empty when every disk passes, null when the
 * agent could not tell. agent.ps1 says the word of Windows, and for Windows
 * not to know is no failure. The disks that are only hot (bk_smart_hot) stand
 * before the failing ones, so that a server from before 0.1.7 reads those too.
 * Pure.
 *
 * @return array<string, string>|null
 */
function bk_smart_failing(?string $smart): ?array {
    if ($smart === 'OK' || preg_match('/^WARNING \(Disk [^()]+ hlásí teplotu mimo své meze\)$/Du', (string)$smart) === 1) {
        return [];
    }
    if (preg_match('/^WARNING \(Disk (?:.+ hlásí teplotu mimo své meze, )?(.+) selhal v SMART\)$/Du', (string)$smart, $m) === 1) {
        $disks = explode(', ', $m[1]);
        return array_combine($disks, array_map(static fn (string $disk): string => "Disk {$disk} hlásí selhání SMART.", $disks));
    }
    if (preg_match('/^WARNING \(Disk (.+) hlasi stav (Warning|Unhealthy)\)$/Du', (string)$smart, $m) === 1) {
        return ["{$m[1]} ({$m[2]})" => "Windows hlásí u disku {$m[1]} stav {$m[2]}."];
    }
    return null;
}

/**
 * The disks that only say they are outside their temperature limits. smartctl
 * calls that a failed test as well, agent.sh 0.1.8 and agent.py 0.1.7 tell it
 * apart. Empty when none does, null when the agent could not tell. Pure.
 *
 * @return list<string>|null
 */
function bk_smart_hot(?string $smart): ?array {
    if (preg_match('/^WARNING \(Disk (.+) hlásí teplotu mimo své meze(?:, .+ selhal v SMART)?\)$/Du', (string)$smart, $m) === 1) {
        return explode(', ', $m[1]);
    }
    return bk_smart_failing($smart) === null ? null : [];
}

/**
 * A disk is told once, when it starts to fail or gets too hot. The agents ask
 * the disks once a day, so to wait for a second answer would only cost a day.
 *
 * @param array<string, mixed> $st
 * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
 */
function bk_smart_rule(array $st, ?string $smart): array {
    $failing = bk_smart_failing($smart);
    if ($failing === null) {
        return [$st, []];
    }
    $events = [];
    $told = (array)$st['smart_told'];
    $new = array_diff_key($failing, array_flip($told));
    if ($new !== []) {
        $events[] = bk_router_alert_event('disk_smart_failed', 'storage_failing', implode(' ', $new) . ' Zálohujte data a počítejte s výměnou.');
    } elseif ($failing === [] && $told !== []) {
        $events[] = bk_router_alert_event('disk_smart_ok', 'storage_recovered', 'Disky serveru už žádné selhání nehlásí.');
    }
    $st['smart_told'] = $failing !== [] ? array_keys($failing) : null;

    $hot = (array)bk_smart_hot($smart);
    $was_hot = (array)$st['smart_hot'];
    $new = array_diff($hot, $was_hot);
    if ($new !== []) {
        $events[] = bk_router_alert_event('disk_temp_critical', 'storage_warning',
            implode(' ', array_map(static fn (string $disk): string => "Disk {$disk} hlásí teplotu mimo své meze.", $new)) . ' Zkontrolujte chlazení.');
    } elseif ($hot === [] && array_diff($was_hot, array_keys($failing)) !== []) {
        // One that fails by now is told as failing, and how hot it is the agent no longer says.
        $events[] = bk_router_alert_event('disk_temp_normal', 'storage_recovered', 'Disky serveru už teplotu mimo své meze nehlásí.');
    }
    $st['smart_hot'] = $hot !== [] ? $hot : null;
    return [$st, $events];
}

/**
 * On a battery, on one that is running out, and back on the mains. The state
 * is what NUT says of the UPS. agent.ps1 is left out: what it reads is the
 * battery of a laptop too, and that one runs on it every day.
 *
 * @param array<string, mixed> $st
 * @param array<string, mixed> $cur
 * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
 */
function bk_ups_rule(array $st, array $cur, string $machine, int $now): array {
    $words = ($cur['agent_type'] ?? null) === 'powershell' ? [] : explode(' ', strtoupper((string)($cur['ups_status'] ?? '')));
    $power = in_array('OL', $words, true) ? 'mains' : (in_array('OB', $words, true) ? (in_array('LB', $words, true) ? 'low' : 'battery') : null);
    if ($power === null) {
        return [$st, []];
    }
    // From a low battery there is no way back but to the mains.
    if ($power === ($st['ups_told'] ?? 'mains') || ($power === 'battery' && $st['ups_told'] === 'low')) {
        $st['ups_since'] = null;
        return [$st, []];
    }
    $st['ups_since'] ??= $now;
    if ($power !== 'low' && $now - $st['ups_since'] < BK_MACHINE_HOLD_SECS) {
        return [$st, []];
    }
    $charge = bk_ranged_int($cur['ups_battery_pct'] ?? null, 0, 100);
    $st['ups_told'] = $power === 'mains' ? null : $power;
    $st['ups_since'] = null;
    return [$st, [match ($power) {
        'mains' => bk_router_alert_event('ups_power_back', 'ups_power_back', ucfirst($machine) . ' je zase napájený ze sítě.'),
        'battery' => bk_router_alert_event('ups_on_battery', 'ups_on_battery',
            ucfirst($machine) . ' běží na baterii (UPS)' . ($charge !== null ? ", zbývá {$charge} %." : '.')),
        'low' => bk_router_alert_event('ups_on_battery', 'ups_on_battery',
            'Baterie UPS dochází' . ($charge !== null ? " ({$charge} %)" : '') . ", {$machine} se může brzy vypnout."),
    }]];
}

/**
 * The services the server offers for a restart are those its owner cares for.
 * One that systemd has given up is told, also when no monitor watches it. One
 * stopped on purpose is inactive and nobody is told. Nor of an `exited` one:
 * its script may start the process where systemd does not see it.
 *
 * A monitor that restarts the service (monitors.restart_service) speaks first:
 * nothing is said while it is down or in maintenance, and otherwise it has a
 * quarter of an hour to notice.
 *
 * @param array<string, mixed> $st
 * @param list<array{name: string, state: ?string}> $services bk_restart_services_read()
 * @param callable(): list<array<string, mixed>> $device
 * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
 */
function bk_service_rule(array $st, array $services, callable $device, int $now): array {
    $before = (array)$st['services_failed'];
    $failed = [];
    $back = [];
    foreach ($services as ['name' => $name, 'state' => $state]) {
        $was = $before[$name] ?? null;
        if ($state === 'failed') {
            $failed[$name] = $was ?? ['since' => $now, 'told' => false];
        } elseif ($was !== null && !in_array($state, ['active', 'exited', 'inactive', 'masked', 'missing'], true)) {
            $failed[$name] = $was; // on its way somewhere, or not known
        } elseif ($state === 'active' && !empty($was['told'])) {
            $back[] = $name;
        }
    }
    $due = array_keys(array_filter($failed, static fn (array $row): bool => !$row['told'] && $now - (int)$row['since'] >= BK_MACHINE_HOLD_SECS));
    if ($due !== []) {
        $monitors = $device();
        $due = array_values(array_filter($due, static function (int|string $name) use ($monitors, $failed, $now): bool {
            $watching = array_filter($monitors, static fn (array $monitor): bool => $monitor['restart_service'] === (string)$name);
            $speaks = array_filter($watching, static fn (array $monitor): bool
                => in_array($monitor['status'], ['down', 'maintenance'], true) || is_in_maintenance($monitor));
            return $speaks === [] && ($watching === [] || $now - (int)$failed[$name]['since'] >= BK_SERVICE_WATCHED_SECS);
        }));
    }
    $events = [];
    if ($due !== []) {
        foreach ($due as $name) {
            $failed[$name]['told'] = true;
        }
        $events[] = bk_router_alert_event('service_failed', 'service_failed',
            count($due) === 1 ? "Služba {$due[0]} skončila chybou a neběží." : 'Služby ' . bk_names_cs($due) . ' skončily chybou a neběží.')
            + ['more' => 'Restartovat ' . (count($due) === 1 ? 'ji' : 'je') . ' můžete v nastavení monitoru na záložce Rozšíření a agent.'];
    }
    if ($back !== []) {
        $events[] = bk_router_alert_event('service_restored', 'service_restored',
            count($back) === 1 ? "Služba {$back[0]} zase běží." : 'Služby ' . bk_names_cs($back) . ' zase běží.');
    }
    $st['services_failed'] = $failed !== [] ? $failed : null;
    return [$st, $events];
}

/**
 * What systemd lists as failed, null when the agent could not tell or does not
 * know the question. Up to twenty names, and how many there are. Pure.
 *
 * @return array{total: int, units: list<string>}|null
 */
function bk_failed_units_read(mixed $raw): ?array {
    if (!is_array($raw) || !is_array($raw['units'] ?? null)) {
        return null;
    }
    $units = [];
    foreach ($raw['units'] as $name) {
        if (is_string($name) && preg_match('/^[A-Za-z0-9:_.\\\\@-]{1,255}$/D', $name) === 1) {
            $units[$name] = $name;
        }
    }
    $units = array_slice(array_values($units), 0, 20);
    return ['total' => max(count($units), bk_ranged_int($raw['total'] ?? null, 0, 100000) ?? 0), 'units' => $units];
}

/**
 * A unit that has failed since the agent first sent the list. What had failed
 * before that is in the findings only: a new version of the agent must not
 * announce a fault that is months old.
 *
 * The services offered for a restart have a rule of their own. Those somebody
 * has named, so they are told at once. A unit nobody named, a nightly job for
 * example, is a warning and waits for the end of the quiet hours.
 *
 * The list does not say that a unit is running again. So one that is told to
 * be over is remembered for a day (`again`), and when it fails within it, its
 * next end waits a day. A job that fails every night is then told once.
 *
 * @param array<string, mixed> $st
 * @param array{total: int, units: list<string>}|null $failed bk_failed_units_read()
 * @param list<string> $offered the names in restart_services
 * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
 */
function bk_unit_rule(array $st, ?array $failed, array $offered, bool $in_window, int $now): array {
    if ($failed === null) {
        return [$st, []];
    }
    $first = $st['units_failed'] === null;
    $known = [];
    $due = [];
    $back = [];
    foreach ($failed['units'] as $name) {
        if (in_array($name, $offered, true) || in_array(preg_replace('/\.service$/D', '', $name), $offered, true)) {
            continue;
        }
        $row = $st['units_failed'][$name] ?? ['since' => $now, 'told' => $first ? null : false];
        if ($row['told'] === false && ($row['gone'] ?? null) !== null) {
            $row['since'] = $now;
        }
        $row['gone'] = null;
        if ($row['told'] === false && !$in_window && $now - (int)$row['since'] >= BK_MACHINE_HOLD_SECS) {
            $row['told'] = true;
            $due[] = $name;
        }
        $known[$name] = $row;
    }
    // A list cut at twenty names says nothing of the units that are not on it.
    $whole = $failed['total'] <= count($failed['units']);
    foreach (array_diff_key((array)$st['units_failed'], $known) as $name => $row) {
        $again = !empty($row['again']);
        if ($row['told'] === false && $whole && !$again) {
            continue;
        }
        $row['gone'] = $whole ? ($row['gone'] ?? $now) : null;
        if ($row['gone'] === null || $now - (int)$row['gone'] < ($again ? BK_UNIT_AGAIN_SECS : BK_UNIT_GONE_SECS) || $in_window) {
            $known[$name] = $row;
        } elseif ($row['told'] === true) {
            $back[] = (string)$name;
            if (!$again) {
                $known[$name] = ['told' => false, 'again' => true] + $row;
            }
        }
    }
    $st['units_failed'] = array_slice($known, 0, 40, true);
    $events = [];
    if ($due !== []) {
        $one = count($due) === 1;
        $events[] = bk_router_alert_event('unit_failed', 'unit_failed',
            $one ? "Služba {$due[0]} na serveru selhala." : 'Na serveru selhaly služby ' . bk_names_cs($due) . '.')
            + ['more' => "Důvod ukáže systemctl status {$due[0]}. Co hlásit nechcete, napište do IGNORE_UNITS v agent.cfg."];
    }
    if ($back !== []) {
        $events[] = bk_router_alert_event('unit_restored', 'unit_restored',
            count($back) === 1 ? "Služba {$back[0]} už selhání nehlásí." : 'Služby ' . bk_names_cs($back) . ' už selhání nehlásí.');
    }
    return [$st, $events];
}

/**
 * A disk that could be written to and now cannot. Linux switches it so after a
 * fault of the storage: the server still answers, and everything that writes
 * is broken. One that is read-only by design was never seen otherwise.
 *
 * @param array<string, mixed> $st
 * @param mixed $before filesystems of the report before
 * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
 */
function bk_readonly_rule(array $st, mixed $filesystems, mixed $before, bool $in_window, int $now): array {
    if (!is_array($filesystems)) {
        return [$st, []];
    }
    $modes = static function (mixed $list): array {
        $out = [];
        foreach (is_array($list) ? array_slice($list, 0, 64) : [] as $fs) {
            if (is_array($fs) && is_string($fs['mount'] ?? null) && is_bool($fs['ro'] ?? null)) {
                $out[mb_substr($fs['mount'], 0, 128)] = $fs['ro'];
            }
        }
        return $out;
    };
    $was = $modes($before);
    $known = [];
    $due = [];
    $back = [];
    foreach ($modes($filesystems) as $mount => $ro) {
        $row = $st['fs_readonly'][$mount] ?? null;
        if (!$ro) {
            if (!empty($row['told'])) {
                if ($in_window) {
                    $known[$mount] = $row;
                } else {
                    $back[] = (string)$mount;
                }
            }
            continue;
        }
        $row ??= ($was[$mount] ?? null) === false ? ['since' => $now, 'told' => false] : null;
        if ($row === null) {
            continue;
        }
        if (!$row['told'] && !$in_window && $now - (int)$row['since'] >= BK_MACHINE_HOLD_SECS) {
            $row['told'] = true;
            $due[] = (string)$mount;
        }
        $known[$mount] = $row;
    }
    $st['fs_readonly'] = $known !== [] ? $known : null;
    $events = [];
    if ($due !== []) {
        $events[] = bk_router_alert_event('fs_readonly', 'storage_failing',
            count($due) === 1 ? "Na oddíl {$due[0]} už nejde zapisovat, je jen pro čtení."
                : 'Na oddíly ' . bk_names_cs($due) . ' už nejde zapisovat, jsou jen pro čtení.')
            + ['more' => 'Linux to dělá po chybě úložiště. Zálohujte data a podívejte se do protokolu jádra (dmesg).'];
    }
    if ($back !== []) {
        $events[] = bk_router_alert_event('fs_writable', 'storage_recovered',
            (count($back) === 1 ? "Na oddíl {$back[0]}" : 'Na oddíly ' . bk_names_cs($back)) . ' jde zase zapisovat.');
    }
    return [$st, $events];
}

/** Two names and more as a Czech sentence lists them. Pure. */
function bk_names_cs(array $names): string {
    $last = array_pop($names);
    return implode(', ', $names) . ' a ' . $last;
}
