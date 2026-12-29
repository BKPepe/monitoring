import type { TimelineEvent } from '@/data/model';

/**
 * Titles and severity of the event types the server records.
 *
 * Kept out of the page for one reason: the map is the only place where a new
 * server event type becomes readable. A type nobody added here arrives with
 * its raw key as the title and a neutral severity - an agent that stopped
 * reporting once looked like a routine note that way.
 *
 * The severity comes from the recorded TYPE, never from the words: the same
 * event reads differently in the other language.
 */
type TranslateFn = (key: string, params?: Record<string, string | number> | string, fallback?: string) => string;

/** Types that are an outage of the thing being watched. */
const DOWN = [
  'status_changed_down',
  'wan_lost',
  'agent_disconnected',
  'dns_lost',
  'service_lost',
  // What a machine says of its own service and its own disk.
  'service_failed',
  'fs_readonly',
  'disk_smart_failed',
  'disk_emmc_eol',
];

/** Types that say something got worse, or that the router lost a guard. */
const WARNING = [
  'status_changed_warning',
  // Nobody knows the state: an agent went silent, a check could not run.
  'status_changed_unknown',
  'ssl_warning',
  'domain_warning',
  'threshold_exceeded',
  'lte_backup_lost',
  'latency_degraded',
  'config_change',
  'process_restarted',
  // Release 0.1.7 (contract X14 / alert sheet 2.2). A firewall that is not
  // loaded and a resolver that does not answer are warnings, not outages:
  // the monitor itself keeps answering, which is why nobody used to notice.
  'wan_link_degraded',
  'conntrack_full',
  'firewall_disabled',
  'dns_resolver_failed',
  'oom_kill',
  // A unit of systemd that nobody has named, a nightly job for example.
  'unit_failed',
  // The machine runs on, just not for long.
  'ups_on_battery',
  'disk_errors_growing',
  'disk_wear_high',
  'disk_temp_critical',
  'fs_full',
  // A public address gone from the router's WAN: the router keeps working,
  // only reaching it from the internet does not.
  'public_ipv4_lost',
  'wan_ipv6_lost',
  // The hosting's panel says the server is off and it stays off.
  'server_start_failed',
  // A service is down and its restart did not help, or the agent refused it.
  'service_restart_failed',
  'service_restart_gave_up',
  // The same for the WAN of a router that runs on its backup.
  'wan_restart_failed',
  'wan_restart_gave_up',
];

/** Types that say the thing is back. */
const UP = [
  'status_changed_up',
  'lte_backup_restored',
  'wan_restored',
  'wan_reconnected',
  'agent_connected',
  'dns_recovered',
  'latency_recovered',
  'cert_renewed',
  'maintenance_ended',
  'wan_link_restored',
  'conntrack_normal',
  'firewall_restored',
  'dns_resolver_restored',
  'public_ipv4_restored',
  'wan_ipv6_restored',
  'server_back',
  'service_restored',
  'unit_restored',
  'fs_writable',
  'ups_power_back',
  'disk_smart_ok',
  'disk_temp_normal',
  'fs_freed',
];

export function timelineSeverity(type: string): TimelineEvent['severity'] {
  if (DOWN.includes(type)) return 'down';
  if (WARNING.includes(type)) return 'warning';
  if (UP.includes(type)) return 'up';
  // Everything genuinely informational: a monitor added or edited, a service
  // discovered, a scheme upgrade, a remote action, a reboot.
  return 'info';
}

export function timelineTitle(type: string, t: TranslateFn): string {
  const titleByType: Record<string, string> = {
    status_changed_down: t('asset.event_outage', 'Výpadek služby'),
    status_changed_up: t('asset.tl_up', 'Obnovení provozu'),
    status_changed_warning: t('asset.event_degraded', 'Zhoršená odezva'),
    status_changed_maintenance: t('asset.tl_maintenance', 'Plánovaná údržba'),
    status_changed_unknown: t('asset.tl_unknown', 'Stav neznámý'),
    remote_action: t('asset.tl_remote_action', 'Vzdálená akce'),
    ssl_warning: t('asset.tl_ssl_warning', 'SSL varování'),
    domain_warning: t('asset.tl_domain_warning', 'Končí registrace domény'),
    threshold_exceeded: t('asset.tl_threshold', 'Překročen limit'),
    lte_backup_lost: t('asset.tl_lte_lost', 'LTE záloha nefunkční'),
    lte_backup_restored: t('asset.tl_lte_restored', 'LTE záloha obnovena'),
    wan_lost: t('asset.tl_wan_lost', 'Výpadek primárního připojení (WAN)'),
    wan_restored: t('asset.tl_wan_restored', 'Primární připojení (WAN) obnoveno'),
    monitor_added: t('asset.tl_monitor_added', 'Monitor přidán'),
    monitor_updated: t('asset.tl_monitor_updated', 'Monitor upraven'),
    monitor_archived: t('asset.tl_monitor_archived', 'Monitor archivován'),
    monitor_restored: t('asset.tl_monitor_restored', 'Monitor obnoven z archivu'),
    // The server logs twenty-three types; the map knew thirteen, so the rest
    // arrived with a raw key as their title and a neutral severity - an agent
    // that stopped reporting looked like a routine note.
    agent_connected: t('asset.tl_agent_connected', 'Agent se ozval'),
    agent_disconnected: t('asset.tl_agent_disconnected', 'Agent přestal hlásit'),
    dns_lost: t('asset.tl_dns_lost', 'DNS nefunguje'),
    dns_recovered: t('asset.tl_dns_recovered', 'DNS obnoveno'),
    latency_degraded: t('asset.tl_latency_degraded', 'Trvale zhoršená odezva'),
    latency_recovered: t('asset.tl_latency_recovered', 'Odezva zpět v normálu'),
    maintenance_ended: t('asset.tl_maintenance_ended', 'Údržba skončila'),
    service_discovered: t('asset.tl_service_discovered', 'Objevena běžící služba'),
    service_lost: t('asset.tl_service_lost', 'Služba zmizela'),
    process_restarted: t('asset.tl_process_restarted', 'Proces byl restartován'),
    cert_renewed: t('asset.tl_cert_renewed', 'Certifikát obnoven'),
    scheme_upgraded: t('asset.tl_scheme_upgraded', 'Přechod na HTTPS'),
    wan_reconnected: t('asset.tl_wan_reconnected', 'WAN se znovu připojila'),
    config_change: t('asset.tl_config_change', 'Změna konfigurace cíle'),
    config_changed: t('asset.tl_config_changed', 'Nastavení monitoru upraveno'),
    // Release 0.1.7 (contract X14). The three timeline-only types at the end
    // send no notification and no digest line, so this map is the only place
    // the user ever meets them.
    wan_link_degraded: t('asset.tl_wan_link_degraded', 'Port WAN spojen pomaleji'),
    wan_link_restored: t('asset.tl_wan_link_restored', 'Port WAN opět na plné rychlosti'),
    conntrack_full: t('asset.tl_conntrack_full', 'Tabulka spojení byla plná'),
    conntrack_normal: t('asset.tl_conntrack_normal', 'Tabulka spojení má zase místo'),
    firewall_disabled: t('asset.tl_firewall_disabled', 'Pravidla firewallu nebyla načtená'),
    firewall_restored: t('asset.tl_firewall_restored', 'Pravidla firewallu jsou opět načtená'),
    dns_resolver_failed: t('asset.tl_dns_resolver_failed', 'DNS resolver routeru neodpovídal'),
    dns_resolver_restored: t('asset.tl_dns_resolver_restored', 'DNS resolver routeru opět odpovídá'),
    router_rebooted: t('asset.tl_router_rebooted', 'Router se restartoval'),
    oom_kill: t('asset.tl_oom_kill', 'Došla paměť, systém ukončil proces'),
    // What a server says of itself (agent_alerts.php).
    server_rebooted: t('asset.tl_server_rebooted', 'Server se restartoval'),
    oom_kill_host: t('asset.tl_oom_kill_host', 'Hostiteli serveru došla paměť'),
    ups_on_battery: t('asset.tl_ups_on_battery', 'Napájení z baterie'),
    ups_power_back: t('asset.tl_ups_power_back', 'Napájení ze sítě je zpět'),
    service_failed: t('asset.tl_service_failed', 'Služba serveru spadla'),
    service_restored: t('asset.tl_service_restored', 'Služba serveru je v pořádku'),
    unit_failed: t('asset.tl_unit_failed', 'Služba systemd selhala'),
    unit_restored: t('asset.tl_unit_restored', 'Služba systemd je v pořádku'),
    // The disks and their partitions. A router has sent these since 0.1.7 and
    // every one of them arrived here as its raw key.
    disk_smart_failed: t('asset.tl_disk_smart_failed', 'Disk hlásí selhání SMART'),
    disk_smart_ok: t('asset.tl_disk_smart_ok', 'Disk už selhání nehlásí'),
    disk_errors_growing: t('asset.tl_disk_errors_growing', 'Na disku přibývají chyby'),
    disk_wear_high: t('asset.tl_disk_wear_high', 'Disk je opotřebený'),
    disk_emmc_eol: t('asset.tl_disk_emmc_eol', 'Paměť eMMC je na konci životnosti'),
    disk_temp_critical: t('asset.tl_disk_temp_critical', 'Disk se přehřívá'),
    disk_temp_normal: t('asset.tl_disk_temp_normal', 'Disk zchladl'),
    disk_replaced: t('asset.tl_disk_replaced', 'Disk byl vyměněn'),
    fs_full: t('asset.tl_fs_full', 'Oddíl je téměř plný'),
    fs_freed: t('asset.tl_fs_freed', 'Na oddílu je zase místo'),
    fs_readonly: t('asset.tl_fs_readonly', 'Na oddíl nejde zapisovat'),
    fs_writable: t('asset.tl_fs_writable', 'Na oddíl jde zase zapisovat'),
    // The router's public addresses. `ipv6_prefix_changed` was logged all
    // along and arrived here as its raw key.
    public_ipv4_lost: t('asset.tl_public_ipv4_lost', 'Router přišel o veřejnou IPv4'),
    public_ipv4_restored: t('asset.tl_public_ipv4_restored', 'Router má opět veřejnou IPv4'),
    wan_ipv6_lost: t('asset.tl_wan_ipv6_lost', 'WAN přišla o veřejnou IPv6'),
    wan_ipv6_restored: t('asset.tl_wan_ipv6_restored', 'WAN má opět veřejnou IPv6'),
    ipv6_prefix_changed: t('asset.tl_ipv6_prefix_changed', 'Změnil se IPv6 prefix'),
    // The panel of a rented server's hosting (hosting_panel.php).
    server_start: t('asset.tl_server_start', 'Příkaz k zapnutí serveru'),
    server_start_failed: t('asset.tl_server_start_failed', 'Server se nezapnul'),
    server_back: t('asset.tl_server_back', 'Server po zapnutí zase běží'),
    server_online: t('asset.tl_server_online', 'Dotaz na panel hostingu'),
    // A service on the server (service_restart.php).
    service_restart: t('asset.tl_service_restart', 'Monitoring restartoval službu'),
    service_restart_failed: t('asset.tl_service_restart_failed', 'Restart služby se nepovedl'),
    service_restart_gave_up: t('asset.tl_service_restart_gave_up', 'Monitoring už službu nerestartuje'),
    wan_restart: t('asset.tl_wan_restart', 'Pokyn k restartu WAN'),
    wan_restart_failed: t('asset.tl_wan_restart_failed', 'Router WAN nerestartoval'),
    wan_restart_gave_up: t('asset.tl_wan_restart_gave_up', 'Monitoring už WAN nerestartuje'),
  };
  return titleByType[type] ?? type;
}
