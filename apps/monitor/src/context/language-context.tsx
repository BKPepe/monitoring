import React, { createContext, useContext, useState } from 'react';
import { withCountedWords } from '@/lib/plural';
import { reloadIsComing } from '@/lib/stale-build';
import { addEnglish } from './english-half';
import { readInitialLanguage } from './initial-language';

export type Language = 'cs' | 'en';

interface LanguageContextType {
  lang: Language;
  setLang: (lang: Language) => void;
  t: (key: string, params?: Record<string, string | number> | string, fallbackEn?: string) => string;
}

const translations: Record<string, { cs: string; en: string }> = {
  // Navigation
  'nav.dashboard': { cs: 'Přehled', en: 'Dashboard' },
  'nav.infrastructure': { cs: 'Infrastruktura', en: 'Infrastructure' },
  'nav.websites': { cs: 'Weby a HTTP', en: 'Websites & HTTP' },
  'nav.status-pages': { cs: 'Stavové stránky', en: 'Status Pages' },
  'nav.incidents': { cs: 'Incidenty', en: 'Incidents' },
  'nav.insights': { cs: 'Upozornění', en: 'Alerts' },
  'nav.reports': { cs: 'Výkazy SLA', en: 'Reports & SLA' },
  'nav.users': { cs: 'Uživatelé', en: 'Users' },
  'nav.api-agents': { cs: 'API a agenti', en: 'API & Agents' },
  'nav.outgoing-messages': { cs: 'Odchozí zprávy', en: 'Outgoing messages' },
  'nav.settings': { cs: 'Nastavení', en: 'Settings' },

  // Common UI
  'common.loading': { cs: 'Načítám…', en: 'Loading…' },
  'common.not_measured': { cs: 'neměřeno', en: 'not measured' },
  'common.days_30': { cs: '30 dní', en: '30 days' },
  'common.days_7': { cs: '7 dní', en: '7 days' },
  'common.days_90': { cs: '90 dní', en: '90 days' },
  'common.critical': { cs: 'Kritické', en: 'Critical' },
  'common.login_required': { cs: 'Přihlášení vyžadováno', en: 'Login Required' },
  'common.outage': { cs: 'Výpadek', en: 'Outage' },
  'common.disk': { cs: 'Disk', en: 'Disk' },
  'common.health_of': { cs: 'Zdraví: {name}', en: 'Health: {name}' },
  'common.copy': { cs: 'Kopírovat', en: 'Copy' },
  'common.other': { cs: 'Ostatní', en: 'Other' },
  'common.monitor': { cs: 'Monitor', en: 'Monitor' },
  'common.yes': { cs: 'ano', en: 'yes' },
  'common.no_permission': { cs: 'Nedostatečná oprávnění', en: 'Insufficient Permissions' },
  'common.failed': { cs: 'Operace se nepodařila.', en: 'The operation failed.' },
  'common.version': { cs: 'Verze {version}', en: 'Version {version}' },
  'common.details': { cs: 'Podrobnosti', en: 'Details' },
  'common.off': { cs: 'Vypnuto', en: 'Off' },
  'common.description': { cs: 'Popis', en: 'Description' },
  'common.hide': { cs: 'Skrýt', en: 'Hide' },
  'common.state': { cs: 'Stav', en: 'State' },
  'common.saving': { cs: 'Ukládám…', en: 'Saving…' },
  'common.save': { cs: 'Uložit změny', en: 'Save Changes' },
  'common.cancel': { cs: 'Zrušit', en: 'Cancel' },
  'common.delete': { cs: 'Smazat', en: 'Delete' },
  'common.edit': { cs: 'Upravit', en: 'Edit' },
  'common.all': { cs: 'Vše', en: 'All' },
  'common.online': { cs: 'Online', en: 'Online' },
  'common.offline': { cs: 'Offline', en: 'Offline' },
  'common.warning': { cs: 'Varování', en: 'Warning' },
  'common.unknown': { cs: 'Neznámý', en: 'Unknown' },
  'common.actions': { cs: 'Akce', en: 'Actions' },
  'common.name': { cs: 'Název', en: 'Name' },
  'common.status': { cs: 'Stav', en: 'Status' },
  'common.target': { cs: 'Cíl', en: 'Target' },
  'common.type': { cs: 'Typ', en: 'Type' },

  // Human names of the monitor types, so no page has to print the stored enum
  // ("Typ: AGENT_SERVICE"). Same wording as the type picker in admin.php.
  'montype.web': { cs: 'Web (HTTP/S)', en: 'Website (HTTP/S)' },
  'montype.port': { cs: 'TCP port', en: 'TCP port' },
  'montype.dns': { cs: 'DNS dotaz', en: 'DNS query' },
  'montype.vps': { cs: 'Server s agentem', en: 'Server with agent' },
  'montype.openwrt': { cs: 'OpenWrt router', en: 'OpenWrt router' },
  'montype.agent_service': { cs: 'Služba pod agentem', en: 'Service under an agent' },
  'montype.teamspeak': { cs: 'TeamSpeak server', en: 'TeamSpeak server' },
  'montype.minecraft': { cs: 'Minecraft server', en: 'Minecraft server' },
  'montype.discord': { cs: 'Discord server', en: 'Discord server' },
  'montype.heartbeat': { cs: 'Heartbeat (úloha se hlásí)', en: 'Heartbeat (job reports itself)' },
  'common.category': { cs: 'Kategorie', en: 'Category' },
  'common.response': { cs: 'Odezva', en: 'Latency' },
  'common.last_check': { cs: 'Poslední kontrola', en: 'Last Check' },
  'common.last_change': { cs: 'Poslední změna stavu', en: 'Last Status Change' },
  'asset.ago_days': { cs: 'Před {d} {d:dnem|dny|dny}', en: '{d} {d:day|days} ago' },
  'asset.ago_months': { cs: 'Před {m} {m:měsícem|měsíci|měsíci}', en: '{m} {m:month|months} ago' },
  'common.cpu': { cs: 'Využití CPU', en: 'CPU Usage' },
  'common.ram': { cs: 'Využití RAM', en: 'RAM Usage' },
  'common.hdd': { cs: 'Využití disku', en: 'Disk Usage' },
  // Audit trail of user actions - it used to be visible only in the old
  // admin; React showed cron check results under the same name.
  'uaudit.title': { cs: 'Auditní protokol uživatelů', en: 'User audit log' },
  'uaudit.subtitle': {
    cs: 'Kdo se přihlásil, kdo co změnil. Včetně neúspěšných pokusů.',
    en: 'Who signed in, who changed what. Failed attempts included.',
  },
  'uaudit.empty': {
    cs: 'Zatím žádné záznamy. Přibudou při prvním přihlášení nebo změně nastavení.',
    en: 'No entries yet. They appear on the first sign-in or settings change.',
  },
  'uaudit.load_error': { cs: 'Protokol se nepodařilo načíst.', en: 'Could not load the audit log.' },
  'uaudit.forbidden': { cs: 'Protokol vidí jen administrátor.', en: 'Only an administrator can see the audit log.' },
  'uaudit.col_time': { cs: 'Čas', en: 'Time' },
  'uaudit.col_action': { cs: 'Akce', en: 'Action' },
  'uaudit.col_actor': { cs: 'Kdo', en: 'Who' },
  'uaudit.col_ip': { cs: 'IP', en: 'IP' },
  'uaudit.col_agent': { cs: 'Klient', en: 'Client' },
  'uaudit.login_success': { cs: 'Přihlášení', en: 'Sign-in' },
  'uaudit.login_failed': { cs: 'Neúspěšné přihlášení', en: 'Failed sign-in' },
  'uaudit.logout': { cs: 'Odhlášení', en: 'Sign-out' },
  'uaudit.monitor_created': { cs: 'Monitor vytvořen', en: 'Monitor created' },
  'uaudit.monitor_updated': { cs: 'Monitor upraven', en: 'Monitor updated' },
  'uaudit.monitor_deleted': { cs: 'Monitor smazán', en: 'Monitor deleted' },
  'uaudit.settings_updated': { cs: 'Nastavení změněno', en: 'Settings changed' },
  'uaudit.user_created': { cs: 'Uživatel vytvořen', en: 'User created' },
  'uaudit.user_updated': { cs: 'Uživatel upraven', en: 'User updated' },
  'uaudit.user_deleted': { cs: 'Uživatel smazán', en: 'User deleted' },
  'uaudit.password_reset': { cs: 'Žádost o obnovu hesla', en: 'Password reset requested' },
  'uaudit.setup_completed': { cs: 'Dokončena instalace', en: 'Setup completed' },
  'uaudit.annotation_created': { cs: 'Poznámka v grafu', en: 'Chart annotation' },
  // Metric explainers and the storage overview.
  'help.aria': { cs: 'Co znamená {metric}', en: 'What {metric} means' },
  'help.how': { cs: 'Jak:', en: 'How:' },
  'help.source': { cs: 'Odkud:', en: 'Source:' },
  'help.caveat': { cs: 'Pozor:', en: 'Note:' },
  'storage.smart': { cs: 'Zdraví disků (SMART)', en: 'Disk health (SMART)' },
  'storage.smart_install': {
    cs: 'Jakmile na stroji bude balíček smartmontools, začne agent zdraví disků hlásit sám.',
    en: 'Once the machine has the smartmontools package, the agent starts reporting disk health by itself.',
  },
  'storage.filesystems': { cs: 'Připojené oddíly', en: 'Mounted filesystems' },
  'storage.devices': { cs: 'Provoz po discích', en: 'Per-disk traffic' },
  'storage.device': { cs: 'Zařízení', en: 'Device' },
  'storage.read': { cs: 'Čtení', en: 'Read' },
  'storage.write': { cs: 'Zápis', en: 'Write' },
  'storage.top_writers': { cs: 'Nejvíc zapisující procesy', en: 'Top writing processes' },
  'storage.writers_note': {
    cs: 'Součet od spuštění procesu, ne aktuální rychlost.',
    en: 'Total since the process started, not a current rate.',
  },
  'storage.io_unsupported': {
    cs: 'Jádro tohoto zařízení neúčtuje zápisy po procesech (chybí CONFIG_TASK_IO_ACCOUNTING), takže tenhle údaj nejde získat. Celkový zápis na disky výše měřit lze.',
    en: 'This device kernel does not account writes per process (CONFIG_TASK_IO_ACCOUNTING is missing), so this cannot be measured. Total disk writes above still work.',
  },
  // Disk health (agent 0.1.7). The `storage.smart_*` sentences are picked by lib/disk-health.ts.
  'storage.smart_ok': { cs: 'SMART v pořádku', en: 'SMART OK' },
  'storage.smart_failing': {
    cs: 'SMART hlásí selhání – zálohujte a vyměňte disk',
    en: 'SMART reports a failure – back up and replace the disk',
  },
  'storage.smart_hot': {
    cs: 'Disk hlásí teplotu mimo své meze. Jiné varování nemá.',
    en: 'The disk reports a temperature outside its limits. It has no other warning.',
  },
  'storage.smart_standby': {
    cs: 'Disk spí – SMART se nečetl, aby se neroztočil. Hodnoty jsou z měření {ago}.',
    en: 'Disk asleep – SMART was not read so it stays asleep. Values are from a reading {ago}.',
  },
  'storage.smart_standby_never': {
    cs: 'Disk spí a ještě nebyl změřen.',
    en: 'The disk is asleep and has not been measured yet.',
  },
  'storage.smart_idle_skipped': {
    cs: 'Čeká na aktivitu disku – spící disk agent nebudí.',
    en: 'Waiting for disk activity – the agent never wakes a sleeping disk.',
  },
  'storage.smart_pending': {
    cs: 'SMART se čte poprvé, hodnoty přibudou během několika minut.',
    en: 'Reading SMART for the first time. Values arrive within minutes.',
  },
  'storage.smart_not_installed': {
    cs: 'Zdraví disku router nezjistí – chybí smartctl. Nainstalujte: {cmd}',
    en: 'The router cannot read disk health – smartctl is missing. Install: {cmd}',
  },
  'storage.smart_unsupported': {
    cs: 'Disk nebo jeho USB rámeček SMART nepředává.',
    en: 'The disk or its USB enclosure does not pass SMART through.',
  },
  'storage.smart_error': {
    cs: 'Čtení SMART selhalo, hodnoty jsou z posledního úspěšného čtení ({ago}).',
    en: 'Reading SMART failed, the values are from the last successful reading ({ago}).',
  },
  'storage.smart_error_never': {
    cs: 'Čtení SMART selhalo a žádné hodnoty zatím nejsou.',
    en: 'Reading SMART failed and there are no values yet.',
  },
  'storage.smart_stuck': {
    cs: 'smartctl neodpovídá déle než 15 minut.',
    en: 'smartctl has not answered for over 15 minutes.',
  },
  'storage.smart_not_applicable': { cs: 'Tento typ úložiště SMART nemá.', en: 'This kind of storage has no SMART.' },
  'storage.wear_estimate': { cs: 'odhad z atributu výrobce', en: 'estimate from a vendor attribute' },
  'storage.wear_unknown': { cs: 'neznámé', en: 'unknown' },
  'storage.wear_unknown_nodb': {
    cs: 'neznámé – chybí smartmontools-drivedb',
    en: 'unknown – smartmontools-drivedb is missing',
  },
  'storage.install_package': { cs: 'balíček {pkg}', en: 'the {pkg} package' },
  // Disk health (agent 0.1.7): the block per physical disk on the Storage card.
  'storage.disks': { cs: 'Disky', en: 'Disks' },
  'storage.transport_sata': { cs: 'SATA/mSATA', en: 'SATA/mSATA' },
  'storage.transport_usb': { cs: 'USB', en: 'USB' },
  'storage.transport_nvme': { cs: 'NVMe', en: 'NVMe' },
  'storage.transport_emmc': { cs: 'eMMC', en: 'eMMC' },
  'storage.transport_sd': { cs: 'SD karta', en: 'SD card' },
  'storage.transport_virtio': { cs: 'Virtuální', en: 'Virtual' },
  'storage.transport_other': { cs: 'Jiné', en: 'Other' },
  'storage.kind_ssd': { cs: 'SSD', en: 'SSD' },
  'storage.kind_hdd': { cs: 'HDD (rotační)', en: 'HDD (spinning)' },
  'storage.smart_age': { cs: 'SMART změřen {ago}', en: 'SMART read {ago}' },
  'storage.reading_ago': { cs: 'před {span}', en: '{span} ago' },
  'storage.written_daily': { cs: 'Zapsáno za den', en: 'Written per day' },
  'storage.temp_limit': { cs: 'limit {limit} °C', en: 'limit {limit} °C' },
  'storage.power_on': { cs: 'Doba provozu', en: 'Power-on time' },
  'storage.power_on_value': { cs: '{days} {days:den|dny|dní} ({hours} h)', en: '{days} {days:day|days} ({hours} h)' },
  'storage.power_cycles': { cs: 'Zapnutí', en: 'Power cycles' },
  'storage.unclean_of': {
    cs: 'z toho {n} {n:nečisté vypnutí|nečistá vypnutí|nečistých vypnutí}',
    en: '{n} of them ended uncleanly',
  },
  'storage.wear': { cs: 'Opotřebení', en: 'Wear' },
  'storage.emmc_wear': {
    cs: 'Opotřebení eMMC: {a} (typ A), {b} (typ B) · rezervní bloky {eol}',
    en: 'eMMC wear: {a} (type A), {b} (type B) · reserve blocks {eol}',
  },
  'storage.emmc_pre_eol_1': { cs: 'v normě', en: 'normal' },
  'storage.emmc_pre_eol_2': { cs: 'z 80 % spotřebované', en: '80 % consumed' },
  'storage.emmc_pre_eol_3': { cs: 'téměř vyčerpané', en: 'nearly exhausted' },
  'storage.reallocated': { cs: 'Přemapované sektory', en: 'Reallocated sectors' },
  'storage.pending': { cs: 'Čekající sektory', en: 'Pending sectors' },
  'storage.uncorrectable': { cs: 'Neopravitelné sektory', en: 'Uncorrectable sectors' },
  'storage.reported_uncorrect': { cs: 'Neopravitelné chyby čtení', en: 'Uncorrectable read errors' },
  'storage.crc_errors': { cs: 'Chyby přenosu (CRC)', en: 'Transfer (CRC) errors' },
  'storage.runtime_bad_blocks': { cs: 'Vadné bloky za běhu', en: 'Runtime bad blocks' },
  'storage.error_log': { cs: 'Záznamy v protokolu chyb', en: 'Error-log entries' },
  'storage.media_errors': { cs: 'Chyby média', en: 'Media errors' },
  'storage.spare': { cs: 'Rezervní kapacita', en: 'Spare capacity' },
  'storage.unchanged_days': { cs: 'beze změny {n} {n:den|dny|dní}', en: 'unchanged for {n} {n:day|days}' },
  'storage.written_total': { cs: 'Zapsáno za život disku', en: "Written over the disk's life" },
  'storage.written_source_attr': { cs: '(hlásí disk, atribut 241)', en: '(reported by the disk, attribute 241)' },
  'storage.written_per_day': {
    cs: 'průměrně {x} denně za celou dobu provozu',
    en: '{x} a day on average over its whole life',
  },
  'storage.written_7d': { cs: 'za 7 dní průměrně {x} denně', en: '7-day average {x} a day' },
  'storage.written_now': { cs: 'Zápis teď', en: 'Writing now' },
  'storage.partial_day': { cs: 'den neúplný (restart routeru)', en: 'incomplete day (router restart)' },
  'storage.selftest_never': {
    cs: 'Vlastní test disku se nikdy nespustil',
    en: 'The disk has never run a self-test',
  },
  'storage.selftest_count': { cs: 'Vlastní testy v protokolu: {n}', en: 'Self-tests in the log: {n}' },
  'storage.partition_unmounted': { cs: 'nepřipojený', en: 'not mounted' },
  'storage.read_only': { cs: 'jen pro čtení', en: 'read-only' },
  'storage.history': { cs: 'Historie disku', en: 'Disk history' },
  'storage.history_error': {
    cs: 'Historii disku se nepodařilo načíst.',
    en: 'Could not load the disk history.',
  },
  'storage.no_disks': { cs: 'Router nehlásí žádný disk.', en: 'The router reports no disk.' },
  'storage.disks_unreadable': {
    cs: 'Seznam disků se na routeru nepodařilo přečíst.',
    en: 'The disk list could not be read on the router.',
  },
  'storage.agent_outdated': {
    cs: 'Zdraví disků posílá agent 0.1.7 a novější.',
    en: 'Disk health needs agent 0.1.7 or newer.',
  },
  // Router recommendations. The rule texts themselves come from the server (rr_*), never from here.
  'rec.title': { cs: 'Doporučení pro router', en: 'Router recommendations' },
  'rec.subtitle': {
    cs: 'Z měření za posledních 7 dní ({from}–{to}) a z aktuálního nastavení. Stejný seznam chodí v pondělním e-mailu.',
    en: 'From the last 7 days of measurements ({from}–{to}) and the current configuration. The same list goes out in the Monday e-mail.',
  },
  'rec.severity_info': { cs: 'Pro informaci', en: 'For information' },
  'rec.measured': { cs: 'Zjištěno', en: 'Found' },
  'rec.action': { cs: 'Co udělat', en: 'What to do' },
  'rec.open_since': { cs: 'trvá od {date}', en: 'open since {date}' },
  'rec.info_group': { cs: 'Pro informaci ({n})', en: 'For information ({n})' },
  'rec.muted_group': { cs: 'Ztlumená ({n})', en: 'Muted ({n})' },
  'rec.mute': { cs: 'Ztlumit', en: 'Mute' },
  'rec.unmute': { cs: 'Zrušit ztlumení', en: 'Unmute' },
  'rec.mute_title': { cs: 'Ztlumit doporučení pro tento router', en: 'Mute this recommendation for this router' },
  'rec.mute_desc': {
    cs: 'Ztlumené doporučení zůstane vidět tady v seznamu „Ztlumená“, ale přestane chodit v pondělním e-mailu. Pokud se jeho závažnost zvýší, ozve se znovu.',
    en: 'A muted recommendation stays visible here under "Muted" but leaves the Monday e-mail. If its severity rises, it comes back.',
  },
  'rec.mute_reason': {
    cs: 'Důvod (nepovinný), např. „6 GHz obsluhuje jiný přístupový bod“',
    en: 'Reason (optional), e.g. "another access point serves 6 GHz"',
  },
  'rec.muted_by': { cs: 'Ztlumil(a) {who} dne {date}', en: 'Muted by {who} on {date}' },
  'rec.muted_reason': { cs: 'Důvod: {reason}', en: 'Reason: {reason}' },
  'rec.muted_inactive': {
    cs: 'Toto doporučení teď neplatí, ztlumení zůstává uložené.',
    en: 'This recommendation does not apply right now, the mute is kept.',
  },
  'rec.was_muted': { cs: 'Bylo ztlumené, ale závažnost vzrostla.', en: 'It was muted, but its severity rose.' },
  'rec.mute_failed': { cs: 'Ztlumení se nepodařilo uložit.', en: 'The mute could not be saved.' },
  'rec.all': { cs: 'Všechna doporučení', en: 'All recommendations' },
  'rec.none': { cs: 'Teď není co doporučit.', en: 'Nothing to recommend right now.' },
  'rec.few_days': {
    cs: 'Týdenní doporučení potřebují aspoň 4 dny měření – zatím jsou {days}.',
    en: 'Weekly recommendations need at least 4 days of measurements – {days} so far.',
  },
  'rec.agent_old': {
    cs: 'Doporučení posílá agent 0.1.7 a novější (router hlásí {version}).',
    en: 'Recommendations need agent 0.1.7 or newer (the router reports {version}).',
  },
  'rec.silent': {
    cs: 'Router se delší dobu neozval, doporučení nejde spočítat.',
    en: 'The router has not reported for a while, so recommendations cannot be computed.',
  },
  'rec.error': { cs: 'Doporučení se nepodařilo načíst.', en: 'Could not load recommendations.' },
  // WAN: kde končí rychlost linky (klasifikuje server, appka jen vykresluje).
  'wan.class_none': { cs: 'Bez omezení', en: 'No bottleneck' },
  'wan.class_link_limited': { cs: 'Strop linky', en: 'Link ceiling' },
  'wan.class_cpu_limited': { cs: 'Omezuje router (CPU)', en: 'Limited by the router (CPU)' },
  'wan.class_line_limited': { cs: 'Omezuje linka poskytovatele', en: 'Limited by the provider line' },
  'wan.class_inconclusive': { cs: 'Neprůkazné', en: 'Inconclusive' },
  'wan.verdict.plan_reached': {
    cs: 'Měření dosáhlo tarifu – router ani linka nebrzdí.',
    en: 'The measurement reached the plan – neither the router nor the line held it back.',
  },
  'wan.verdict.sqm_shaper': {
    cs: 'Rychlost odpovídá nastavenému omezení SQM. Je to záměr, ne závada.',
    en: 'The speed matches the configured SQM limit. That is intended, not a fault.',
  },
  'wan.verdict.wan_port': {
    cs: 'Rychlost odpovídá stropu WAN portu routeru.',
    en: 'The speed matches the ceiling of the router WAN port.',
  },
  'wan.verdict.packet_path': {
    cs: 'Jedno jádro vyčerpalo zpracování paketů v jádře systému. Platí pro provoz, který na routeru končí. Přeposílání pro zařízení za routerem se tímhle testem neměří.',
    en: 'One core ran out of headroom in the kernel network path. This is about traffic terminating on the router. Forwarding for the devices behind it is not measured by this test.',
  },
  'wan.verdict.test_client': {
    cs: 'Jedno jádro vyčerpal samotný měřicí klient – výsledek je dolní mez linky.',
    en: 'One core was used up by the measuring client itself – the result is a lower bound of the line.',
  },
  'wan.verdict.mixed': {
    cs: 'Jedno jádro bylo vytížené, ale nelze rozdělit, kolik patří klientovi a kolik zpracování paketů.',
    en: 'One core was saturated, but the split between the client and packet processing cannot be told.',
  },
  'wan.verdict.below_plan': {
    cs: 'Měření zůstalo pod tarifem a router měl přitom volno.',
    en: 'The measurement stayed below the plan while the router had headroom.',
  },
  'wan.verdict.upstream_loss': {
    cs: 'Odesílání se opakovaně ztrácelo (retransmise nad 1 %).',
    en: 'Upload segments were retransmitted repeatedly (over 1 %).',
  },
  'wan.verdict.no_result': {
    cs: 'Zatím není žádný použitelný výsledek měření.',
    en: 'There is no usable measurement yet.',
  },
  'wan.verdict.path_unverified': {
    cs: 'Nešlo ověřit, že měření šlo přes WAN – verdikt by mohl mluvit o jiné trase.',
    en: 'It could not be verified that the test used the WAN path – a verdict could describe a different route.',
  },
  'wan.verdict.background_traffic': {
    cs: 'Po lince šel během měření i jiný provoz, naměřená rychlost je proto jen dolní mez.',
    en: 'Other traffic shared the line during the test, so the measured speed is only a lower bound.',
  },
  'wan.verdict.minute_run_overlap': {
    cs: 'Během měření běžel i minutový sběr dat, čísla by byla zkreslená.',
    en: 'The minute data collection ran during the test, so the figures would be skewed.',
  },
  'wan.verdict.cpu_not_measured': {
    cs: 'K tomuto měření nejsou data o vytížení jader – router proto nelze ani obvinit, ani očistit.',
    en: 'This measurement has no per-core CPU data, so the router can be neither blamed nor cleared.',
  },
  'wan.verdict.cpu_borderline': {
    cs: 'Jádro bylo vytížené na hranici (80–90 %), na jednoznačný verdikt to nestačí.',
    en: 'A core was borderline busy (80–90 %), which is not enough for a clear verdict.',
  },
  'wan.verdict.no_plan_known': {
    cs: 'Není zadaná rychlost tarifu, takže se nic neoznačí za pomalé.',
    en: 'No plan speed is set, so nothing is called slow.',
  },
  'wan.verdict.not_enough_tests': {
    cs: 'Na verdikt jsou potřeba aspoň dvě platná měření.',
    en: 'A verdict needs at least two valid measurements.',
  },
  'wan.verdict.tests_disagree': {
    cs: 'Poslední měření se neshodují, společný verdikt z nich nevyjde.',
    en: 'The last measurements disagree, they give no common verdict.',
  },
  'wan.verdict.single_server': {
    cs: 'Měřilo se jen proti jednomu serveru – na obvinění linky to nestačí.',
    en: 'Only one test server was used – not enough to blame the line.',
  },
  'wan.verdict.server_limited': {
    cs: 'Servery se liší o víc než 15 %, limit je nejspíš na straně serveru.',
    en: 'The servers differ by more than 15 %, so the limit is most likely on the server side.',
  },
  'wan.verdict.server_capacity_unproven': {
    cs: 'Žádný z použitých serverů zatím rychlost tarifu nedodal, nemůže ji tedy vyvrátit.',
    en: 'None of the servers used has ever delivered the plan speed, so none of them can disprove it.',
  },
  'wan.verdict.port_plateau': {
    cs: 'Výsledky sedí na stropu gigabitového portu – něco v cestě má pomalejší port než tarif.',
    en: 'The results sit at a Gigabit port ceiling – something in the path has a port slower than the plan.',
  },
  'wan.confidence_high': { cs: 'vysoká jistota', en: 'high confidence' },
  'wan.confidence_medium': { cs: 'střední jistota', en: 'medium confidence' },
  'wan.confidence_low': { cs: 'nízká jistota', en: 'low confidence' },
  'wan.bar_measured': { cs: 'Naměřeno', en: 'Measured' },
  'wan.bar_plan': { cs: 'Tarif', en: 'Plan' },
  'wan.bar_port': { cs: 'Port', en: 'Port' },
  'wan.bar_sqm': { cs: 'SQM', en: 'SQM' },
  'wan.subtitle': {
    cs: 'Vyhodnocuje monitoring z měření rychlosti a z vytížení routeru. Měří se z routeru po drátě.',
    en: 'Evaluated here from speed measurements and the router load. Measured from the router, over the wire.',
  },
  'wan.loading': { cs: 'Načítám vyhodnocení linky…', en: 'Loading the line verdict…' },
  'wan.error': { cs: 'Vyhodnocení linky se nepodařilo načíst.', en: 'Could not load the line verdict.' },
  'wan.generated_at': { cs: 'Vyhodnoceno: {at}', en: 'Evaluated: {at}' },
  'wan.no_tests': { cs: 'Zatím žádné měření.', en: 'No measurement yet.' },
  'wan.based_on': { cs: 'Z {count} měření, poslední {at}.', en: 'From {count} measurement(s), last {at}.' },
  'wan.flag_no_cpu_headroom': {
    cs: 'Tarif sice vyšel, ale router při tom neměl volné jádro – rezervu nemá.',
    en: 'The plan was reached, but no core had headroom left – there is nothing to spare.',
  },
  'wan.no': { cs: 'ne', en: 'no' },
  'wan.on': { cs: 'zapnuto', en: 'on' },
  'wan.off': { cs: 'vypnuto', en: 'off' },
  'wan.unknown': { cs: 'neznámo', en: 'unknown' },
  'wan.ev_squeeze': { cs: 'Přetížení fronty paketů', en: 'Packet queue overruns' },
  'wan.ev_drops': { cs: 'Zahozené pakety při zpracování', en: 'Packets dropped while processing' },
  'wan.ev_ring_drops': { cs: 'Přetečení fronty síťovky', en: 'Network card ring overflows' },
  'wan.ev_retrans': { cs: 'Opakované odeslání', en: 'Retransmitted segments' },
  'wan.ev_background': { cs: 'Provoz na pozadí', en: 'Background traffic' },
  'wan.ev_path': { cs: 'Ověřeno, že měření šlo přes WAN', en: 'Verified that the test used the WAN path' },
  'wan.cpu_title': { cs: 'Vytížení jader během měření', en: 'Per-core load during the test' },
  'wan.cpu_turris': {
    cs: 'Vytížení jader se neměřilo: tenhle test spustil Turris OS, ne monitoring.',
    en: 'Per-core load was not sampled: this test was started by Turris OS, not by the monitoring.',
  },
  'wan.cpu_missing': {
    cs: 'K poslednímu měření nejsou data o jádrech.',
    en: 'The last test carries no per-core data.',
  },
  'wan.cpu_core': { cs: 'jádro {n}', en: 'core {n}' },
  'wan.cpu_user': { cs: 'Měřicí klient', en: 'Measuring client' },
  'wan.cpu_system': { cs: 'Systém', en: 'System' },
  'wan.cpu_packets': { cs: 'Zpracování paketů', en: 'Packet processing' },
  'wan.avg_hidden': {
    cs: 'Průměr přes všechna jádra ({avg} %) by tohle schoval.',
    en: 'The all-core average ({avg} %) would have hidden this.',
  },
  'wan.path_title': { cs: 'Cesta paketů', en: 'Packet path' },
  'wan.path_port': { cs: 'WAN port', en: 'WAN port' },
  'wan.path_steering': { cs: 'Rozdělování paketů mezi jádra', en: 'Packet steering across cores' },
  'wan.path_offload': { cs: 'Flow offloading', en: 'Flow offloading' },
  'wan.path_flowtable': { cs: 'flowtable', en: 'flowtable' },
  'wan.path_sqm': { cs: 'SQM (tvarování provozu)', en: 'SQM (traffic shaping)' },
  'wan.limits_title': { cs: 'Co z toho nepoznáte', en: 'What this does not tell you' },
  'wan.limits_wifi': {
    cs: 'Rychlost Wi-Fi ani rychlost jednotlivých zařízení – měří se z routeru po drátě.',
    en: 'Wi-Fi speed or the speed of individual devices – this is measured from the router, over the wire.',
  },
  'wan.limits_forwarding': {
    cs: 'Kolik router přepošle zařízením za sebou. Test končí na routeru, přeposílání se při něm neměří.',
    en: 'How much the router forwards to the devices behind it. The test terminates on the router.',
  },
  'wan.limits_lan': {
    cs: 'Drátové porty do LAN zvládnou nejvýš {mbit} Mbit/s.',
    en: 'The wired LAN ports do at most {mbit} Mbit/s.',
  },
  'wan.plan_title': { cs: 'Rychlost tarifu', en: 'Plan speed' },
  'wan.plan_hint': {
    cs: 'Bez tarifu se nic neoznačí za pomalé – verdikt pak jen popisuje, co se naměřilo.',
    en: 'Without a plan nothing is called slow – the verdict then only describes what was measured.',
  },
  'wan.plan_down': { cs: 'Stahování (Mbit/s)', en: 'Download (Mbit/s)' },
  'wan.plan_up': { cs: 'Odesílání (Mbit/s)', en: 'Upload (Mbit/s)' },
  'wan.plan_ok_pct': {
    cs: 'Podíl tarifu, který se počítá jako dodaný (%)',
    en: 'Share of the plan that counts as delivered (%)',
  },
  'wan.plan_ok_hint': {
    cs: 'Prázdné = 85 %. Zadejte „běžně dostupnou rychlost“ ze smlouvy, jinak bude poskytovatel v mezích smlouvy označen za pomalého.',
    en: 'Empty = 85 %. Use the "commonly available speed" from your contract, otherwise a provider within its contract is called slow.',
  },
  'wan.plan_save': { cs: 'Uložit tarif', en: 'Save the plan' },
  'wan.plan_saved': { cs: 'Uloženo.', en: 'Saved.' },
  'wan.plan_invalid': {
    cs: 'Rychlost zadejte celým číslem 1–100000, podíl 30–100, nebo nechte pole prázdné.',
    en: 'Enter a whole number 1–100000 for a rate, 30–100 for the share, or leave the field empty.',
  },
  'wan.plan_save_failed': { cs: 'Tarif se nepodařilo uložit.', en: 'Could not save the plan.' },
  // Rychlost linky z routeru (librespeed-cli).
  'speed.title': { cs: 'Rychlost linky', en: 'Line speed' },
  'speed.subtitle': {
    cs: 'Měří router pomocí librespeed-cli. Historii drží monitoring, router jen dočasně.',
    en: 'Measured by the router via librespeed-cli. History lives here, the router keeps it only temporarily.',
  },
  'speed.line': { cs: 'Linka', en: 'Line' },
  'speed.line_guess': {
    cs: 'Proběhl během výpadku WAN, takže nejspíš přes LTE – odhad, ne měření.',
    en: 'It ran during a WAN outage, so most likely over LTE – a guess, not a measurement.',
  },
  'speed.line_mixed': { cs: 'WAN i LTE', en: 'WAN and LTE' },
  'speed.last_backup': {
    cs: 'Naposledy přes LTE zálohu: ↓ {down} · ↑ {up} ({at})',
    en: 'Last over the LTE backup: ↓ {down} · ↑ {up} ({at})',
  },
  'speed.download': { cs: 'Stahování', en: 'Download' },
  'speed.upload': { cs: 'Odesílání', en: 'Upload' },
  'speed.ping': { cs: 'Odezva', en: 'Ping' },
  'speed.jitter': { cs: 'rozptyl {v} ms', en: 'jitter {v} ms' },
  'speed.period': { cs: 'Období', en: 'Period' },
  'speed.week': { cs: 'Týden', en: 'Week' },
  'speed.month': { cs: 'Měsíc', en: 'Month' },
  'speed.avg_down': { cs: 'Průměr ↓', en: 'Avg ↓' },
  'speed.avg_up': { cs: 'Průměr ↑', en: 'Avg ↑' },
  'speed.range': { cs: 'Rozsah ↓', en: 'Range ↓' },
  'speed.samples': { cs: 'Měření', en: 'Samples' },
  'speed.last': { cs: 'Poslední měření: {at}', en: 'Last measurement: {at}' },
  'speed.error': { cs: 'Naměřené rychlosti se nepodařilo načíst.', en: 'Could not load the measured speeds.' },
  'speed.recent_title': { cs: 'Posledních {n} měření', en: 'Last {n} measurements' },
  'speed.when': { cs: 'Kdy', en: 'When' },
  'speed.server': { cs: 'Server', en: 'Server' },
  'speed.server_not_recorded': {
    cs: 'nezaznamenáno (agent 0.1.6 a starší)',
    en: 'not recorded (agent 0.1.6 or older)',
  },
  'speed.started_by': { cs: 'Spustil', en: 'Started by' },
  'speed.started_turris': { cs: 'Turris OS', en: 'Turris OS' },
  'speed.started_agent': { cs: 'Monitoring', en: 'Monitoring' },
  'common.refresh': { cs: 'Obnovit', en: 'Refresh' },
  'common.close': { cs: 'Zavřít', en: 'Close' },

  // Buttons & Status Labels
  'btn.login': { cs: 'Přihlásit se', en: 'Log In' },
  'status.healthy': { cs: 'Všechny systémy v pořádku', en: 'All Systems Operational' },

  // Banner
  'banner.load_failed': { cs: 'Stav infrastruktury se nepodařilo načíst', en: 'Failed to load infrastructure status' },

  // Dashboard
  'dashboard.loading_monitors': { cs: 'Načítám monitory…', en: 'Loading monitors…' },
  'dashboard.loading_uptime': { cs: 'Načítám historii dostupnosti…', en: 'Loading uptime history…' },
  // Level 3 - single metric detail.
  'metric.back': { cs: 'Zpět na zařízení', en: 'Back to device' },
  'metric.load_failed': { cs: 'Metriku se nepodařilo načíst', en: 'Could not load the metric' },
  'metric.loading': { cs: 'Načítám měření…', en: 'Loading measurements…' },
  'metric.series_failed': { cs: 'Měření se nepodařilo načíst.', en: 'Failed to load the measurements.' },
  'metric.no_data': {
    cs: 'Pro tuto metriku a období nejsou naměřená data',
    en: 'No measurements for this metric and period',
  },
  'metric.current': { cs: 'Aktuální', en: 'Current' },
  'metric.average': { cs: 'Průměr', en: 'Average' },
  'metric.unit': { cs: 'Jednotka', en: 'Unit' },
  // "What was running at that moment" - the answer the chart alone cannot give.
  'culprits.title': { cs: 'Co v tu chvíli běželo', en: 'What was running then' },
  'culprits.pick': {
    cs: 'Klepnutím do grafu zjistíte, co v tu chvíli běželo.',
    en: 'Click in the chart to see what was running at that moment.',
  },
  'culprits.loading': { cs: 'Hledám, co běželo…', en: 'Looking up what was running…' },
  'culprits.failed': { cs: 'Nepodařilo se načíst.', en: 'Could not load.' },
  'culprits.empty': {
    cs: 'Pro tuhle chvíli nemáme uložené procesy - agent tehdy nehlásil nebo je záznam starší než retence.',
    en: 'No process samples stored for this moment - the agent was not reporting then, or the record is older than the retention.',
  },
  'culprits.empty_pruned': {
    cs: 'V tomhle okně už zbyly jen záznamy ze špiček a žádná tu nebyla.',
    en: 'Only peak samples remain in this window, and there was no peak here.',
  },
  'culprits.window': {
    cs: 'Okno {from} – {to}, nejvyšší naměřená hodnota za tu dobu.',
    en: 'Window {from} - {to}, highest reading in that time.',
  },
  'culprits.pruned_note': { cs: 'Starší data jsou prořezaná na špičky.', en: 'Older data is thinned to peaks.' },
  'metric.protocol_split': { cs: 'Podle protokolu', en: 'By protocol' },
  'metric.protocol_split_note': {
    cs: 'Tenhle graf měří provoz na WAN rozhraní, zatímco počty podle protokolu jdou přes všechna rozhraní včetně LAN. Součet IPv4 a IPv6 proto bývá vyšší a není to chyba měření.',
    en: 'This chart measures traffic on the WAN interface, while the per-protocol counters cover every interface including the LAN. The IPv4 + IPv6 sum is therefore usually higher, and that is not a measurement error.',
  },
  'metric.related': { cs: 'Další metriky tohoto zařízení', en: 'Other metrics of this device' },
  'metric.counter_note': {
    cs: 'Jde o počítadlo - graf ukazuje přírůstek mezi měřeními, ne celkovou hodnotu. Po restartu zařízení se bod přeskočí, aby nevznikla špička, která se nestala.',
    en: 'This is a counter - the chart shows the increment between measurements, not the total. After a device restart the point is skipped so no spike appears that never happened.',
  },
  'metric.daily_since': {
    cs: '{period}: data od {date}. Starší dny nejsou změřené, graf začíná až tam.',
    en: '{period}: data from {date}. Older days were not measured, the chart starts there.',
  },
  'metric.daily_note': {
    cs: 'Pro období delší než 30 dní je jeden bod denní průměr - syrová měření se po 30 dnech mažou.',
    en: 'For periods longer than 30 days each point is a daily average - raw measurements are purged after 30 days.',
  },
  // A step metric (X8) already stores the increment, so its buckets are sums.
  'metric.step_note': {
    cs: 'Jde o přírůstek od minulého hlášení - bod v grafu je součet za dané období, ne průměrná hodnota.',
    en: 'This is the increase since the previous report - a point in the chart is the sum over its period, not an average.',
  },
  'metric.daily_note_step': {
    cs: 'Pro období delší než 30 dní je jeden bod denní součet - syrová měření se po 30 dnech mažou.',
    en: 'For periods longer than 30 days each point is a daily sum - raw measurements are purged after 30 days.',
  },
  'metric.average_step': { cs: 'Průměrný přírůstek', en: 'Average increase' },
  // Hour-by-day heatmap on the metric detail.
  'metric.heatmap_title': { cs: 'Denní rytmus (30 dní)', en: 'Daily rhythm (30 days)' },
  'metric.heatmap_note': {
    cs: 'Jedno pole je průměr jedné hodiny (u počítadel přírůstek za hodinu). Barevná škála jde od nejnižší po nejvyšší naměřenou hodnotu (viz čísla u legendy), ne od nuly - jinak by se u metriky kolísající v úzkém pásmu žádný rytmus neukázal. Okno je vždy posledních 30 dní bez ohledu na zvolené období grafu - starší syrová měření se mažou.',
    en: 'One cell is one hour’s average (for counters the hourly increment). The colour ramp spans the lowest to the highest measured value (see the numbers by the legend), not zero to maximum - otherwise a metric that varies within a narrow band would show no rhythm at all. The window is always the last 30 days regardless of the chart period - older raw samples are purged.',
  },
  'metric.log_lines_title': {
    cs: 'Chybové řádky z posledního hlášení',
    en: 'Error lines from the latest report',
  },
  'metric.log_lines_failed': { cs: 'Řádky z logu se nepodařilo načíst.', en: 'The log lines could not be loaded.' },
  'metric.heatmap_failed': { cs: 'Denní rytmus se nepodařilo načíst.', en: 'Could not load the daily rhythm.' },
  'metric.heatmap_empty': {
    cs: 'Za posledních 30 dní nejsou žádná měření po hodinách',
    en: 'No hourly measurements in the last 30 days',
  },
  'metric.heatmap_samples': { cs: '{count} {count:vzorek|vzorky|vzorků}', en: '{count} {count:sample|samples}' },
  'metric.heatmap_empty_legend': {
    cs: 'prázdné pole = hodina bez měření',
    en: 'empty cell = an hour with no measurement',
  },
  'metric.heatmap_sr': {
    cs: 'Heatmapa po hodinách za 30 dní, naměřeno od {min} do {max} {unit}.',
    en: 'Hourly heatmap over 30 days, measured from {min} to {max} {unit}.',
  },
  // Value histogram on the metric detail.
  'metric.hist_title': { cs: 'Rozložení hodnot', en: 'Value distribution' },
  'metric.hist_note': {
    cs: 'Kolik měření zvoleného období padlo do jednotlivých pásem hodnot. Dva vrcholy znamenají střídání dvou režimů - to průměr v grafu nahoře neukáže.',
    en: 'How many measurements of the selected period fell into each value band. Two peaks mean two alternating regimes - the average in the chart above cannot show that.',
  },
  'metric.hist_empty': {
    cs: 'Pro histogram je ve zvoleném období příliš málo měření',
    en: 'Too few measurements in the selected period for a histogram',
  },
  'metric.hist_measurements': { cs: 'měření', en: 'measurements' },
  'metric.hist_aria': { cs: 'Histogram naměřených hodnot', en: 'Histogram of measured values' },
  // Correlations between the metrics of one device.
  'corr.title': { cs: 'Co se hýbalo spolu s touto metrikou', en: 'What moved together with this metric' },
  'corr.from_period': {
    cs: 'Spočítáno z {samples} měření, která agent poslal za zvolené období.',
    en: 'Computed from {samples} measurements the agent sent over the selected period.',
  },
  'corr.from_days': {
    cs: 'Spočítáno z {samples} měření, která agent poslal za posledních {days} dní. Starší se ukládají jen jako denní průměry, a ty se porovnat nedají.',
    en: 'Computed from {samples} measurements the agent sent over the last {days} days. Older ones are kept only as daily averages, and those cannot be compared.',
  },
  'corr.note': {
    cs: 'Číslo je míra souběhu od -1 do +1: kladné znamená, že metriky rostly společně, záporné, že šly proti sobě. Souběh ale neříká nic o příčině - obojí může mít společného původce, nebo jít o náhodu.',
    en: 'The number rates how closely the two moved, from -1 to +1: positive means they rose together, negative that they went opposite ways. Moving together says nothing about cause - both may share a third cause, or it may be coincidence.',
  },
  'corr.truncated': {
    cs: 'Zobrazeno {shown} nejsilnějších z {total} porovnávaných metrik.',
    en: 'Showing the {shown} strongest of {total} compared metrics.',
  },
  'corr.no_samples': {
    cs: 'Za zvolené období nejsou od agenta žádná měření, ze kterých by šlo počítat.',
    en: 'The agent sent no measurements for the selected period, so there is nothing to compute from.',
  },
  'corr.no_samples_days': {
    cs: 'Za posledních {days} dní tu nejsou žádná měření, ze kterých by šlo počítat. Starší se ukládají jen jako denní průměry.',
    en: 'There are no measurements from the last {days} days to compute from. Older ones are kept only as daily averages.',
  },
  'corr.no_others': {
    cs: 'Toto zařízení nehlásí žádnou další metriku, se kterou by šlo porovnávat.',
    en: 'This device reports no other metric to compare against.',
  },
  'corr.reason_constant': {
    cs: 'hodnota se za tu dobu nezměnila, vztah nelze spočítat',
    en: 'the value did not change in that time, so no relationship can be computed',
  },
  'corr.reason_few': {
    cs: 'měření se překrývají jen v {pairs} bodech, na výpočet je to málo',
    en: 'the measurements overlap in only {pairs} points, too few to compute from',
  },
  'corr.bar_title': { cs: 'Míra souběhu {value}', en: 'Moved together by {value}' },
  // Chart notes on the metric detail (annotations).
  'ann.add': { cs: 'Přidat poznámku', en: 'Add a note' },
  'ann.mode_cancel': { cs: 'Zrušit režim poznámky', en: 'Cancel note mode' },
  'ann.mode_hint': {
    cs: 'Klikněte do grafu na okamžik, ke kterému poznámka patří',
    en: 'Click the moment in the chart the note belongs to',
  },
  'ann.at': { cs: 'Poznámka k okamžiku', en: 'Note for the moment' },
  'ann.placeholder': {
    cs: 'Co se v tu chvíli stalo (deploy, výměna disku, změna konfigurace…)',
    en: 'What happened at that moment (deploy, disk swap, config change…)',
  },
  'ann.save': { cs: 'Uložit poznámku', en: 'Save note' },
  'ann.save_failed': { cs: 'Poznámku se nepodařilo uložit.', en: 'Could not save the note.' },
  'ann.list_title': { cs: 'Poznámky v grafu', en: 'Chart notes' },
  'ann.delete': { cs: 'Smazat poznámku', en: 'Delete note' },
  'ann.legend_note': {
    cs: 'Poznámka má v grafu vlastní barvu. Výpadky a varování jsou plné červené čáry, ostatní události tečkované.',
    en: 'A note has a colour of its own in the chart. Outages and warnings are solid red lines, other events are dotted.',
  },
  // Screen-reader-only labels. They are invisible, so their missing translation
  // was invisible too - an English user with a screen reader heard Czech.
  'search.dialog_title': { cs: 'Vyhledávání', en: 'Search' },
  // Verejna status stranka (nahrazuje legacy index.php).
  'public.title': { cs: 'Stav služeb', en: 'Service status' },
  // Tab / search-result title prefix while something is down (W1-G4).
  'public.doc_title_down_one': { cs: '({count}) výpadek', en: '({count}) outage' },
  'public.doc_title_down_few': { cs: '({count}) výpadky', en: '({count}) outages' },
  'public.doc_title_down_other': { cs: '({count}) výpadků', en: '({count}) outages' },
  'public.updated': { cs: 'Aktualizováno {at}', en: 'Updated {at}' },
  'public.loading': { cs: 'Zjišťuji stav…', en: 'Checking status…' },
  'public.all_ok': { cs: 'Všechny systémy jsou online', en: 'All systems are online' },
  // The count with its noun in the form the count takes (1 služba, 2 služby,
  // 5 služeb); one form for every count printed "1 služeb mimo provoz".
  'public.services_one': { cs: '{count} služba', en: '{count} service' },
  'public.services_few': { cs: '{count} služby', en: '{count} services' },
  'public.services_other': { cs: '{count} služeb', en: '{count} services' },
  'public.degraded': { cs: '{services} mimo provoz', en: '{services} down' },
  // One service down: the headline names it. "Řešíme" only when an open
  // incident covers every service that is down.
  'public.down_named': { cs: '{name} mimo provoz', en: '{name} is down' },
  // A dash stays with the words before it, a line never begins with one.
  'public.down_named_handled': {
    cs: '{name} mimo provoz\u00a0– řešíme',
    en: '{name} is down\u00a0– we are on it',
  },
  'public.handled_suffix': { cs: '{text}\u00a0– řešíme', en: '{text}\u00a0– we are on it' },
  'public.load_error': { cs: 'Data se nepodařilo načíst.', en: 'Could not load the data.' },
  // W1-A1: a failed request is its own verdict, never "all online".
  'public.state_unknown': { cs: 'Stav se nepodařilo zjistit', en: 'Could not determine the status' },
  'public.state_unknown_stale': {
    cs: 'Níže je poslední známý stav. Další pokus proběhne za minutu.',
    en: 'Below is the last known status. The next attempt runs in a minute.',
  },
  'public.partial': { cs: 'Provoz je částečně omezen', en: 'Service is partially degraded' },
  // R4: a page that lists no service (its selection private or deleted) is not "all online".
  'public.empty': { cs: 'Na této stránce nejsou žádné veřejné služby', en: 'This page lists no public services' },
  // R3: the stored states while nothing checks them (cron stopped) are not "online".
  'public.unverified': { cs: 'Stav služeb nelze ověřit', en: 'Service status cannot be verified' },
  'public.unverified_desc': {
    cs: 'Pravidelné kontroly v poslední době neproběhly. Níže je poslední známý stav.',
    en: 'The regular checks have not run lately. Below is the last known status.',
  },
  // The same headline when nobody says why (no freshness flag, or the server's
  // verdict is 'unknown'): no cause the page does not know.
  'public.unverified_desc_unknown': {
    cs: 'Aktuální stav teď nelze ověřit. Níže je poslední známý stav.',
    en: 'The current status cannot be verified right now. Below is the last known status.',
  },
  // Nothing on the page was measured yet, so there is no last known state either.
  'public.unverified_desc_waiting': {
    cs: 'Služby na této stránce zatím čekají na data.',
    en: 'The services on this page are still waiting for data.',
  },
  // A ?page= whose selection did not arrive: what failed, never why.
  'public.unverified_desc_page': {
    cs: 'Výběr služeb této stránky se nepodařilo načíst. Další pokus proběhne za minutu.',
    en: "This page's selection of services could not be loaded. The next attempt runs in a minute.",
  },
  'public.partial_desc': {
    cs: '{services} hlásí zhoršení nebo neznámý stav',
    en: '{services} degraded or in an unknown state',
  },
  'public.services_failed': { cs: 'Seznam služeb se nepodařilo načíst.', en: 'Could not load the list of services.' },
  'public.stat_uptime': { cs: 'Dostupnost 30 dní', en: 'Availability, 30 days' },
  'public.regions_failed': {
    cs: 'Místa měření se nepodařilo načíst.',
    en: 'Could not load the measurement locations.',
  },
  'public.regions': { cs: 'Místa měření', en: 'Measurement locations' },
  'public.loading_services': { cs: 'Načítám služby…', en: 'Loading services…' },
  'public.rss': { cs: 'RSS kanál výpadků', en: 'Outage RSS feed' },
  'public.no_history': { cs: 'Historie zatím není k dispozici', en: 'No history available yet' },
  'public.history_failed': {
    cs: 'Denní historii dostupnosti se nepodařilo načíst.',
    en: 'Could not load the daily availability history.',
  },
  'public.uptime_strip_aria': {
    cs: 'Dostupnost po dnech, posledních {days} dní',
    en: 'Daily availability, last {days} days',
  },
  'public.discord_online': { cs: '{n} online', en: '{n} online' },
  'public.incidents_failed': {
    cs: 'Incidenty se nepodařilo načíst. Ohlášený incident tu teď nemusí být vidět.',
    en: 'Failed to load the incidents. An announced incident may not be visible here right now.',
  },
  'public.incidents_stale': {
    cs: 'Incidenty se nepodařilo obnovit, platí poslední známý stav.',
    en: 'The incidents could not be refreshed, the last known state applies.',
  },
  'public.windows_failed': {
    cs: 'Dostupnost v procentech se nepodařilo načíst.',
    en: 'Could not load the availability percentages.',
  },
  'public.events_failed': { cs: 'Poslední události se nepodařilo načíst.', en: 'Failed to load the recent events.' },
  'public.in_maintenance': { cs: '{services} v plánované údržbě', en: '{services} in planned maintenance' },
  'public.maintenance_until': { cs: '(do {until})', en: '(until {until})' },
  'public.auto_refresh': { cs: 'obnovuje se každou minutu', en: 'refreshes every minute' },
  'public.footer_rights': { cs: 'Všechna práva vyhrazena.', en: 'All rights reserved.' },
  'public.powered_by': { cs: 'Poháněno', en: 'Powered by' },
  'public.ts_clients': { cs: 'Připojení klienti', en: 'Connected clients' },
  'public.win_24h': { cs: '24 h', en: '24 h' },
  'public.win_since': {
    cs: 'Data od {date}, delší okna pokrývají jen tuto dobu.',
    en: 'Data from {date}, the longer windows cover only this time.',
  },
  'public.latency_30d': { cs: 'Odezva 30 dní', en: 'Latency 30 days' },
  'public.latency_hint': {
    cs: 'Každý bod je denní průměr odezvy, čísla vpravo nahoře jsou nejlepší a nejhorší den. Mezera je den bez měření.',
    en: 'Each point is the average response of one day, the numbers at the top right are the best and the worst day. A gap is a day without measurements.',
  },
  'public.upcoming_maintenance': { cs: 'Plánovaná údržba', en: 'Scheduled maintenance' },
  'public.upd_open': { cs: 'Nahlášeno', en: 'Reported' },
  'public.upd_investigating': { cs: 'Vyšetřuje se', en: 'Investigating' },
  'public.upd_identified': { cs: 'Příčina nalezena', en: 'Identified' },
  'public.upd_monitoring': { cs: 'Sledujeme', en: 'Monitoring' },
  'public.postmortem': { cs: 'Co se stalo (postmortem)', en: 'What happened (postmortem)' },
  'public.announce_info': { cs: 'Oznámení', en: 'Announcement' },
  'public.announce_warning': { cs: 'Upozornění', en: 'Notice' },
  'public.now_lasts': { cs: 'Trvá {time}.', en: 'Ongoing for {time}.' },
  'public.now_since': { cs: '{lasts}, od {at}', en: '{lasts}, since {at}' },
  'public.now_more': { cs: 'Další v seznamu níže: {n}.', en: 'More in the list below: {n}.' },
  'public.taken_over': { cs: 'Řešíme to od {at}.', en: 'We have been on it since {at}.' },
  'public.updates_earlier': { cs: 'Předchozí zprávy ({n})', en: 'Earlier updates ({n})' },
  'public.online_of': { cs: '{online} z {total} online', en: '{online} of {total} online' },
  'public.waiting': { cs: 'čeká na data: {n}', en: 'waiting for data: {n}' },
  'public.days_ago': { cs: 'před {days} dny', en: '{days} days ago' },
  'public.today': { cs: 'dnes', en: 'today' },
  'public.strip_legend': {
    cs: 'Sloupek je jeden den, vpravo je dnešek. Čím je vyšší, tím delší výpadek ten den byl. Barvu má jen to, co ještě trvá.',
    en: 'A bar is one day, today is on the right. The taller it is, the longer the outage that day. Only what is still going on has a colour.',
  },
  'public.past_outages': { cs: 'Dřívější výpadky', en: 'Past outages' },
  'public.past_last': { cs: 'poslední skončil {ago}', en: 'the last one ended {ago}' },
  'public.past_lasted': { cs: 'trval {time}', en: 'lasted {time}' },
  'public.past_until': { cs: 'do {at}', en: 'until {at}' },
  'public.score_title': { cs: 'Skóre a dostupnost', en: 'Score and availability' },
  'public.score_note': { cs: '{score} ze 100', en: '{score} of 100' },
  'public.uptime_note': { cs: 'všechny služby {pct} % za 30 dní', en: 'all services {pct} % in 30 days' },
  'pubsub.box_title': { cs: 'Upozornění na výpadky e-mailem', en: 'Outage notifications by e-mail' },
  'pubsub.box_placeholder': { cs: 'vas@email.cz', en: 'you@example.com' },
  'pubsub.box_subscribe': { cs: 'Odebírat', en: 'Subscribe' },
  // One neutral wording for every outcome: the server must not reveal whether
  // the address was new, already subscribed, or in the resend cooldown.
  'pubsub.box_check_inbox': {
    cs: 'Žádost jsme přijali. Pokud vám přijde e-mail, otevřete odkaz a na stránce potvrďte odběr.',
    en: 'Request received. If you receive an e-mail, open the link and confirm your subscription on the page.',
  },
  'pubsub.box_hint': {
    cs: 'Upozorníme vás na výpadky a obnovení služeb. Odkaz pro odhlášení najdete v\u00a0každém upozornění.',
    en: 'We only send outage and recovery alerts. Each alert contains an unsubscribe link.',
  },
  'pubsub.no_token': {
    cs: 'Odkazu chybí token. Použijte celý odkaz z e-mailu.',
    en: 'The link is missing its token. Use the complete link from the e-mail.',
  },
  'pubsub.go_status': { cs: 'Přejít na stav služeb', en: 'Go to service status' },
  'pubsub.confirm_title': { cs: 'Potvrzení odběru', en: 'Confirm subscription' },
  'pubsub.confirm_hint': {
    cs: 'Kliknutím potvrdíte odběr upozornění na výpadky pro tuto e-mailovou adresu.',
    en: 'Clicking confirms outage notifications for this e-mail address.',
  },
  'pubsub.confirm_btn': { cs: 'Potvrdit odběr', en: 'Confirm subscription' },
  'pubsub.working': { cs: 'Potvrzuji…', en: 'Confirming…' },
  'pubsub.confirmed': {
    cs: 'Odběr je potvrzený. Při výpadku a obnovení služeb vám přijde e-mail.',
    en: 'Subscription confirmed. You will get an e-mail on outages and recoveries.',
  },
  'pubsub.unsub_title': { cs: 'Odhlášení odběru', en: 'Unsubscribe' },
  'pubsub.unsub_hint': {
    cs: 'Kliknutím zrušíte odběr upozornění na výpadky pro tuto e-mailovou adresu.',
    en: 'Clicking cancels outage notifications for this e-mail address.',
  },
  'pubsub.unsub_btn': { cs: 'Odhlásit odběr', en: 'Unsubscribe' },
  'pubsub.working_unsub': { cs: 'Odhlašuji…', en: 'Unsubscribing…' },
  'pubsub.unsubscribed': {
    cs: 'Odběr je zrušený. Žádné další e-maily nepřijdou.',
    en: 'Unsubscribed. No further e-mails will arrive.',
  },
  'sp.subscribers_title': { cs: 'Veřejní odběratelé e-mailů', en: 'Public e-mail subscribers' },
  'sp.subscribers_desc': {
    cs: 'Návštěvníci přihlášení k upozorněním na výpadky (double opt-in). Smazání = okamžité odhlášení.',
    en: 'Visitors subscribed to outage notifications (double opt-in). Deleting unsubscribes immediately.',
  },
  'sp.subscribers_none': { cs: 'Zatím žádní odběratelé.', en: 'No subscribers yet.' },
  'sp.subscribers_pending': { cs: 'čeká na potvrzení', en: 'awaiting confirmation' },
  'sp.subscriber_delete': { cs: 'Smazat odběratele', en: 'Delete subscriber' },
  'sp.subscriber_delete_failed': { cs: 'Odběratele se nepodařilo smazat.', en: 'The subscriber could not be deleted.' },
  'sp.subscribers_load_failed': {
    cs: 'Seznam odběratelů se nepodařilo načíst.',
    en: 'The list of subscribers could not be loaded.',
  },
  'sp.badge_title': { cs: 'Vložitelný odznak stavu', en: 'Embeddable status badge' },
  'sp.badge_desc': {
    cs: 'SVG obrázek s aktuálním stavem — vložte jako <img> kamkoliv. Obnovuje se po minutě.',
    en: 'An SVG image with the live status — embed it as <img> anywhere. Refreshes every minute.',
  },
  'sp.badge_alt': { cs: 'Odznak stavu', en: 'Status badge' },
  'sp.badge_monitor_hint': {
    cs: 'Odznak jedné služby: přidejte &monitor_id=ID, anglická verze: &lang=en.',
    en: 'Single-service badge: append &monitor_id=ID. English wording: &lang=en.',
  },
  'profile.title': { cs: 'Můj účet', en: 'My account' },
  'profile.subtitle': {
    cs: 'Kontaktní údaje, heslo, dvoufázové ověření a odběry notifikací.',
    en: 'Contact details, password, two-factor auth and notification subscriptions.',
  },
  'profile.load_error': { cs: 'Profil se nepodařilo načíst.', en: 'Failed to load the profile.' },
  'profile.login_required': { cs: 'Přihlášení vyžadováno', en: 'Login required' },
  'profile.login_required_desc': {
    cs: 'Nastavení účtu je dostupné jen přihlášeným uživatelům.',
    en: 'Account settings are available to signed-in users only.',
  },
  'profile.saved': { cs: 'Profil uložen.', en: 'Profile saved.' },
  'profile.saved_password': {
    cs: 'Heslo je změněné. Ostatní přihlášení tohoto účtu tím skončila.',
    en: 'The password is changed. Every other sign-in of this account has ended.',
  },
  'profile.save_failed': { cs: 'Uložení se nezdařilo.', en: 'Saving failed.' },
  'profile.contact_title': { cs: 'Kontaktní údaje a notifikace', en: 'Contact details and notifications' },
  'profile.email': { cs: 'E-mail', en: 'E-mail' },
  'profile.phone': { cs: 'Telefon (SMS)', en: 'Phone (SMS)' },
  'profile.whatsapp_key': { cs: 'WhatsApp API klíč (CallMeBot)', en: 'WhatsApp API key (CallMeBot)' },
  'profile.whatsapp_key_set': { cs: 'Uložen - prázdné pole = beze změny', en: 'Stored - leave empty to keep it' },
  'profile.whatsapp_key_unset': { cs: 'Nenastaven', en: 'Not set' },
  'profile.email_lang': { cs: 'Jazyk e-mailů', en: 'E-mail language' },
  'profile.email_lang_telegram': {
    cs: 'Jazyk e-mailů a zpráv do Telegramu',
    en: 'Language of e-mails and Telegram messages',
  },
  'profile.email_lang_default': { cs: 'Podle globálního nastavení', en: 'Follow the global setting' },
  'profile.sms_enabled': { cs: 'Posílat SMS notifikace', en: 'Send SMS notifications' },
  'profile.whatsapp_enabled': { cs: 'Posílat WhatsApp notifikace', en: 'Send WhatsApp notifications' },
  'profile.password_title': { cs: 'Změna hesla', en: 'Change password' },
  'profile.password_hint': {
    cs: 'Vyplňte jen při změně.',
    en: 'Fill in only to change it.',
  },
  'profile.email_change_hint': {
    cs: 'Uložení nové adresy bude chtít stávající heslo.',
    en: 'Saving a new address will ask for your current password.',
  },
  'profile.old_password': { cs: 'Stávající heslo', en: 'Current password' },
  'profile.old_password_hint': {
    cs: 'Potvrzuje změnu e-mailu nebo hesla.',
    en: 'Confirms the change of e-mail or password.',
  },
  'profile.new_password': { cs: 'Nové heslo', en: 'New password' },
  'profile.confirm_password': { cs: 'Nové heslo znovu', en: 'New password again' },
  'profile.pw_mismatch': { cs: 'Nová hesla se neshodují.', en: 'The new passwords do not match.' },
  'profile.save_btn': { cs: 'Uložit profil', en: 'Save profile' },
  'profile.oauth_title': { cs: 'Přihlašování přes externí účet', en: 'Sign-in with an external account' },
  'profile.oauth_linked': {
    cs: 'Účet je propojený - přihlásíte se i bez hesla.',
    en: 'Account is linked - you can sign in without a password.',
  },
  'profile.oauth_hint': {
    cs: 'Propojení umožní přihlášení přes externí účet místo hesla.',
    en: 'Linking lets you sign in with an external account instead of a password.',
  },
  'profile.oauth_none': {
    cs: 'Na tomto serveru není přihlášení přes externí účet nastavené.',
    en: 'Sign-in with an external account is not set up on this server.',
  },
  'profile.link_hint': { cs: 'Propojení vyžaduje aktuální heslo.', en: 'Linking requires your current password.' },
  'profile.link_failed': { cs: 'Propojení se nepodařilo zahájit.', en: 'Could not start linking.' },
  'profile.link_with': { cs: 'Propojit {provider}', en: 'Link {provider}' },
  'profile.unlink_btn': { cs: 'Odpojit účet', en: 'Unlink account' },
  'profile.unlink_hint': { cs: 'Odpojení vyžaduje aktuální heslo.', en: 'Unlinking requires the current password.' },
  'profile.unlink_failed': { cs: 'Odpojení se nezdařilo.', en: 'Unlinking failed.' },
  'uaudit.password_changed': { cs: 'Heslo změněno', en: 'Password changed' },
  'uaudit.profile_updated': { cs: 'Profil upraven', en: 'Profile updated' },
  'uaudit.oauth_unlinked': { cs: 'OAuth odpojen', en: 'OAuth unlinked' },
  'uaudit.telegram_linked': { cs: 'Telegram propojen', en: 'Telegram linked' },
  'uaudit.telegram_unlinked': { cs: 'Telegram odpojen', en: 'Telegram unlinked' },
  // The account's own chat in Telegram (components/telegram-card.tsx).
  'telegram.chip_none': { cs: 'Nepropojeno', en: 'Not linked' },
  'telegram.chip_waits': { cs: 'Čeká na Start', en: 'Waiting for Start' },
  'telegram.chip_linked': { cs: 'Propojeno', en: 'Linked' },
  'telegram.chip_failing': { cs: 'Nedochází', en: 'Not arriving' },
  'telegram.intro': {
    cs: 'Upozornění vám mohou chodit rovnou do chatu v Telegramu. Aplikace otevře bota a vy v něm stisknete Start.',
    en: 'Alerts can come straight to your chat in Telegram. The app opens the bot and you press Start in it.',
  },
  'telegram.link': { cs: 'Propojit Telegram', en: 'Link Telegram' },
  'telegram.no_bot': {
    cs: 'Správce tu zatím nenastavil bota, od kterého by zprávy chodily.',
    en: 'An administrator has not set up a bot to send the messages yet.',
  },
  'telegram.no_bot_admin': {
    cs: 'Nejdřív uložte v Nastavení token bota. Vlastní chat si pak tady propojí každý sám.',
    en: 'First save the token of a bot in Settings. Everybody then links their own chat here.',
  },
  'telegram.bot_gone': {
    cs: 'Bot v Nastavení není, takže sem teď nic nechodí.',
    en: 'There is no bot in Settings, so nothing comes here now.',
  },
  'telegram.to_settings': { cs: 'Otevřít Nastavení', en: 'Open Settings' },
  'telegram.problem_token': {
    cs: 'Telegram token bota nezná. Správce ho musí v Nastavení opravit.',
    en: 'Telegram does not know the token of the bot. An administrator has to correct it in Settings.',
  },
  'telegram.problem_taken': {
    cs: 'Zprávy tohoto bota čte někdo jiný, takže by se tu o Startu nikdo nedozvěděl. Každá instalace monitoringu potřebuje vlastního bota.',
    en: 'Somebody else reads the messages of this bot, so nobody here would learn about Start. Each installation of the monitoring needs a bot of its own.',
  },
  'telegram.problem_no_answer': {
    cs: 'Telegram teď neodpovídá. Zkuste to za chvíli.',
    en: 'Telegram does not answer right now. Try again in a while.',
  },
  'telegram.open': { cs: 'Otevřít Telegram', en: 'Open Telegram' },
  'telegram.scan': {
    cs: 'Telegram máte jen v telefonu? Naskenujte jím kód a stiskněte Start.',
    en: 'Telegram only on your phone? Scan the code with it and press Start.',
  },
  'telegram.qr_alt': { cs: 'QR kód, který otevře bota v Telegramu', en: 'QR code that opens the bot in Telegram' },
  'telegram.waits': {
    cs: 'Čeká se na Start v Telegramu. Odkaz platí do {at}.',
    en: 'Waiting for Start in Telegram. The link works until {at}.',
  },
  'telegram.new_link': { cs: 'Vytvořit nový odkaz', en: 'Make a new link' },
  'telegram.linked_now': {
    cs: 'Telegram je propojený. Monitory pro něj vyberete níž v odběrech.',
    en: 'Telegram is linked. Choose its monitors in the subscriptions below.',
  },
  'telegram.expired': {
    cs: 'Start nikdo nestiskl včas. Zkuste to znovu.',
    en: 'Nobody pressed Start in time. Try again.',
  },
  'telegram.tested': {
    cs: 'Telegram zprávu převzal. Podívejte se do chatu.',
    en: 'Telegram took the message. Have a look at the chat.',
  },
  'telegram.who': {
    cs: 'Chat patří: {name}. Propojený od {at}.',
    en: 'The chat belongs to {name}. Linked since {at}.',
  },
  'telegram.last_sent': {
    cs: 'Poslední zprávu z {at} Telegram převzal.',
    en: 'Telegram took the last message of {at}.',
  },
  'telegram.last_unknown': {
    cs: 'Na poslední zprávu z {at} Telegram nestihl odpovědět, takže není jisté, jestli přišla.',
    en: 'Telegram did not answer in time about the last message of {at}, so it may or may not have arrived.',
  },
  'telegram.last_failed': {
    cs: 'Poslední zpráva z {at} neprošla.',
    en: 'The last message of {at} did not get through.',
  },
  'telegram.fix_blocked': {
    cs: 'Bota máte v Telegramu zablokovaného. Odblokujte ho a pošlete si zkušební zprávu.',
    en: 'You have blocked the bot in Telegram. Unblock it and send yourself a test message.',
  },
  'telegram.fix_relink': {
    cs: 'Bot tenhle chat nezná, nejspíš ho správce vyměnil za jiného. Propojte chat znovu.',
    en: 'The bot does not know this chat, an administrator has probably replaced it. Link the chat again.',
  },
  'telegram.fix_test': {
    cs: 'Jestli to trvá, ukáže zkušební zpráva.',
    en: 'A test message shows whether it still happens.',
  },
  'telegram.shared': {
    cs: 'Je to zároveň společný chat z Nastavení, takže sem chodí upozornění na všechny monitory. Nic nepřijde dvakrát. Vypínač a výběr monitorů začnou platit, až bude společný chat jiný.',
    en: 'This is also the shared chat from Settings, so alerts about every monitor come here. Nothing comes twice. The switch and the choice of monitors start to matter once the shared chat is another one.',
  },
  'telegram.switch': { cs: 'Posílat mi zprávy do Telegramu', en: 'Send me messages to Telegram' },
  'telegram.test': { cs: 'Poslat zkušební zprávu', en: 'Send a test message' },
  'telegram.relink': { cs: 'Propojit znovu', en: 'Link again' },
  'telegram.unlink': { cs: 'Odpojit', en: 'Unlink' },
  'reauth.title': { cs: 'Potvrďte heslo', en: 'Confirm your password' },
  'reauth.body': {
    cs: 'Tahle změna se týká přístupu k účtu nebo k datům. Heslo pak platí 10 minut i pro další takové změny.',
    en: 'This change concerns access to the account or the data. The password then covers such changes for 10 minutes.',
  },
  'reauth.label': { cs: 'Vaše heslo', en: 'Your password' },
  'reauth.submit': { cs: 'Potvrdit', en: 'Confirm' },
  'reauth.wrong': { cs: 'Nesprávné heslo.', en: 'Wrong password.' },
  'reauth.failed': { cs: 'Heslo se nepodařilo ověřit.', en: 'The password could not be checked.' },
  'reauth.optional_hint': {
    cs: 'Pole můžete nechat prázdné. Když bude heslo potřeba, aplikace se na něj zeptá.',
    en: 'You can leave this empty. If the password is needed, the app will ask for it.',
  },
  'uaudit.filter_aria': { cs: 'Filtr záznamů', en: 'Filter entries' },
  'uaudit.filter_security': { cs: 'Přihlášení a zabezpečení', en: 'Sign-ins & security' },
  'uaudit.filter_changes': { cs: 'Změny konfigurace', en: 'Configuration changes' },
  'uaudit.filter_destructive': { cs: 'Mazání a selhání', en: 'Deletions & failures' },
  'uaudit.count': { cs: '{n} {n:záznam|záznamy|záznamů}', en: '{n} {n:entry|entries}' },
  'uaudit.newest_only': {
    cs: 'Jen nejnovějších {n} záznamů, starší tu nejsou.',
    en: 'Only the newest {n} entries, older ones are not here.',
  },
  'uaudit.empty_filter': { cs: 'Filtru neodpovídá žádný záznam.', en: 'No entries match the filter.' },
  'uaudit.page': { cs: 'Strana {page} / {pages}', en: 'Page {page} / {pages}' },
  'public.hosting_limits': { cs: 'Čerpání limitů hostingu', en: 'Hosting limit usage' },
  'hosting.no_limit': { cs: 'bez limitu', en: 'no limit' },
  'hosting.whole_server': { cs: 'celý server', en: 'whole server' },
  'hosting.load': { cs: 'load {load}, jádra: {cores}', en: 'load {load}, cores: {cores}' },
  'public.cp_bandwidth': { cs: 'Přenos', en: 'Bandwidth' },
  'public.cp_inodes': { cs: 'Inody', en: 'Inodes' },
  'public.cp_processes': { cs: 'Procesy', en: 'Processes' },
  'public.show_more_events': { cs: 'Zobrazit další ({n})', en: 'Show more ({n})' },
  'sp.field_display': { cs: 'Zobrazené sekce', en: 'Visible sections' },
  'sp.main_page': { cs: 'Hlavní veřejná stránka', en: 'Main public page' },
  'sp.main_page_desc': {
    cs: 'Služby, které mají v nastavení monitoru zapnuté „Zobrazit na veřejné stavové stránce“ - to, co uvidí návštěvník.',
    en: 'The services whose monitor has "Show on the public status page" on - what a visitor sees.',
  },
  'sp.opt_incidents': { cs: 'Incidenty a oznámení', en: 'Incidents and announcements' },
  'sp.opt_uptime': { cs: 'Pásy dostupnosti (30 dní)', en: 'Availability strips (30 days)' },
  'sp.opt_detail_level': { cs: 'Detail služeb', en: 'Service detail' },
  'sp.detail_full': {
    cs: 'Stav + rozbalovací detail a vytížení',
    en: 'Status + expandable detail and usage',
  },
  'sp.detail_status': { cs: 'Jen stav a dostupnost', en: 'Status and availability only' },
  // Setting a password from an invitation.
  'setpw.title': { cs: 'Nastavení hesla', en: 'Set your password' },
  'setpw.too_short': { cs: 'Heslo musí mít alespoň 8 znaků.', en: 'The password must be at least 8 characters.' },
  'setpw.mismatch': { cs: 'Hesla se neshodují.', en: 'The passwords do not match.' },
  'setpw.failed': { cs: 'Heslo se nepodařilo nastavit.', en: 'Could not set the password.' },
  'setpw.done': { cs: 'Heslo bylo nastaveno.', en: 'Your password has been set.' },
  'setpw.go_login': { cs: 'Přihlásit se', en: 'Sign in' },
  'setpw.new_link': { cs: 'Poslat nový odkaz', en: 'Send a new link' },
  'setpw.new_link_hint': {
    cs: 'Pozvánka platí 48 hodin, odkaz pro nové heslo 2 hodiny. Nový odkaz přijde na e-mail, který je u účtu.',
    en: 'An invitation is valid for 48 hours, a link for a new password for 2 hours. The new link goes to the e-mail address of the account.',
  },
  'setpw.confirm': { cs: 'Heslo znovu', en: 'Repeat password' },
  'setpw.saving': { cs: 'Nastavuji…', en: 'Setting…' },
  'setpw.submit': { cs: 'Nastavit heslo', en: 'Set password' },
  // 2FA for the logged-in user.
  'totp.title': { cs: 'Dvoufázové ověření (2FA)', en: 'Two-factor authentication (2FA)' },
  'totp.on': { cs: 'Zapnuto', en: 'Enabled' },
  'totp.off': { cs: 'Vypnuto', en: 'Disabled' },
  'totp.hint': {
    cs: 'Přihlášení bude kromě hesla chtít i 6místný kód z autentikační aplikace.',
    en: 'Signing in will require a 6-digit code from an authenticator app in addition to the password.',
  },
  'totp.enable': { cs: 'Zapnout 2FA', en: 'Enable 2FA' },
  'totp.disable': { cs: 'Vypnout 2FA', en: 'Disable 2FA' },
  'totp.scan': {
    cs: 'Naskenujte kód v aplikaci (Google/Microsoft Authenticator, Aegis…) a potvrďte kódem.',
    en: 'Scan the code in your app (Google/Microsoft Authenticator, Aegis…) and confirm with a code.',
  },
  'totp.qr_alt': { cs: 'QR kód pro autentikační aplikaci', en: 'QR code for the authenticator app' },
  'totp.confirm': { cs: 'Potvrdit a zapnout', en: 'Confirm and enable' },
  'totp.enable_hint': { cs: 'Zapnutí vyžaduje aktuální heslo.', en: 'Enabling requires your current password.' },
  'totp.code_label': { cs: 'Kód z aplikace', en: 'Code from the app' },
  'totp.codes_hint': {
    cs: 'Uložte si záložní kódy - zobrazí se jen teď. Každý funguje jednou a nahradí kód z aplikace, když přijdete o telefon.',
    en: 'Save your recovery codes - they are shown only now. Each works once and stands in for the app code when you lose your phone.',
  },
  'totp.codes_copy': { cs: 'Zkopírovat kódy', en: 'Copy codes' },
  'totp.codes_done': { cs: 'Mám je uložené', en: 'I saved them' },
  'totp.regen': { cs: 'Vygenerovat nové kódy', en: 'Generate new codes' },
  'totp.regen_hint': {
    cs: 'Nová sada zneplatní všechny staré kódy. Vyžaduje aktuální heslo.',
    en: 'A new set invalidates all old codes. Requires the current password.',
  },
  'totp.remaining': {
    cs: '{n:Zbývá|Zbývají|Zbývá} {n} {n:záložní kód|záložní kódy|záložních kódů}.',
    en: '{n} recovery {n:code|codes} remaining.',
  },
  'totp.remaining_zero': {
    cs: 'Bez nich vás ztráta telefonu odřízne od účtu.',
    en: 'Without them, losing your phone locks you out.',
  },
  'uaudit.totp_recovery_used': { cs: 'Přihlášení záložním kódem', en: 'Signed in with a recovery code' },
  'uaudit.totp_recovery_regenerated': { cs: 'Nové záložní kódy', en: 'New recovery codes' },
  'totp.disable_hint': { cs: 'Vypnutí vyžaduje aktuální heslo.', en: 'Disabling requires your current password.' },
  'public.f_version': { cs: 'Verze', en: 'Version' },
  'public.f_motd': { cs: 'Popis (MOTD)', en: 'Description (MOTD)' },
  'public.f_voice_channels': { cs: 'Obsazené hlasové kanály', en: 'Voice channels in use' },
  'public.f_model': { cs: 'Model', en: 'Model' },
  'public.f_os': { cs: 'Systém', en: 'System' },
  'public.f_last_check': { cs: 'Poslední kontrola', en: 'Last check' },
  'public.f_last_change': { cs: 'Poslední změna stavu', en: 'Last status change' },
  'public.recent_events': { cs: 'Poslední události', en: 'Recent events' },
  'public.event_warn': { cs: 'Zhoršení', en: 'Degraded' },
  'public.event_duration': { cs: ' (trvání {min} min)', en: ' (lasted {min} min)' },
  'public.view_charts': { cs: 'Zobrazit grafy metrik', en: 'View metric charts' },
  'public.open_detail': { cs: 'Otevřít detail služby', en: 'Open service detail' },
  'public.toggle_detail': { cs: 'Rozbalit detail', en: 'Toggle detail' },
  'public.page_not_found': { cs: 'Stránka nenalezena', en: 'Page not found' },
  'public.page_not_found_desc': {
    cs: 'Tato stavová stránka neexistuje nebo není veřejná.',
    en: 'This status page does not exist or is not public.',
  },
  // NetPulse redesign of the public page (w2m): the services heading with its
  // period switch, the row figures, the public services score, the probe places.
  'public.services': { cs: 'Služby', en: 'Services' },
  'public.history_range': { cs: 'Období historie', en: 'History period' },
  'public.range_30d': { cs: 'Posledních 30 dní', en: 'Last 30 days' },
  'public.range_90d': { cs: 'Posledních 90 dní', en: 'Last 90 days' },
  'public.history_range_failed': {
    cs: 'Historii za {days} dní se nepodařilo načíst, zobrazeno posledních {shown} dní.',
    en: 'Could not load the {days}-day history, showing the last {shown} days.',
  },
  'public.uptime_90d': { cs: 'Dostupnost 90 dní', en: 'Availability, 90 days' },
  'public.response': { cs: 'Odezva', en: 'Response time' },
  'public.latency_90d': { cs: 'Odezva 90 dní', en: 'Latency 90 days' },
  'public.maintenance_from': { cs: 'od {from}', en: 'from {from}' },
  // The score of the public set only (availability, latency, alerts, data
  // freshness) - named so, not as the health of the whole network.
  'public.health_caption': { cs: 'Skóre veřejných služeb', en: 'Public services score' },
  'public.health_failed': { cs: 'Skóre se nepodařilo načíst.', en: 'Could not load the score.' },
  'public.health_stale': {
    cs: 'Obnovení skóre selhalo, platí poslední známé.',
    en: 'The score could not be refreshed, this is the last known one.',
  },
  'public.health_scored': { cs: 'Hodnoceno služeb: {scored} z {total}', en: 'Services scored: {scored} of {total}' },
  'public.region_rate': { cs: 'Úspěšné kontroly za 30 dní', en: 'Successful checks, 30 days' },
  'public.region_last': { cs: 'naposledy {ago}', en: 'last check {ago}' },
  'dashboard.title': { cs: 'Přehled služeb', en: 'Service overview' },
  'dashboard.total_monitors': { cs: 'Monitorů celkem', en: 'Total Monitors' },
  'dashboard.monitors_hint': { cs: '{healthy} běží · mimo provoz {down}', en: '{healthy} running · {down} down' },
  'dashboard.healthy_pct': { cs: 'Zdravých', en: 'Healthy' },
  'dashboard.healthy_of_total': {
    cs: '{healthy} z {total} monitorů běží',
    en: '{healthy} of {total} monitors running',
  },
  'dashboard.avg_response': { cs: 'Průměrná odezva', en: 'Average Latency' },
  'dashboard.uptime_30d': { cs: 'Uptime (30 dní)', en: '30-Day Uptime' },
  'dashboard.search_placeholder': { cs: 'Hledat monitory…', en: 'Search monitors…' },
  'dashboard.active_alerts': { cs: 'Aktivní výstrahy', en: 'Active alerts' },
  'dashboard.no_active_alerts': {
    cs: 'Žádné aktivní výstrahy — všechny sledované služby jsou online.',
    en: 'No active alerts — all monitored services are online.',
  },
  'incidents.some_unknown': { cs: 'Stav neznámý: {n}', en: 'State unknown: {n}' },
  'incidents.monitors_failed': {
    cs: 'Žádný výpadek ani otevřený incident. Seznam monitorů se ale nepodařilo načíst, takže jejich stav není známý.',
    en: 'No outage and no open incident. The list of monitors did not load though, so their state is unknown.',
  },
  'incidents.reason_unknown': { cs: 'Důvod se nezaznamenal.', en: 'No reason was recorded.' },
  'incidents.no_outage_some_unknown': {
    cs: 'Žádný výpadek ani otevřený incident. Stav některých monitorů ale není známý: {n}.',
    en: 'No outage and no open incident. The state of some monitors is unknown, though: {n}.',
  },
  'dashboard.no_alerts_some_unknown': {
    cs: 'Žádné aktivní výstrahy. Stav neznámý: {n}.',
    en: 'No active alerts. State unknown: {n}.',
  },
  'dashboard.alerts_unknown': {
    cs: 'Stav výstrah nelze zjistit — seznam monitorů se nenačetl.',
    en: 'Alert status unknown — the monitor list failed to load.',
  },
  'dashboard.availability_history': {
    cs: 'Historie dostupnosti sledovaných služeb',
    en: 'Monitored Services Availability History',
  },
  'dashboard.availability_30d': {
    cs: 'Sledovaná dostupnost v čase (posledních 30 dní)',
    en: 'Tracked availability over time (last 30 days)',
  },
  'dashboard.whole_infra': { cs: 'Celá infrastruktura', en: 'Entire infrastructure' },
  'dashboard.uptime_pending': { cs: 'Zatím žádná data za 30 dní', en: 'No 30-day data yet' },
  'dashboard.monitors_card_title': { cs: 'Sledované monitory a služby', en: 'Monitored Services' },
  'dashboard.ongoing_outage': { cs: 'Probíhající výpadek', en: 'Ongoing outage' },
  'dashboard.no_outages': { cs: 'Všechny systémy bez výpadku', en: 'All systems without outage' },
  // W1-A4: a failed or pending request is never a zero.
  'dashboard.kpi_unknown': { cs: 'Stav nelze zjistit', en: 'Status unknown' },
  'dashboard.kpi_failed': {
    cs: 'Souhrnná čísla nejsou k dispozici - seznam monitorů se nepodařilo načíst.',
    en: 'The summary numbers are unavailable - the monitor list could not be loaded.',
  },
  'dashboard.uptime_no_monitors': {
    cs: 'Zatím nesledujete žádnou službu.',
    en: 'You are not monitoring any service yet.',
  },
  'dashboard.infra_health': { cs: 'Stavy monitorů', en: 'Monitor states' },
  'common.paused': { cs: 'Pozastaveno', en: 'Paused' },
  'common.retry': { cs: 'Zkusit znovu', en: 'Try again' },
  'common.maintenance': { cs: 'Údržba', en: 'Maintenance' },
  'dashboard.full_report': { cs: 'Celý report', en: 'Full Report' },
  'dashboard.no_monitors': { cs: 'Žádný monitor neodpovídá filtru.', en: 'No monitors match the filter.' },

  // Infrastructure
  'infra.subtitle': {
    cs: 'Servery, routery, weby, herní a hlasové služby - každé sledované zařízení.',
    en: 'Servers, routers, websites, game and voice services - every monitored device.',
  },
  'infra.add_agent': { cs: 'Přidat nový monitor', en: 'Add New Monitor' },
  'infra.load_error': { cs: 'Seznam zařízení se nepodařilo načíst.', en: 'Failed to load the device list.' },
  'infra.settings_not_read': {
    cs: 'Server teď neposlal nastavení tohoto monitoru, takže ho nejde upravit. Zkuste to za chvíli znovu.',
    en: 'The server did not send the settings of this monitor, so it cannot be edited now. Try again in a moment.',
  },
  'infra.admin_required': {
    cs: 'Pro přidávání a úpravu monitorů musíte mít roli administrátora.',
    en: 'You must have the administrator role to add or edit monitors.',
  },
  'infra.name_target_required': {
    cs: 'Zadejte název a cílovou adresu monitoru.',
    en: 'Enter the monitor name and target address.',
  },
  'infra.name_process_required': {
    cs: 'Zadejte název monitoru a název procesu, nebo port služby.',
    en: 'Enter the monitor name and the name of the process, or the port of the service.',
  },
  'infra.save_failed_http': { cs: 'Uložení selhalo (HTTP {status}).', en: 'Save failed (HTTP {status}).' },
  'infra.save_failed_network': {
    cs: 'Uložení selhalo - zkontrolujte připojení.',
    en: 'Save failed - check your connection.',
  },
  'infra.edit_monitor_num': { cs: 'Úprava monitoru #{id}', en: 'Editing monitor #{id}' },
  'infra.add_monitor_title': { cs: 'Přidat nový monitor / zařízení', en: 'Add New Monitor / Device' },
  'infra.add_monitor_subtitle': {
    cs: 'Plné nastavení parametrů, profilů služeb, vzdálených akcí a limitů',
    en: 'Full configuration of parameters, service profiles, 2FA/Remote Actions, and thresholds',
  },
  'infra.tab_general': { cs: '1. Základ a typ', en: '1. General & Type' },
  'infra.tab_metrics': { cs: '2. Sekce dashboardu', en: '2. Dashboard Sections' },
  'infra.tab_advanced': { cs: '3. Rozšíření a agent', en: '3. Advanced & Agent' },
  'infra.tab_alerts': { cs: '4. Limity a notifikace', en: '4. Thresholds & Notifications' },
  'infra.save_success': { cs: 'Monitor byl úspěšně uložen!', en: 'Monitor saved successfully!' },
  'infra.type_label': { cs: 'Typ monitoringu / služby', en: 'Monitoring / Service Type' },
  'infra.type_web': { cs: 'Web (HTTP/S)', en: 'Web (HTTP/S)' },
  'infra.type_web_desc': { cs: 'Portál, TLS, cPanel stats', en: 'Portal, TLS, cPanel stats' },
  'infra.type_port': { cs: 'TCP port', en: 'TCP Port' },
  'infra.type_port_desc': { cs: 'Spojení na libovolný port', en: 'A connection to any port' },
  'infra.type_minecraft': { cs: 'Minecraft Server', en: 'Minecraft Server' },
  'infra.type_minecraft_desc': { cs: 'Java 25565 / RCON TPS', en: 'Java 25565 / RCON TPS' },
  'infra.type_teamspeak': { cs: 'TeamSpeak 3', en: 'TeamSpeak 3' },
  'infra.type_teamspeak_desc': {
    cs: 'Hlasový server se ServerQuery',
    en: 'Voice server with ServerQuery',
  },
  'infra.type_openwrt': { cs: 'OpenWrt Router', en: 'OpenWrt Router' },
  'infra.type_openwrt_desc': { cs: 'ubus agent a vzdálené akce', en: 'ubus Agent & Remote Actions' },
  'infra.type_vps': { cs: 'VPS Agent', en: 'VPS Agent' },
  'infra.type_vps_desc': { cs: 'Agent zátěže a procesů', en: 'Load & process agent' },
  'infra.type_discord': { cs: 'Discord Bot', en: 'Discord Bot' },
  'infra.type_discord_desc': { cs: 'Bot WebSocket / Guild API', en: 'Bot WebSocket / Guild API' },

  // Heartbeat: the opposite direction from the rest of monitoring - the job reports itself.
  'infra.type_heartbeat': { cs: 'Heartbeat (úloha se hlásí)', en: 'Heartbeat (job reports in)' },
  'infra.type_heartbeat_desc': { cs: 'Zálohy, cronjoby, dávky', en: 'Backups, cron jobs, batches' },
  'infra.heartbeat_help': {
    cs: 'Po uložení dostanete adresu, na kterou se má úloha na konci ozvat. Když se neozve včas, monitor spadne do výpadku. Hodí se na zálohy a cronjoby, na které se zvenku nedá zeptat.',
    en: 'After saving you get a URL the job should call when it finishes. If it stays silent past the deadline, the monitor goes down. Useful for backups and cron jobs nothing can check from outside.',
  },
  'infra.heartbeat_interval': { cs: 'Jak často se úloha ozve (minuty)', en: 'How often the job reports (minutes)' },
  'infra.heartbeat_grace': { cs: 'Tolerance navíc (minuty)', en: 'Extra grace (minutes)' },
  'infra.heartbeat_grace_hint': {
    cs: 'Záloha nedoběhne vždy na sekundu stejně.',
    en: 'A backup never finishes at exactly the same second.',
  },
  'infra.heartbeat_interval_required': {
    cs: 'Zadejte, jak často se má úloha ozvat.',
    en: 'Enter how often the job should report in.',
  },
  'hb.title': { cs: 'Heartbeat', en: 'Heartbeat' },
  'hb.loading': { cs: 'Načítám nastavení heartbeatu…', en: 'Loading heartbeat setup…' },
  'hb.subtitle': {
    cs: 'Očekáváno každých {interval} min (tolerance {grace} min)',
    en: 'Expected every {interval} min (grace {grace} min)',
  },
  'hb.subtitle_no_interval': { cs: 'Interval není nastavený', en: 'No interval configured' },
  'hb.state_up': { cs: 'Hlásí se včas', en: 'Reporting on time' },
  'hb.state_down': { cs: 'Neozvala se', en: 'Missed its deadline' },
  'hb.state_unknown': { cs: 'Zatím bez signálu', en: 'No signal yet' },
  'hb.state_waiting': { cs: 'Čeká na další hlášení', en: 'Waiting for the next report' },
  'hb.url_label': { cs: 'Adresa, na kterou se úloha hlásí', en: 'URL the job reports to' },
  'hb.cron_label': {
    cs: 'Na konec úlohy (cron, skript zálohy)',
    en: 'Add to the end of the job (cron, backup script)',
  },
  'hb.fail_hint': {
    cs: 'Když úloha selže, přidejte &status=fail&msg=popis - monitor pak spadne hned, ne až po vypršení intervalu.',
    en: 'On failure add &status=fail&msg=description - the monitor goes down immediately instead of waiting out the interval.',
  },
  'hb.reported_failure': { cs: 'Úloha ohlásila selhání', en: 'The job reported a failure' },
  'hb.last_signal': { cs: 'Poslední signál: {at}', en: 'Last signal: {at}' },
  'hb.never': { cs: 'Zatím nepřišel žádný signál.', en: 'No signal has arrived yet.' },
  'hb.regenerate': { cs: 'Nový token', en: 'New token' },
  'hb.regenerate_confirm': {
    cs: 'Vygenerovat nový token? Stará adresa přestane fungovat a je nutné ji přepsat všude, kde je zadaná.',
    en: 'Generate a new token? The old URL stops working and must be replaced everywhere it is configured.',
  },
  'hb.regenerate_failed': {
    cs: 'Nový token se nepodařilo vytvořit. Platí dál adresa výše.',
    en: 'Could not create a new token. The address above still works.',
  },
  'hb.unavailable_title': {
    cs: 'Nastavení heartbeatu se nepodařilo načíst.',
    en: 'The heartbeat setup could not be loaded.',
  },
  'hb.unavailable_desc': {
    cs: 'Adresu vidí jen přihlášený administrátor.',
    en: 'Only a signed-in administrator can see the URL.',
  },
  'infra.display_name': { cs: 'Zobrazovaný název', en: 'Display Name' },
  'infra.display_name_placeholder': {
    cs: 'Např. Domácí router nebo Firemní web',
    en: 'E.g. Home router or Company website',
  },
  'infra.new_category': { cs: 'Vytvořit novou kategorii...', en: 'Create new category...' },
  'infra.new_category_placeholder': { cs: 'Zadejte název nové kategorie...', en: 'Enter the new category name...' },
  'infra.target_label': { cs: 'Cíl (URL / Hostname / IP / Guild ID)', en: 'Target (URL / Hostname / IP / Guild ID)' },
  'infra.port_label': { cs: 'Port', en: 'Port' },
  'infra.process_label': { cs: 'Název procesu', en: 'Process name' },
  'infra.process_hint': {
    cs: 'Agent na zařízení hledá běžící proces nebo otevřený port. Stačí vyplnit jedno z toho.',
    en: 'The agent on the device looks for the running process or the open port. One of the two is enough.',
  },
  'infra.metric_response_breakdown': {
    cs: 'Rozpad doby odezvy (DNS lookup, Connect, TLS handshake, TTFB)',
    en: 'Latency breakdown (DNS lookup, Connect, TLS handshake, TTFB)',
  },
  'infra.metric_ssl': { cs: 'SSL certifikát a stav TLS 1.3', en: 'SSL Certificate and TLS 1.3 status' },
  'infra.metric_headers': {
    cs: 'HTTP hlavičky (Server, Content-Type, CSP)',
    en: 'HTTP headers (Server, Content-Type, CSP)',
  },
  'infra.recommended': { cs: 'Doporučeno', en: 'Recommended' },
  'infra.metric_health_score': { cs: 'Skóre zdraví (0-100)', en: 'Health Score (0-100)' },
  'infra.metric_ts_process': { cs: 'Proces a zátěž TeamSpeaku', en: 'TeamSpeak process & load' },
  'infra.metric_ts_service': {
    cs: 'Služba (sloty, kanály, skupiny serveru)',
    en: 'Service (slots, channels, server groups)',
  },
  'infra.metric_clients_chart': { cs: 'Graf klientů (24h historie)', en: 'Client chart (24h history)' },
  'infra.metric_voice_quality': { cs: 'Kvalita hlasu a ztráta paketů', en: 'Voice quality & packet loss' },
  // No concrete port numbers here: they were TeamSpeak's defaults, but the
  // label claimed them about the user's server, which runs on 8200/8214/8219.
  // The real ports are reported by the agent and visible on the service detail.
  'infra.metric_ports': {
    cs: 'Porty (hlas, ServerQuery, přenos souborů)',
    en: 'Ports (voice, ServerQuery, file transfer)',
  },
  'infra.metric_license': { cs: 'Licence a verze serveru', en: 'Server license and version' },
  'infra.metrics_auto': {
    cs: 'Pro tento typ služby jsou automaticky povoleny všechny standardní telemetrické metriky.',
    en: 'All standard telemetry metrics are automatically enabled for this service type.',
  },
  'infra.web_settings': { cs: 'Nastavení webu a cPanelu', en: 'Website & cPanel Settings' },
  'infra.cpanel_url': { cs: 'Adresa cPanel Stats API (volitelné)', en: 'cPanel Stats API URL (optional)' },
  'infra.cpanel_url_hint': {
    cs: 'Sledování reálného zátížení hostingu (Disk, RAM, CPU, MySQL) přes nahraný soubor cpanel_stats.php s vaším klíčem.',
    en: 'Tracks real hosting resource usage (Disk, RAM, CPU, MySQL) via the uploaded cpanel_stats.php file with your key.',
  },
  'infra.body_keyword': {
    cs: 'Text, který na stránce musí být (nepovinné)',
    en: 'Text the page must contain (optional)',
  },
  'infra.body_keyword_hint': {
    cs: 'Když tam chybí, je to výpadek, i když stránka odpoví v pořádku. Záleží na velikosti písmen.',
    en: 'If it is missing, it is an outage even when the page answers fine. Upper and lower case matter.',
  },
  'infra.body_forbidden': {
    cs: 'Text, který na stránce být nesmí (nepovinné)',
    en: 'Text the page must not contain (optional)',
  },
  'infra.body_forbidden_placeholder': { cs: 'Např. Account Suspended', en: 'e.g. Account Suspended' },
  'infra.body_forbidden_hint': {
    cs: 'Když se tam objeví, je to výpadek, i když stránka odpoví v pořádku. Hodí se na oznámení o pozastaveném hostingu nebo na chybu databáze. Hledá se v prvních 2 MB stránky a záleží na velikosti písmen.',
    en: 'If it shows up, it is an outage even when the page answers fine. Good for a notice about a suspended hosting or for a database error. The first 2 MB of the page are searched, and upper and lower case matter.',
  },
  'infra.body_texts_clash': {
    cs: 'Text, který na stránce být nesmí, je částí toho, který na ní být musí. Stránka by byla pořád ve výpadku.',
    en: 'The text the page must not contain is a part of the one it must. The page would always be down.',
  },
  'infra.ts3_settings': { cs: 'TeamSpeak 3: ServerQuery a porty', en: 'TeamSpeak 3 ServerQuery & Ports' },
  'infra.sq_user': { cs: 'Uživatel ServerQuery', en: 'ServerQuery User' },
  'infra.sq_password': { cs: 'Heslo ServerQuery', en: 'ServerQuery Password' },
  // In a form field a default makes sense - it hints what to fill in,
  // it is not a claim about a running server.
  'infra.ft_port': { cs: 'FileTransfer port (výchozí 30033)', en: 'FileTransfer Port (default 30033)' },
  'infra.ts3_query_port': { cs: 'ServerQuery port', en: 'ServerQuery port' },
  'infra.ts3_voice_port': { cs: 'Hlasový port', en: 'Voice port' },
  'infra.ts3_voice_port_hint': {
    cs: 'Port, na který se připojují uživatelé v TS3 klientu. Vyplněný nahradí port zapsaný v cíli. Prázdné pole = cíl se uloží, jak je, a bez portu v něm kontrola počítá s 9987.',
    en: 'The port users connect to in their TS3 client. Filled in, it replaces a port written in the target. Left empty, the target is saved as it is, and without a port in it the check assumes 9987.',
  },
  'infra.rcon_settings': { cs: 'Příkazové rozhraní Minecraft RCON', en: 'Minecraft RCON Command Interface' },
  'infra.rcon_port': { cs: 'RCON port (výchozí 25575)', en: 'RCON Port (default 25575)' },
  'infra.rcon_password': { cs: 'Heslo RCON', en: 'RCON Password' },
  'infra.rcon_hint': {
    cs: 'RCON umožňuje dotazovat příkaz "tps" na serveru Spigot/Paper/BungeeCord pro přesný výpočet lagů (TPS).',
    en: 'RCON allows querying the "tps" command on Spigot/Paper/BungeeCord servers for accurate lag (TPS) readings.',
  },
  'infra.no_agent_detected': {
    cs: 'Zatím nebyl detekován žádný aktivní OpenWrt agent na cílové IP/doméně.',
    en: 'No active OpenWrt agent has been detected on the target IP/domain yet.',
  },
  'infra.needs_install': { cs: 'Vyžaduje instalaci ⚠️', en: 'Needs installation ⚠️' },
  'infra.remote_actions_title': { cs: 'Vzdálené akce OpenWrt', en: 'OpenWrt Remote Actions' },
  'infra.remote_actions_desc': {
    cs: 'Potvrzovací příkazy (reboot routeru, restart WAN, WireGuard) chráněné HMAC-SHA256',
    en: 'Confirmation commands (router reboot, WAN restart, WireGuard) protected by HMAC-SHA256',
  },
  'infra.public_label': { cs: 'Zobrazit na veřejné stavové stránce', en: 'Show on the public status page' },
  'infra.public_hint': {
    cs: 'Veřejnou stránku /app/public vidí kdokoli a indexují ji vyhledávače. Servery, domácí router a služby pod agentem jsou na ní ve výchozím stavu skryté.',
    en: 'Anyone can open the public page /app/public, and search engines index it. Servers, the home router and agent services are hidden from it by default.',
  },
  'infra.log_lines_label': { cs: 'Posílat chybové řádky z logu routeru', en: "Send error lines from the router's log" },
  'infra.log_lines_hint': {
    cs: 'Nejvýš 5 posledních různých chybových řádků. Adresy IP a MAC, e-maily a názvy zařízení router zamaskuje dřív, než je odešle. Po vypnutí je server neukládá a agent je od dalšího hlášení přestane sbírat.',
    en: 'At most the 5 latest distinct error lines. The router masks IP and MAC addresses, e-mails and device names before it sends them. Switched off, the server does not store them and the agent stops collecting them from its next report.',
  },
  'infra.enable_remote_actions': {
    cs: 'Povolit vzdálené akce pro tento router',
    en: 'Enable Remote Actions for this router',
  },
  'infra.remote_actions_off_hint': {
    cs: 'Ve výchozím stavu VYPNUTO. Bez zaškrtnutí server nikdy nezařadí žádnou vzdálenou akci do fronty pro tento konkrétní monitor, bez ohledu na požadavky.',
    en: 'OFF by default. Without checking this, the server will never queue a remote action for this monitor, regardless of requests.',
  },
  'infra.allowed_actions_title': {
    cs: 'Povolené vzdálené akce (OBĚ strany musí souhlasit):',
    en: 'Allowed remote actions (BOTH sides must agree):',
  },
  'infra.allowed_actions_router': {
    cs: 'Router je přijme, až bude mít v souboru agent_openwrt.cfg řádek REMOTE_ACTIONS_ENABLED="1". Bez něj pokyn zahodí a neodpoví.',
    en: 'The router takes them once its file agent_openwrt.cfg has the line REMOTE_ACTIONS_ENABLED="1". Without it the router drops an order and does not answer.',
  },
  'infra.restart_wan_auto': {
    cs: 'Když WAN spadne a router jede po záloze, restartovat ji automaticky',
    en: 'When the WAN is lost and the router runs on its backup, restart it automatically',
  },
  'infra.restart_wan_auto_hint': {
    cs: 'Až po pěti minutách výpadku, nejvýš třikrát za 24 hodin a nikdy v údržbě. Jen když router sám hlásí, že je WAN vypnutá nebo že provoz jde po záloze (mwan3). Po restartu se může i záloha na pár desítek sekund zadrhnout. Kdo WAN vypíná schválně, ať předtím zapne údržbu.',
    en: 'Only after five minutes of an outage, three times in 24 hours at most and never in maintenance. Only when the router itself reports that the WAN is off or that its traffic goes over the backup (mwan3). After a restart the backup may stall too for some tens of seconds. If you switch the WAN off on purpose, turn maintenance on first.',
  },
  'infra.action_restart_wan': { cs: 'Restartovat WAN', en: 'Restart WAN' },
  'infra.action_restart_wg': { cs: 'Restartovat WireGuard (wg0)', en: 'Restart WireGuard (wg0)' },
  'infra.action_reboot': { cs: 'Restartovat celý router', en: 'Reboot entire router' },
  'infra.action_renew_dhcp': { cs: 'Obnovit DHCP nájem na WAN', en: 'Renew DHCP lease on WAN' },
  'infra.action_pppoe': { cs: 'Znovu připojit PPPoE', en: 'Reconnect PPPoE' },
  'infra.action_restart_service': { cs: 'Restartovat službu', en: 'Restart service' },
  'infra.one_time_install': { cs: 'Jednorázová instalace OpenWrt agenta', en: 'One-time OpenWrt agent installation' },
  'hosting.untested': { cs: 'Spojení zatím nikdo nevyzkoušel.', en: 'Nobody has tested the connection yet.' },
  'hosting.online': { cs: 'Server je podle panelu zapnutý.', en: 'The panel says the server is on.' },
  'hosting.offline': { cs: 'Server je podle panelu vypnutý.', en: 'The panel says the server is off.' },
  'hosting.disabled': {
    cs: 'Server podle panelu zablokoval poskytovatel.',
    en: 'The panel says the provider has blocked the server.',
  },
  'hosting.unreachable': {
    cs: 'K panelu se nejde připojit. Zkontrolujte adresu i port. Pokud vám panel v prohlížeči funguje, spojení nejspíš blokuje hosting, na kterém běží monitoring.',
    en: 'The panel cannot be reached. Check the address and the port. If the panel works in your browser, the hosting this monitoring runs on probably blocks the connection.',
  },
  'hosting.certificate': {
    cs: 'Certifikát panelu nepatří k téhle adrese nebo není důvěryhodný. Klíč se proto neodeslal.',
    en: "The panel's certificate does not belong to this address or is not trusted, so the key was not sent.",
  },
  'hosting.http': {
    cs: 'Místo stavu serveru přišla chyba. Zkontrolujte adresu panelu i port.',
    en: "An error came instead of the server's state. Check the panel's address and port.",
  },
  'hosting.not_solusvm': {
    cs: 'Na téhle adrese neodpovídá panel SolusVM. Zkontrolujte ji i s portem.',
    en: 'There is no SolusVM panel at this address. Check it and its port.',
  },
  'hosting.refused': {
    cs: 'Panel dotaz odmítl. Zkontrolujte klíč a hash a jestli je v panelu zapnutý přístup přes API.',
    en: 'The panel refused the question. Check the key and the hash, and that API access is switched on in the panel.',
  },
  'hosting.unexpected': {
    cs: 'Panel odpověděl něčím, čemu monitoring nerozumí.',
    en: 'The panel answered with something the monitoring does not understand.',
  },
  'hosting.remove_confirm': {
    cs: 'Odebrat propojení s panelem? Uložený klíč se smaže.',
    en: 'Remove the link to the panel? The stored key will be deleted.',
  },
  'hosting.wrong_secret': {
    cs: 'Zadejte celou hodnotu z panelu, bez mezer.',
    en: 'Enter the whole value from the panel, without spaces.',
  },
  'hosting.title': { cs: 'Panel hostingu', en: 'Hosting panel' },
  'hosting.intro': {
    cs: 'U pronajatého serveru se monitoring umí zeptat panelu poskytovatele, jestli je server zapnutý, a umí ho zapnout. Podporuje SolusVM. Propojení platí pro celé zařízení, ne jen pro tenhle monitor.',
    en: "For a rented server the monitoring can ask the provider's panel whether the server is switched on, and it can switch it on. It supports SolusVM. The link applies to the whole device, not only to this monitor.",
  },
  'hosting.loading': { cs: 'Načítám propojení…', en: 'Loading the link…' },
  'hosting.connect': { cs: 'Propojit s panelem', en: 'Connect to the panel' },
  'hosting.testing': { cs: 'Ptám se panelu…', en: 'Asking the panel…' },
  'hosting.detail': { cs: 'Podrobnosti: {detail}', en: 'Details: {detail}' },
  'hosting.checked': { cs: 'Zjištěno {time}.', en: 'Checked {time}.' },
  'hosting.test': { cs: 'Vyzkoušet spojení', en: 'Test the connection' },
  'hosting.remove': { cs: 'Odebrat', en: 'Remove' },
  'hosting.panel': { cs: 'Adresa panelu', en: 'Panel address' },
  'hosting.wrong_panel': {
    cs: 'Zadejte adresu, která začíná https://, bez jména a hesla.',
    en: 'Enter an address that starts with https://, without a name and password.',
  },
  'hosting.panel_hint': {
    cs: 'Ta, na které se do panelu přihlašujete. Zadejte jméno, ne IP adresu, jinak nebude sedět certifikát.',
    en: 'The one you sign in to the panel at. Enter its name, not the IP address, or the certificate will not match.',
  },
  'hosting.key': { cs: 'API klíč', en: 'API key' },
  'hosting.hash': { cs: 'API hash', en: 'API hash' },
  'hosting.key_hint': {
    cs: 'Klíč i hash vytvoříte v panelu u svého serveru na záložce API. Dá se jimi server i vypnout nebo restartovat. To monitoring nikdy neudělá, jen se ptá na stav a server zapíná.',
    en: "You create the key and the hash in the panel, on your server's API tab. They can also switch the server off or restart it. The monitoring never does that, it only asks for the state and switches the server on.",
  },
  'hosting.keep_hint': {
    cs: 'Prázdné pole nechá uloženou hodnotu. Když změníte adresu, zadejte klíč i hash znovu.',
    en: 'An empty field keeps the stored value. When you change the address, enter the key and the hash again.',
  },
  'hosting.save': { cs: 'Uložit a vyzkoušet', en: 'Save and test' },
  'hosting.not_asked': {
    cs: 'Od začátku výpadku se panelu nikdo neptal.',
    en: 'Nobody has asked the panel since the outage began.',
  },
  'hosting.start': { cs: 'Zapnout server', en: 'Switch the server on' },
  'hosting.starts': { cs: 'Poslední pokusy o zapnutí', en: 'Last attempts to switch it on' },
  'hosting.by_cron': { cs: 'monitoring', en: 'the monitoring' },
  'hosting.by_admin': { cs: 'správce', en: 'an administrator' },
  'hosting.by_deleted': { cs: 'smazaný účet', en: 'a deleted account' },
  'hosting.by_you': { cs: 'vy', en: 'you' },
  'hosting.by_another': { cs: 'jiný uživatel', en: 'another user' },
  'hosting.start_failed': { cs: 'příkaz neprošel', en: 'the command did not go through' },
  'hosting.start_back': { cs: 'server se ozval po {n} min', en: 'the server was heard after {n} min' },
  'hosting.start_taken': {
    cs: 'panel příkaz přijal, server se zatím neozval',
    en: 'the panel took the command, nothing heard from the server yet',
  },
  'hosting.start_silent': {
    cs: 'panel příkaz přijal, server se do hodiny neozval',
    en: 'the panel took the command, nothing heard from the server within an hour',
  },
  'hosting.starting': {
    cs: 'Panel příkaz přijal. Server by se měl ozvat během pár minut.',
    en: 'The panel took the command. The server should be heard within a few minutes.',
  },
  'hosting.auto': { cs: 'Zapínat server automaticky', en: 'Switch the server on automatically' },
  'hosting.auto_hint': {
    cs: 'Když panel pět minut hlásí vypnutý server a nic se z něj neozývá, monitoring ho zapne a napíše vám. Zkusí to nejvýš třikrát za 24 hodin. Než server vypnete schválně, zapněte údržbu, jinak ho monitoring zase zapne.',
    en: 'When the panel says for five minutes that the server is off and nothing is heard from it, the monitoring switches it on and tells you. It tries at most three times in 24 hours. Before you switch the server off on purpose, turn maintenance on, or the monitoring will switch it on again.',
  },
  'hosting.auto_untested': {
    cs: 'Půjde povolit, až projde zkouška spojení.',
    en: 'It can be allowed once the connection test passes.',
  },
  'hosting.people': { cs: 'Kdo další smí server zapnout', en: 'Who else may switch the server on' },
  'hosting.people_none': {
    cs: 'Zatím nikdo, zařízení vidí jen správci. Přístup k monitoru dáte účtu na stránce Uživatelé.',
    en: 'Nobody yet, only administrators see the device. You give an account access to a monitor on the Users page.',
  },
  'hosting.people_hint': {
    cs: 'Zaškrtnutý uživatel dostane na stránce zařízení tlačítko. Zapne jím server, ze kterého se nic neozývá a o kterém panel říká, že je vypnutý. Vypnout ho nemůže. Uživatelé mají dohromady tři pokusy za 24 hodin a o každém vám přijde zpráva.',
    en: 'A ticked user gets a button on the page of the device. It switches on a server that nothing is heard from and that the panel says is off. They cannot switch it off. The users have three attempts in 24 hours between them, and you get a message about each.',
  },
  'power.title': { cs: 'Zapnutí serveru', en: 'Switching the server on' },
  'power.unavailable': {
    cs: 'Panel hostingu teď stav serveru neřekl. Proč, to vidí správce.',
    en: "The hosting panel did not say the server's state now. An administrator can see why.",
  },
  'power.online': {
    cs: 'Podle panelu hostingu server běží, takže zapnutí nepomůže. Dejte vědět správci.',
    en: 'The hosting panel says the server is running, so switching it on will not help. Tell an administrator.',
  },
  'power.disabled': {
    cs: 'Server podle panelu hostingu zablokoval poskytovatel. Dejte vědět správci.',
    en: 'The hosting panel says the provider has blocked the server. Tell an administrator.',
  },
  'power.start': {
    cs: 'Ze serveru se nic neozývá. Než ho monitoring zapne, zeptá se panelu hostingu, jestli je opravdu vypnutý.',
    en: 'Nothing is heard from the server. Before the monitoring switches it on, it asks the hosting panel whether it is really off.',
  },
  'power.wait': {
    cs: 'Další příkaz půjde poslat v {time}.',
    en: 'The next command can be sent at {time}.',
  },
  'power.gave_up': {
    cs: 'Uživatelé můžou server zapnout nejvýš třikrát za 24 hodin. Další příkaz půjde poslat {time}, správce to může udělat dřív.',
    en: 'Users can switch the server on at most three times in 24 hours. The next command can be sent on {time}, an administrator can do it sooner.',
  },
  'power.answers': {
    cs: 'Ze serveru se před chvílí ještě něco ozvalo. Jestli se opravdu vypnul, bude tu do sedmi minut tlačítko.',
    en: 'Something on the server was still heard a moment ago. If it has really gone off, there will be a button here within seven minutes.',
  },
  'power.back': {
    cs: 'Server se po zapnutí ozval, některá služba na něm ale ještě neběží.',
    en: 'The server was heard after it was switched on, but one of its services is not running yet.',
  },
  'power.failed': {
    cs: 'Příkaz neprošel. Proč, to vidí správce.',
    en: 'The command did not go through. An administrator can see why.',
  },
  'power.maintenance': {
    cs: 'Správce má server v údržbě, zatím ho zapnout nejde.',
    en: 'An administrator has the server in maintenance, it cannot be switched on now.',
  },
  'power.fine': {
    cs: 'Monitoring na serveru žádnou potíž nevidí. Kdyby se vypnul, zapnete ho tlačítkem, které se tu objeví.',
    en: 'The monitoring sees no trouble on the server. Should it go off, you switch it on with a button that appears here.',
  },
  'power.refused': {
    cs: 'Tenhle server už zapnout nemůžete. Povolení dává správce.',
    en: 'You can no longer switch this server on. An administrator gives the permission.',
  },
  'power.checked': { cs: 'Panelu se monitoring ptal {time}.', en: 'The monitoring asked the panel {time}.' },
  'restart.active': { cs: 'běží', en: 'running' },
  'restart.reloading': { cs: 'běží, načítá si nastavení', en: 'running, reloading its settings' },
  'restart.activating': { cs: 'právě startuje', en: 'starting right now' },
  'restart.deactivating': { cs: 'právě se zastavuje', en: 'stopping right now' },
  'restart.exited': { cs: 'systemd u ní nevidí žádný běžící proces', en: 'systemd sees no running process of it' },
  'restart.inactive': { cs: 'neběží', en: 'not running' },
  'restart.crashed': { cs: 'spadla', en: 'crashed' },
  'restart.masked': { cs: 'je na serveru zakázaná, nejde spustit', en: 'masked on the server, cannot be started' },
  'restart.missing': { cs: 'server takovou službu nemá', en: 'the server has no such service' },
  'restart.unknown': { cs: 'stav nejde zjistit', en: 'its state is unknown' },
  'restart.waiting': {
    cs: 'čeká na další hlášení agenta, obvykle do pěti minut',
    en: "waiting for the agent's next report, usually within five minutes",
  },
  'restart.running': { cs: 'agent ji právě restartuje', en: 'the agent is restarting it right now' },
  'restart.done': { cs: 'restart proběhl', en: 'the restart went through' },
  'restart.failed': { cs: 'restart se nepovedl', en: 'the restart failed' },
  'restart.silent': { cs: 'agent na pokyn neodpověděl', en: 'the agent did not answer' },
  'restart.confirm': {
    cs: 'Restartovat službu {service}? Kdo ji zrovna používá, toho to odpojí.',
    en: 'Restart the service {service}? Whoever is using it right now will be disconnected.',
  },
  'restart.button': { cs: 'Restartovat', en: 'Restart' },
  'restart.button_label': { cs: 'Restartovat službu {service}', en: 'Restart the service {service}' },
  'restart.seen': { cs: 'Podle hlášení agenta {time}.', en: "From the agent's report {time}." },
  'restart.agent_silent': {
    cs: 'Agent se naposledy ozval {time}. Dokud se neozve znovu, restart se k němu nedostane.',
    en: 'The agent was last heard {time}. Until it is heard again, no restart will reach it.',
  },
  'restart.last': { cs: 'Poslední restarty', en: 'Last restarts' },
  'restart.by_itself': { cs: 'monitoring', en: 'the monitoring' },
  'restart.by_admin': { cs: 'správce', en: 'an administrator' },
  'restart.title': { cs: 'Restart služeb', en: 'Restarting services' },
  'restart.not_allowed': {
    cs: 'Na linuxovém serveru ji umí restartovat i monitoring, když mu to server povolí.',
    en: 'On a Linux server the monitoring can restart it too, once the server allows it.',
  },
  'restart.how_to_allow': { cs: 'Jak to povolit', en: 'How to allow it' },
  'restart.intro': {
    cs: 'Na linuxovém serveru umí monitoring restartovat služby, které mu server sám povolí.',
    en: 'On a Linux server the monitoring can restart the services that the server itself allows.',
  },
  'restart.setup': {
    cs: 'Tenhle zatím žádnou nepovolil. Do souboru agent.cfg přidejte tyto tři řádky a na posledním vyjmenujte služby. S dalším hlášením agenta se tu objeví. Agent musí být agent.sh nebo agent.py v aktuální verzi.',
    en: 'This one has not allowed any yet. Add these three lines to the file agent.cfg and name the services on the last one. They appear here with the next report of the agent, which has to be a current agent.sh or agent.py.',
  },
  'restart.loading': { cs: 'Načítám služby…', en: 'Loading the services…' },
  'restart.rule': { cs: 'Když je tenhle monitor dole, restartovat', en: 'When this monitor is down, restart' },
  'restart.rule_none': { cs: 'nic', en: 'nothing' },
  'restart.rule_gone': { cs: '{service} (server ji teď nenabízí)', en: '{service} (the server does not offer it now)' },
  'restart.rule_hint': {
    cs: 'Až bude monitor dvě minuty dole a agent ohlásí, že služba neběží, monitoring ji restartuje a napíše vám, jak to dopadlo. Zkusí to nejvýš třikrát za 24 hodin. Službu, která běží, nerestartuje. Než ji zastavíte schválně, zapněte údržbu.',
    en: 'Once the monitor has been down for two minutes and the agent reports that the service is not running, the monitoring restarts it and tells you how it went. It tries at most three times in 24 hours. It never restarts a service that is running. Before you stop it on purpose, turn maintenance on.',
  },
  'restart.rule_vps': {
    cs: 'Tenhle monitor hlídá celý server. Kvůli jedné službě spadne, jen když máte její proces ve Sledovaných procesech.',
    en: 'This monitor watches the whole server. One service brings it down only when its process is among the Monitored processes.',
  },
  'infra.monitored_processes': {
    cs: 'Sledované procesy (čárkou oddělené)',
    en: 'Monitored processes (comma-separated)',
  },
  'infra.monitored_processes_hint': {
    cs: 'Zadejte názvy procesů, které má agent hlídat. Pokud některý nepoběží, monitor bude označen jako DOWN.',
    en: 'Enter the process names the agent should watch. If any of them stop running, the monitor will be marked as DOWN.',
  },
  'infra.monitored_processes_hint_ts': {
    cs: 'Zadejte názvy procesů, které má agent hlídat. Když některý nepoběží, ukáže se to v nálezech. O stavu TeamSpeaku rozhoduje kontrola zvenku, takže monitor kvůli tomu DOWN nebude a zpráva nepřijde.',
    en: 'Enter the process names the agent should watch. One that is not running shows up in the findings. The state of TeamSpeak comes from the check from outside, so the monitor will not be DOWN because of it and no message is sent.',
  },
  'infra.notifications_title': {
    cs: 'Notifikace a výstražné limity agenta',
    en: 'Agent Notifications & Alert Thresholds',
  },
  'infra.email_on_outage': { cs: 'Zasílat e-mailové notifikace při výpadku', en: 'Send email notifications on outage' },
  'infra.sms_on_outage': { cs: 'Zasílat SMS notifikace při výpadku', en: 'Send SMS notifications on outage' },
  'infra.timeout_s': { cs: 'Timeout (s)', en: 'Timeout (s)' },
  'infra.cpu_limit': { cs: 'CPU Limit (%)', en: 'CPU Limit (%)' },
  'infra.ram_limit': { cs: 'RAM Limit (%)', en: 'RAM Limit (%)' },
  'infra.hdd_limit': { cs: 'HDD Limit (%)', en: 'HDD Limit (%)' },
  'infra.threshold_hint': {
    cs: 'Zadejte hodnoty zátěže (v %), při jejichž překročení vám agent zašle varovnou notifikaci.',
    en: 'Enter load values (in %) above which the agent will send you a warning notification.',
  },
  'infra.maintenance_title': { cs: 'Režim údržby a poznámky', en: 'Maintenance Mode & Notes' },
  'infra.enable_maintenance': { cs: 'Aktivovat režim plánované údržby', en: 'Enable scheduled maintenance mode' },
  'infra.maintenance_desc_label': {
    cs: 'Popis údržby (zobrazí se uživatelům)',
    en: 'Maintenance description (shown to users)',
  },
  'infra.internal_notes': { cs: 'Interní poznámky k monitoru', en: 'Internal monitor notes' },
  'infra.internal_notes_placeholder': {
    cs: 'Poznámky pro týmové administrátory...',
    en: 'Notes for team administrators...',
  },
  'infra.save_monitor_btn': { cs: 'Uložit monitor a nastavení', en: 'Save Monitor & Settings' },
  'infra.search_placeholder': { cs: 'Hledat podle názvu nebo adresy…', en: 'Search by name or address…' },
  'infra.loading_devices': { cs: 'Načítám zařízení…', en: 'Loading devices…' },
  // Filtering by status, arrived at from the health ring on the dashboard.
  'infra.filtered_count': { cs: 'Monitorů: {count}', en: 'Monitors: {count}' },
  'infra.clear_filter': { cs: 'Zrušit filtr', en: 'Clear filter' },
  'infra.active_since': { cs: 'Aktivní', en: 'Active' },
  'infra.os': { cs: 'Operační systém', en: 'Operating System' },

  // Asset Detail
  'asset.loading': {
    cs: 'Načítám detail zařízení a diagnostické metriky…',
    en: 'Loading device detail and diagnostic metrics…',
  },
  'asset.back': { cs: 'Zpět na infrastrukturální přehled', en: 'Back to Infrastructure Overview' },
  'asset.not_found': { cs: 'Zařízení nenalezeno', en: 'Device Not Found' },
  'asset.not_found_desc': {
    cs: 'Zařízení s ID {id} nebylo v monitorovací databázi nalezeno.',
    en: 'A device with ID {id} was not found in the monitoring database.',
  },
  'asset.event_outage': { cs: 'Výpadek služby', en: 'Service Outage' },
  'asset.event_server_outage': { cs: 'Má výpadek {name}', en: '{name} is down' },
  'asset.event_its_server_outage': { cs: 'Má výpadek server, na kterém běží', en: 'The server it runs on is down' },
  'asset.event_degraded': { cs: 'Zhoršená odezva', en: 'Degraded Response' },
  'asset.event_probe_down': { cs: 'Selhala kontrola vzdálené sondy', en: 'Remote probe check failed' },
  'asset.event_ok': { cs: 'Kontrola proběhla v pořádku', en: 'Check completed successfully' },
  'asset.event_duration': { cs: ' (trvání {min} min)', en: ' (duration {min} min)' },
  'asset.ssl_expired': { cs: 'SSL certifikát vypršel!', en: 'SSL certificate expired!' },
  'asset.ssl_valid_expiry': {
    cs: 'Platný (vyprší za {days} {days:den|dny|dní})',
    en: 'Valid (expires in {days} {days:day|days})',
  },
  'asset.ssl_valid': { cs: 'Platný SSL/TLS certifikát', en: 'Valid SSL/TLS certificate' },
  'asset.ssl_unchecked': { cs: 'Neověřuje se', en: 'Not checked' },
  'asset.ssl_issuer': { cs: 'Vydavatel:', en: 'Issuer:' },
  'asset.ssl_valid_until': { cs: 'Platnost do:', en: 'Valid Until:' },
  'asset.tab_overview': { cs: 'Přehled', en: 'Overview' },
  'asset.tab_processes': { cs: 'Nejvytíženější procesy', en: 'Top Processes' },
  'asset.tab_processes_short': { cs: 'Procesy', en: 'Processes' },
  'asset.processes_top_hint': {
    cs: 'Agent hlásí 5 nejnáročnějších procesů podle CPU a 5 podle RAM z posledního reportu — není to kompletní výpis všeho, co na stroji běží.',
    en: 'The agent reports the 5 most CPU-hungry and 5 most RAM-hungry processes from its last report — this is not a complete list of everything running on the machine.',
  },
  'asset.tab_web': { cs: 'Web a certifikát', en: 'Website & Certificate' },
  'asset.tab_events': { cs: 'Události', en: 'Events' },
  'asset.edit_monitor': { cs: 'Upravit monitor', en: 'Edit Monitor' },
  'asset.proc_name': { cs: 'Název procesu / příkaz', en: 'Process Name / Command' },
  'asset.mem_usage': { cs: 'Spotřeba RAM', en: 'RAM Consumption' },
  'asset.process_load': { cs: 'Zátěž procesů serveru ({name})', en: 'Server Process Load ({name})' },
  'asset.process_load_desc': {
    cs: 'Aktuálně spotřebovávaná paměť RAM a zátěž procesoru.',
    en: 'Currently consumed RAM and CPU load.',
  },
  'asset.cpanel_no_agent': {
    cs: 'Tenhle monitor nemá VPS agenta pro výpis jednotlivých procesů - hostuje se na cPanelu, kde je k dispozici jen souhrnné využití zdrojů:',
    en: 'This monitor has no VPS agent for listing individual processes - it is hosted on cPanel, where only aggregate resource usage is available:',
  },
  'asset.no_processes_db': {
    cs: 'Pro tento uzel nejsou v databázi evidovány žádné samostatné podprocesy.',
    en: 'No individual subprocesses are recorded in the database for this node.',
  },
  'asset.cpanel_error_title': { cs: 'Sběr cPanel statistik selhává', en: 'cPanel statistics collection is failing' },
  'asset.cpanel_error_hint': {
    cs: 'Zkontrolujte STATS_KEY v cpanel_config.php vedle exporteru a klíč v cpanel_stats_url monitoru.',
    en: "Check STATS_KEY in cpanel_config.php next to the exporter and the key in the monitor's cpanel_stats_url.",
  },
  'asset.ssl_cert': { cs: 'TLS/SSL certifikát', en: 'TLS/SSL Certificate' },
  'asset.agent_found_services': { cs: 'Agent objevil běžící služby', en: 'Services discovered by the agent' },
  'asset.agent_found_hint': {
    cs: 'Sledovat je můžete jedním kliknutím v přehledu Infrastruktura.',
    en: 'You can start monitoring them with one click in the Infrastructure overview.',
  },
  'asset.listening_ports': { cs: 'Naslouchající porty', en: 'Listening ports' },
  'asset.ports_unread': { cs: 'Seznam portů agent nepřečetl.', en: 'The agent could not read the list of ports.' },
  'timeline.sev_warning': { cs: 'Varování', en: 'Warnings' },
  'timeline.sev_up': { cs: 'Obnovení', en: 'Recoveries' },
  'timeline.sev_info': { cs: 'Informace', en: 'Info' },
  'timeline.page_info': { cs: '{from}–{to} z {total}', en: '{from}–{to} of {total}' },
  'common.previous': { cs: 'Předchozí', en: 'Previous' },
  'common.next': { cs: 'Další', en: 'Next' },
  'api_agents.recommended_version_hint': {
    cs: 'Doporučená verze se určuje podle skriptu agenta nasazeného na serveru.',
    en: 'The recommended version comes from the agent script deployed on the server.',
  },
  'asset.ssl_unknown': { cs: 'Certifikát zatím nebyl načten', en: 'Certificate not read yet' },
  'asset.ssl_plain': {
    cs: 'Web odpovídá po nešifrovaném HTTP, certifikát proto nemá.',
    en: 'The website answers over plain HTTP, so it has no certificate.',
  },
  'asset.ssl_unknown_desc': {
    cs: 'Kontrola certifikátu proběhne při příštím HTTPS testu tohoto cíle.',
    en: 'The certificate will be checked on the next HTTPS test of this target.',
  },
  'asset.edit_monitor_title': { cs: 'Upravit nastavení monitoru', en: 'Edit Monitor Settings' },
  'asset.system_timeline': { cs: 'Systémové události (30 dní)', en: 'System Events (30 days)' },
  'asset.system_timeline_desc': {
    cs: 'Změny stavu, vzdálené akce, SSL varování a překročené limity.',
    en: 'Status changes, remote actions, SSL warnings and threshold breaches.',
  },
  'asset.tl_up': { cs: 'Obnovení provozu', en: 'Service Restored' },
  'asset.tl_maintenance': { cs: 'Plánovaná údržba', en: 'Scheduled Maintenance' },
  'asset.tl_unknown': { cs: 'Stav neznámý', en: 'State unknown' },
  'last_known.at': {
    cs: 'Poslední známé údaje, nejpozději z {when}.',
    en: 'Last known data, from {when} at the latest.',
  },
  'last_known.plain': { cs: 'Poslední známé údaje, teď se neměří.', en: 'Last known data, not being measured now.' },
  'last_known.value': { cs: 'Naposledy: {value}', en: 'Last known: {value}' },
  'last_known.report': { cs: 'Z posledního hlášení, není to živý stav', en: 'From the last report, this is not live' },
  'discord.subtitle_stale': { cs: 'Stav ze serverového widgetu.', en: 'State from the server widget.' },
  'ts3.load_failed': { cs: 'Detail serveru se nepodařilo načíst.', en: 'The server detail could not be loaded.' },
  'metric.no_fresh_value': { cs: 'bez čerstvého měření', en: 'no recent measurement' },
  'metric.not_in_days': { cs: 'v denním souhrnu není', en: 'not in a daily summary' },
  'asset.tl_config_changed': { cs: 'Nastavení monitoru upraveno', en: 'Monitor settings changed' },
  'asset.tl_remote_action': { cs: 'Vzdálená akce', en: 'Remote Action' },
  'asset.tl_ssl_warning': { cs: 'SSL varování', en: 'SSL Warning' },
  'asset.tl_domain_warning': { cs: 'Končí registrace domény', en: 'Domain registration ending' },
  'asset.tl_threshold': { cs: 'Překročen limit', en: 'Threshold Exceeded' },
  'asset.tl_monitor_added': { cs: 'Monitor přidán', en: 'Monitor Added' },
  'asset.tl_monitor_updated': { cs: 'Monitor upraven', en: 'Monitor Updated' },
  'asset.summary_title': { cs: 'Souhrn stavu', en: 'Status summary' },
  // A service watched by an agent has no process list of its own - the ranking
  // is collected on the server it runs under, and the card says so with a link
  // instead of claiming that no agent is connected.
  'asset.processes_on_parent': {
    cs: 'Procesy sbírá agent na serveru, pod kterým tato služba běží.',
    en: 'Processes are collected by the agent on the server this service runs under.',
  },
  'asset.processes_open_parent': { cs: 'Otevřít {name}', en: 'Open {name}' },
  // A type that stores no metric history gets one line, not an empty chart frame.
  'asset.no_series_type': {
    cs: 'Tento typ monitoru neukládá časové řady - sleduje se jen dostupnost.',
    en: 'This monitor type stores no time series - only availability is tracked.',
  },
  'asset.no_agent_cpanel_hint': {
    cs: 'Webhosting nemá systémového agenta, výpis procesů proto není k dispozici. Zdroje hostingu (RAM, disk, databáze, bandwidth) z cPanel exporteru najdete na záložce „Procesy“.',
    en: 'This webhosting has no system agent, so a process list is not available. Hosting resources (RAM, disk, databases, bandwidth) from the cPanel exporter are on the "Processes" tab.',
  },
  'asset.no_agent_processes': {
    cs: 'Zatím není připojen agent pro výpis procesů.',
    en: 'No agent connected yet for listing processes.',
  },
  'asset.process': { cs: 'Proces', en: 'Process' },
  'asset.detected_services': { cs: 'Nalezené služby a porty', en: 'Discovered Services / Ports' },
  'asset.same_device': { cs: 'Na stejném zařízení', en: 'On the same device' },
  'asset.no_related_services': { cs: 'Žádné navázané podslužby.', en: 'No related sub-services.' },
  'asset.charts_load_error': { cs: 'Grafy se nepodařilo načíst', en: 'Failed to load charts' },
  'asset.load_failed': {
    cs: 'Detail zařízení se nepodařilo načíst. Server neodpověděl, zkuste to znovu.',
    en: 'Could not load the device detail. The server did not answer, try again.',
  },
  'asset.no_chart_data': {
    cs: 'Data pro tento monitor nejsou v databázi k dispozici',
    en: 'No data is available in the database for this monitor',
  },
  'asset.no_chart_data_desc': {
    cs: 'Nebyla nalezena žádná naměřená historie časových řad pro zadaný rozsah {range}.',
    en: 'No measured time-series history was found for the selected range {range}.',
  },
  'asset.ts3_clients': { cs: 'Připojení klienti TS3', en: 'Connected TS3 Clients' },
  'asset.ts3_clients_value': { cs: '{online} / {max} uživatelů', en: '{online} / {max} users' },
  // No port numbers: "9987/8200" was TeamSpeak's default plus one specific
  // server's value, yet the row claimed it about every one. The real port
  // is in the monitor parameters on the same page.
  'asset.protocol_type': { cs: 'Typ protokolu', en: 'Protocol Type' },
  'asset.never_checked': { cs: 'Zatím nebyl zkontrolován', en: 'Not checked yet' },
  'asset.ago_seconds': { cs: 'Před {s} s', en: '{s}s ago' },
  'asset.ago_minutes': { cs: 'Před {m} min', en: '{m}m ago' },
  'asset.ago_hours': { cs: 'Před {h}h {m}min', en: '{h}h {m}m ago' },
  'asset.range_24h': { cs: 'Posledních 24 hodin', en: 'Last 24 Hours' },
  'asset.range_7d': { cs: 'Posledních 7 dní', en: 'Last 7 Days' },
  'asset.range_30d': { cs: 'Posledních 30 dní', en: 'Last 30 Days' },
  'asset.time_range': { cs: 'Časový rozsah', en: 'Time Range' },

  // Websites & HTTP
  'websites.loading': { cs: 'Načítám seznam webů...', en: 'Loading website list...' },
  'websites.add_website': { cs: 'Přidat nový web', en: 'Add New Website' },
  'websites.add_website_modal_title': {
    cs: 'Přidat nový sledovaný web / HTTP API',
    en: 'Add New Monitored Website / HTTP API',
  },
  'websites.avg_latency': { cs: 'Průměrná latence HTTP', en: 'Average HTTP Latency' },
  'websites.ssl_valid': { cs: 'SSL certifikáty', en: 'SSL Certificates' },
  'websites.monitored_count': { cs: 'Sledovaných webů', en: 'Monitored Sites' },
  'websites.load_error': { cs: 'Seznam webů se nepodařilo načíst.', en: 'Failed to load the website list.' },
  'websites.save_error': { cs: 'Web se nepodařilo uložit.', en: 'Failed to save the website.' },
  'websites.current_uptime': { cs: 'Aktuální dostupnost webů', en: 'Current Website Uptime' },
  'websites.uptime_hint': { cs: '{up} z {total} dostupných právě teď', en: '{up} of {total} available right now' },
  'websites.check_interval': {
    cs: 'Interval kontrol podle nastavení monitoru',
    en: 'Check interval per monitor settings',
  },
  'websites.name_label': { cs: 'Název webu / služby', en: 'Website / Service Name' },
  'websites.name_placeholder': { cs: 'např. Moje doména', en: 'e.g. My Domain' },
  'websites.url_label': { cs: 'URL Adresa (HTTP/HTTPS)', en: 'URL Address (HTTP/HTTPS)' },
  'websites.http_response': { cs: 'Odezva HTTP', en: 'HTTP response' },
  'websites.cpanel_resources': { cs: 'Zdroje hostingu (sdílené účtem):', en: 'Hosting resources (shared by account):' },
  'websites.ssl_none_read': {
    cs: 'Platnost certifikátů zatím nebyla přečtena',
    en: 'Certificate validity has not been read yet',
  },
  'websites.ssl_expired': { cs: 'Vypršelé certifikáty!', en: 'Expired certificates!' },
  'websites.ssl_days_short': { cs: '{days} {days:den|dny|dní}', en: '{days} {days:day|days}' },
  'websites.ssl_soonest': {
    cs: 'Nejbližší expirace za {days} {days:den|dny|dní}',
    en: 'Soonest expiry in {days} {days:day|days}',
  },
  'websites.ssl_refused': {
    cs: 'Certifikáty, které neprošly ověřením',
    en: 'Certificates that did not pass the check',
  },
  'websites.ssl_state_unchecked': {
    cs: 'Neověřuje se — vyprší za {days} {days:den|dny|dní}',
    en: 'Not checked — expires in {days} {days:day|days}',
  },
  'websites.ssl_label': { cs: 'SSL certifikát', en: 'SSL certificate' },
  'websites.ssl_not_read': { cs: 'zatím nepřečten', en: 'not read yet' },
  'websites.ssl_state_expired': { cs: 'Vypršel!', en: 'Expired!' },
  'websites.ssl_state_valid': {
    cs: 'Platný — vyprší za {days} {days:den|dny|dní}',
    en: 'Valid — expires in {days} {days:day|days}',
  },
  'websites.sla_label': { cs: 'SLA dostupnost', en: 'SLA availability' },
  'domain.failed': {
    cs: 'Konec registrace domén se nepodařilo načíst ({error}).',
    en: 'Could not load when the domain registrations end ({error}).',
  },
  'domain.label': { cs: 'Doména', en: 'Domain' },
  'domain.asking': { cs: 'konec registrace se zjišťuje', en: 'finding out when its registration ends' },
  'domain.unknown': { cs: 'konec registrace není známý', en: 'the end of its registration is not known' },
  'domain.ended': { cs: 'registrace měla skončit {date}', en: 'the registration was to end on {date}' },
  'domain.expired': { cs: 'registrace skončila {date}', en: 'the registration ended on {date}' },
  'domain.renewing': {
    cs: 'registrace skončila {date} a registr ji zatím sám prodloužil',
    en: 'the registration ended on {date} and the registry has extended it on its own for now',
  },
  'domain.deleted': { cs: 'v registru je zrušená', en: 'the registry has cancelled it' },
  'domain.gone': {
    cs: 'zmizela z DNS, registrace je zrušená nebo pozastavená',
    en: 'it has left DNS, the registration has been cancelled or suspended',
  },
  'domain.ends': {
    cs: 'registrace končí {date}, zbývá dní: {days}',
    en: 'the registration ends on {date}, days left: {days}',
  },
  'domain.unwatched': { cs: 'nehlídá se', en: 'not watched' },
  'domain.enter': { cs: 'Zadat datum', en: 'Enter the date' },
  'domain.change': { cs: 'Nastavit', en: 'Set up' },
  'domain.edit_label': { cs: 'Konec registrace domény {name}', en: 'End of the registration of {name}' },
  'domain.dialog_title': { cs: 'Doména {name}', en: 'Domain {name}' },
  'domain.dialog_intro': {
    cs: 'Bez prodloužené registrace přestane fungovat web i pošta.',
    en: 'Unless the registration is renewed, the website and its mail stop working.',
  },
  'domain.source_off': {
    cs: 'Dokud se doména nehlídá, monitoring se registru neptá.',
    en: 'The monitoring does not ask the registry about a domain nobody watches.',
  },
  'domain.source_registry': {
    cs: 'Na konec registrace se monitoring jednou denně ptá registru domény.',
    en: 'Once a day the monitoring asks the registry of the domain when the registration ends.',
  },
  'domain.source_early': {
    cs: 'Registru domény se monitoring teprve zeptá.',
    en: 'The monitoring has yet to ask the registry of the domain.',
  },
  'domain.source_renewing': {
    cs: 'Registr registraci po konci sám prodloužil a firma, přes kterou je doména koupená, to ještě může zrušit. Až bude prodloužení zaplacené, zadejte nové datum.',
    en: 'After its end the registry extended the registration on its own, and the company the domain was bought from can still cancel that. Once the renewal is paid, enter the new date.',
  },
  'domain.source_gone': {
    cs: 'Doména už nemá záznamy v DNS a její web neběží. Když ji zaregistrujete znovu, zadejte nové datum.',
    en: 'The domain has no records in DNS any more and its website is down. If you register it again, enter the new date.',
  },
  'domain.source_yearly': {
    cs: 'Registr téhle koncovky datum nezveřejňuje, zadejte ho proto jednou. Najdete ho u firmy, přes kterou je doména koupená. Když doména po tom dni v registru zůstane, datum se samo posune o rok.',
    en: 'The registry of this ending does not publish the date, so enter it once. The company the domain was bought from shows it. If the domain stays in the registry after that day, the date moves by a year on its own.',
  },
  'domain.source_silent': {
    cs: 'Registr domény datum neřekl. Najdete ho u firmy, přes kterou je doména koupená.',
    en: 'The registry of the domain did not say the date. The company the domain was bought from shows it.',
  },
  'domain.ends_label': { cs: 'Registrace končí', en: 'The registration ends on' },
  'domain.watch': { cs: 'Upozornit před koncem registrace', en: 'Warn before the registration ends' },
  'domain.watch_hint': {
    cs: 'Správci dostanou zprávu {days} dní předem a pak ještě několikrát, než registrace skončí.',
    en: 'The administrators get a message {days} days ahead and a few more before the registration ends.',
  },
  'domain.watch_off': {
    cs: 'Upozornění na konec domén jsou teď vypnutá v nastavení, je tam 0 dní.',
    en: 'Warnings about domains are switched off in the settings now, the limit there is 0 days.',
  },
  'websites.sla_goal': { cs: 'cíl {goal} %', en: 'target {goal} %' },
  'websites.sla_since': { cs: '{days} dní', en: '{days} days' },
  'websites.sla_since_few': { cs: '{days} dny', en: '{days} days' },
  'websites.sla_365d': { cs: 'rok', en: 'year' },
  'websites.cpanel_shared_hint': {
    cs: 'cPanel exportér vrací hodnoty celého hostingového účtu, ne jednotlivé domény — proto jsou u všech webů na stejném účtu stejné.',
    en: 'The cPanel exporter reports whole-account values, not per-domain ones — that is why all sites on the same account show the same numbers.',
  },
  'websites.view_detail': { cs: 'Detail webu', en: 'View Website Detail' },

  // Incidents
  'incidents.loading': { cs: 'Načítám stav incidentů...', en: 'Loading incident status...' },
  'incidents.subtitle': {
    cs: 'Co je rozbité teď, co bylo a odkud se měří.',
    en: 'What is broken now, what was, and where the checks come from.',
  },
  'incidents.create': { cs: 'Nahlásit nový incident', en: 'Report New Incident' },
  // The feed holds open manual incidents (a planned maintenance too), not only
  // outages, so it is not called outages (V-16).
  'incidents.active_outages': { cs: 'Probíhající výpadky a incidenty', en: 'Ongoing outages and incidents' },
  'incidents.all_ok': {
    cs: 'Všechny sledované cílové monitory a servery běží v pořádku bez výpadků.',
    en: 'All monitored target services and servers are operating normally without outages.',
  },
  'incidents.outage_start': { cs: 'Začátek výpadku', en: 'Outage Start' },
  'incidents.outage_end': { cs: 'Konec výpadku', en: 'Outage End' },
  'incidents.duration': { cs: 'Doba trvání', en: 'Duration' },
  // W1-A3: the places checks run from (action=regions), not monitors of type node.
  'incidents.locations_hint': {
    cs: 'Odkud kontroly běží, za posledních {days} dní. Místo bez výsledku déle než {min} min (dva intervaly kontrol) je označené jako odmlčené.',
    en: 'Where the checks run from, over the last {days} days. A place with no result for more than {min} min (two check intervals) is marked as gone quiet.',
  },
  'incidents.locations_loading': { cs: 'Načítám místa měření…', en: 'Loading measurement locations…' },
  'incidents.locations_empty': {
    cs: 'Za posledních {days} dní nepřišel výsledek z žádného místa měření.',
    en: 'No measurement location has reported a result in the last {days} days.',
  },
  'incidents.location_stale': { cs: 'Odmlčelo se', en: 'Gone quiet' },
  'incidents.location_active': { cs: 'Měří', en: 'Measuring' },
  'incidents.location_last': { cs: 'Poslední výsledek', en: 'Last result' },
  'incidents.location_avg': { cs: 'Průměrná odezva', en: 'Average response' },
  'incidents.ago_min': { cs: 'před {n} min', en: '{n} min ago' },
  'incidents.ago_h': { cs: 'před {n} h', en: '{n} h ago' },
  'incidents.ago_d': { cs: 'před {n} d', en: '{n} d ago' },
  // W1-A3: a failed load is its own state, never "no outages".
  'incidents.load_failed': {
    cs: 'Incidenty se nepodařilo načíst. Stav výpadků teď není známý.',
    en: 'Could not load the incidents. The outage status is unknown right now.',
  },
  'incidents.refresh_failed': {
    cs: 'Incidenty se nepodařilo obnovit. Níže je poslední načtený stav.',
    en: 'Could not refresh the incidents. Below is the last loaded state.',
  },
  'incidents.save_error': { cs: 'Incident se nepodařilo uložit.', en: 'Failed to save the incident.' },
  'incidents.name_label': { cs: 'Název incidentu', en: 'Incident Name' },
  'incidents.name_placeholder': { cs: 'např. Výpadek hostingu', en: 'e.g. Hosting outage' },
  'incidents.scope_label': { cs: 'Zasažená služba / rozsah', en: 'Affected Service / Scope' },
  'incidents.scope_all_option': { cs: 'Všechny služby (Globální výpadek)', en: 'All services (Global outage)' },
  'announce.new': { cs: 'Nové oznámení', en: 'New announcement' },
  'announce.edit_title': { cs: 'Upravit oznámení', en: 'Edit the announcement' },
  'announce.explain': {
    cs: 'Uvidí ho každý nahoře na stavové stránce. Není to incident: nikoho neupozorní, nikdo ho nemusí uzavírat a v historii výpadků nezůstane.',
    en: 'Everyone will see it at the top of the status page. It is not an incident: it alerts nobody, nobody has to close it and it stays out of the history of outages.',
  },
  'announce.text': { cs: 'Text oznámení', en: 'Text of the announcement' },
  'announce.text_placeholder': {
    cs: 'např. V neděli od 8:00 stěhujeme server. Web může být chvíli mimo provoz.',
    en: 'e.g. We are moving the server on Sunday from 8:00. The website may be down for a while.',
  },
  'announce.text_en': { cs: 'Anglicky (nepovinné)', en: 'In English (optional)' },
  'announce.text_en_placeholder': {
    cs: 'Když zůstane prázdné, uvidí i anglická stránka první text.',
    en: 'Left empty, the English page shows the first text.',
  },
  'announce.kind': { cs: 'Druh', en: 'Kind' },
  'announce.ends': { cs: 'Kdy samo skončí', en: 'When it ends by itself' },
  'announce.end_hour': { cs: '1 hodina', en: '1 hour' },
  'announce.end_midnight': { cs: 'Do půlnoci', en: 'Until midnight' },
  'announce.end_days3': { cs: '3 dny', en: '3 days' },
  'announce.end_week': { cs: 'Týden', en: 'A week' },
  'announce.ends_hint': { cs: 'Zmizí {at}, za {lasts}.', en: 'It disappears at {at}, in {lasts}.' },
  'announce.ends_past': { cs: 'Konec musí být v budoucnosti.', en: 'The end has to be in the future.' },
  'announce.save_failed': { cs: 'Oznámení se nepodařilo uložit.', en: 'Could not save the announcement.' },
  'announce.running': { cs: 'Oznámení na stavové stránce', en: 'Announcements on the status page' },
  'announce.ends_at': { cs: 'Skončí {at}, za {lasts}', en: 'Ends at {at}, in {lasts}' },
  'announce.by': { cs: 'napsal účet {user}', en: 'written by {user}' },
  'announce.end_now': { cs: 'Ukončit teď', en: 'End it now' },
  'announce.end_confirm': {
    cs: 'Ukončit oznámení? Ze stavové stránky zmizí hned.',
    en: 'End the announcement? It disappears from the status page at once.',
  },
  'announce.end_failed': { cs: 'Oznámení se nepodařilo ukončit.', en: 'Could not end the announcement.' },
  'incidents.say_title': { cs: 'Zpráva pro návštěvníky', en: 'Message for the visitors' },
  'incidents.say_title_hidden': { cs: 'Zpráva k incidentu', en: 'Message about the incident' },
  'incidents.say_ready': { cs: 'Hotové věty', en: 'Ready sentences' },
  'incidents.say_text': { cs: 'Text zprávy', en: 'Text of the message' },
  'incidents.say_placeholder': {
    cs: 'Vyberte větu, nebo napište vlastní.',
    en: 'Pick a sentence, or write your own.',
  },
  'incidents.say_placeholder_own': { cs: 'Napište, co se děje.', en: 'Write what is going on.' },
  'incidents.say_both': {
    cs: 'Uvidí to každý na stavové stránce, v angličtině jako „{other}“',
    en: 'Everyone will see it on the status page, in Czech as “{other}”',
  },
  'incidents.say_own': {
    cs: 'Uvidí to každý na stavové stránce přesně tak, jak to napíšete, i v její anglické verzi.',
    en: 'Everyone will see it on the status page exactly as you write it, in its Czech version too.',
  },
  'incidents.say_hidden': {
    cs: 'Tahle služba na stavové stránce není. Zprávu uvidí jen přihlášení, kteří ji mají přiřazenou.',
    en: 'This service is not on the status page. Only signed-in people it is assigned to will see the message.',
  },
  'incidents.say_takes_over': {
    cs: 'Incident tím zároveň převezmete.',
    en: 'It also takes the incident over.',
  },
  'incidents.say_publish': { cs: 'Zveřejnit', en: 'Publish' },
  'incidents.say_save': { cs: 'Uložit zprávu', en: 'Save the message' },
  'incidents.say_publish_close': { cs: 'Zveřejnit a uzavřít incident', en: 'Publish and close the incident' },
  'incidents.say_save_close': { cs: 'Uložit a uzavřít incident', en: 'Save and close the incident' },
  'incidents.active_badge_one': { cs: '{count} probíhající', en: '{count} ongoing' },
  'incidents.active_badge_few': { cs: '{count} probíhající', en: '{count} ongoing' },
  'incidents.active_badge_other': { cs: '{count} probíhajících', en: '{count} ongoing' },
  'incidents.view_outage': { cs: 'Detail výpadku', en: 'View Outage Detail' },
  'incidents.manual_badge': { cs: 'Ručně nahlášeno', en: 'Manually Reported' },
  'incidents.created_label': { cs: 'Vytvořeno', en: 'Created' },
  'incidents.resolved_label': { cs: 'Vyřešeno', en: 'Resolved' },

  // Insights (W1-B6: only what the server measured or computed)
  'insights.subtitle': {
    cs: 'Co vyplývá z naměřených dat: weby mimo provoz, končící certifikáty, trendy a odchylky a doporučení pro routery.',
    en: 'What the measured data says: websites that are down, expiring certificates, trends and deviations, and router recommendations.',
  },

  // Reports & SLA
  'reports.loading': { cs: 'Načítám SLA metriky z databáze…', en: 'Loading SLA metrics from database…' },
  'reports.coverage': {
    cs: '{period} (data od {date}): starší dny v databázi nejsou, čísla níže pokrývají jen změřenou dobu.',
    en: '{period} (data from {date}): older days are not in the database, the numbers below cover only the measured time.',
  },
  'reports.subtitle': {
    cs: 'Reálná data z monitorovací databáze — uptime, výpadky, doba obnovení (MTTR) a důvody výpadků.',
    en: 'Real data from the monitoring database — uptime, outages, recovery time (MTTR), and outage causes.',
  },
  'reports.export_pdf': { cs: 'Tisknout / PDF', en: 'Print / PDF' },
  'reports.mttr': { cs: 'Průměrná doba obnovení (MTTR)', en: 'Mean Time To Recovery (MTTR)' },
  'reports.csv_uptime': { cs: 'Uptime SLA (%)', en: 'Uptime SLA (%)' },
  'reports.csv_outage_min': { cs: 'Celkový výpadek (min)', en: 'Total Outage (min)' },
  'reports.csv_total_checks': { cs: 'Celkem kontrol', en: 'Total Checks' },
  'reports.csv_mttr': { cs: 'MTTR (s)', en: 'MTTR (s)' },
  'reports.export_csv': { cs: 'Exportovat CSV', en: 'Export CSV' },
  'reports.overall_sla': { cs: 'Celkové plnění SLA', en: 'Overall SLA Compliance' },
  'reports.sla_target_value': { cs: 'SLA cíl: {goal}', en: 'SLA target: {goal}' },
  'reports.total_outage_30d': { cs: 'Celkový výpadek ({period})', en: 'Total outage ({period})' },
  'reports.outage_sum_hint': { cs: 'Suma výpadků všech cílů', en: 'Sum of outages across all targets' },
  'reports.mttr_hint': {
    cs: 'Průměr z výpadků, které v tomto období skončily',
    en: 'The mean of the outages that ended in this period',
  },
  'reports.sla_per_monitor_title': {
    cs: 'Plnění SLA garancí po jednotlivých serverech a webech',
    en: 'SLA Compliance by Individual Server and Website',
  },
  'reports.sla_per_monitor_desc': {
    cs: 'Za {period}, nejhorší nahoře. Výpadek se měří proti rozpočtu, který cíl SLA dovoluje za změřenou dobu. Název otevře podrobnosti.',
    en: 'For {period}, worst first. Downtime is measured against the allowance the SLA goal gives over the measured time. The name opens the details.',
  },
  'reports.period_90': { cs: 'Kvartál', en: 'Quarter' },
  'reports.period_365': { cs: 'Rok', en: 'Year' },
  'reports.month_label': { cs: 'Kalendářní měsíc', en: 'Calendar month' },
  'reports.month_pick': { cs: 'Měsíc…', en: 'Month…' },
  // The words for a period, put into the sentences below after "za" and "in".
  'reports.period_last': { cs: 'posledních {days} dní', en: 'the last {days} days' },
  'reports.period_so_far': { cs: '{month} do dneška', en: '{month} so far' },
  'reports.month_closed': {
    cs: 'Měsíc už skončil, proto tu není aktuální stav ani percentily odezvy: jednotlivé kontroly se drží jen 30 dní. Poslední výpadek je podle incidentu, tedy od potvrzení výpadku do potvrzeného návratu.',
    en: 'The month is over, so there is no current status and there are no latency percentiles: single checks are kept for 30 days only. The last outage is taken from its incident, from the confirmed failure to the confirmed return.',
  },
  'reports.approx_days': {
    cs: 'Část těchto dnů zná databáze jen podle počtu kontrol, bez časů. Výpadek za ně je odhad podle podílu neúspěšných.',
    en: 'The database knows some of these days only by their number of checks, without times. Their downtime is an estimate from the share of failed ones.',
  },
  'reports.row_since': { cs: 'měří se od {date}', en: 'measured since {date}' },
  'reports.no_monitors': { cs: 'Žádné monitory k zobrazení.', en: 'No monitors to display.' },
  'reports.total_checks_30d': { cs: 'Celkem kontrol ({period})', en: 'Total checks ({period})' },
  'reports.no_outage': { cs: 'Bez výpadku', en: 'No outage' },
  'reports.mttr_ongoing': { cs: 'Výpadek probíhá', en: 'Outage ongoing' },
  'websites.cpanel_empty': { cs: 'Bez hodnot', en: 'No figures' },
  'websites.cpanel_last_known': { cs: 'Poslední známé hodnoty', en: 'Last known figures' },
  'websites.cpanel_server_wide': { cs: 'Část hodnot za celý server', en: 'Some figures are server-wide' },
  'reports.not_measured_period': {
    cs: 'Za {period} nic neměřilo.',
    en: 'Nothing measured in {period}.',
  },
  'reports.current_status': { cs: 'Aktuální stav', en: 'Current Status' },
  'reports.measured_time': { cs: 'Změřený čas', en: 'Measured time' },
  'reports.measured_of': { cs: '{measured} z {days} d', en: '{measured} of {days} d' },
  'reports.percentile_title': {
    cs: 'Percentilové rozložení latence (p50 / p95 / p99)',
    en: 'Latency Percentile Distribution (p50 / p95 / p99)',
  },
  'reports.percentile_aria': { cs: 'Co znamenají percentily odezvy', en: 'What the latency percentiles mean' },
  'reports.percentile_tooltip_title': { cs: 'Co percentily znamenají', en: 'What the percentiles mean' },
  'reports.p50_label': { cs: 'p50 (medián):', en: 'p50 (median):' },
  'reports.p50_desc': {
    cs: 'polovina kontrol byla rychlejší, polovina pomalejší — nejlépe vystihuje typickou odezvu.',
    en: 'half of the checks were faster, half slower — best represents typical latency.',
  },
  'reports.p95_label': { cs: 'p95:', en: 'p95:' },
  'reports.p95_desc': {
    cs: '95 % kontrol bylo rychlejších, zbylých 5 % jsou špičky (dočasné zpomalení, zátěž).',
    en: '95% of checks were faster, the remaining 5% are spikes (temporary slowdowns, load).',
  },
  'reports.p99_label': { cs: 'p99:', en: 'p99:' },
  'reports.p99_desc': {
    cs: 'jen 1 % kontrol bylo pomalejších — ojedinělé extrémní špičky, často síťový problém nebo přetížený server.',
    en: 'only 1% of checks were slower — rare extreme spikes, often a network issue or overloaded server.',
  },
  'reports.percentile_hint': {
    cs: 'Vysoké p95/p99 při nízkém p50 = nekonzistentní výkon. Hledejte příčinu v době těch špiček (log serveru, zátěž), ne v průměru.',
    en: 'High p95/p99 with a low p50 means inconsistent performance. Look for the cause at the time of those spikes (server logs, load), not in the average.',
  },
  'reports.p50_value_label': { cs: 'p50 (Medián):', en: 'p50 (Median):' },
  'reports.p95_value_label': { cs: 'p95 (Špičky):', en: 'p95 (Spikes):' },
  'reports.p99_value_label': { cs: 'p99 (Kritické špičky):', en: 'p99 (Critical Spikes):' },
  'reports.last_outage_title': { cs: 'Poslední výpadek', en: 'Last Outage' },
  'reports.last_outage_incident': { cs: 'Poslední výpadek podle incidentu', en: 'Last outage from its incident' },
  'reports.outage_ongoing': { cs: 'dosud', en: 'ongoing' },
  'reports.outage_end_unmeasured': { cs: 'konec nezměřen', en: 'end not measured' },
  'reports.mttr_unmeasured': { cs: 'Nezměřeno', en: 'Not measured' },
  'reports.mttr_after': { cs: 'Skončil až po tomto měsíci', en: 'Ended after this month' },
  'reports.reason_label': { cs: 'Důvod:', en: 'Reason:' },
  'reports.no_outage_30d': { cs: 'Žádný výpadek za {period}.', en: 'No outage in {period}.' },
  'reports.no_confirmed_outage_short': { cs: 'Bez potvrzeného výpadku', en: 'No confirmed outage' },
  'reports.no_incident_outage': {
    cs: 'Za {period} není zapsaný žádný potvrzený výpadek. Minuty výpadku bývají z krátkých selhání, z kontrol vzdálené sondy nebo z krátkého mlčení agenta.',
    en: 'No confirmed outage is on record in {period}. Such outage minutes usually come from short failures, remote probe checks or a short silence of an agent.',
  },
  'reports.view_detail': { cs: 'Otevřít detail', en: 'View Detail' },
  'reports.prometheus_btn': { cs: 'Otevřít Prometheus výstup', en: 'Open Prometheus Output' },
  'reports.copy_url': { cs: 'Kopírovat URL metrik', en: 'Copy Metrics URL' },
  'common.copied': { cs: 'Zkopírováno', en: 'Copied' },
  'common.copy_failed': { cs: 'Zkopírujte ručně', en: 'Copy it by hand' },
  'reports.generate_token_btn': {
    cs: 'Aktivovat Prometheus token (1-klik)',
    en: 'Activate Prometheus Token (1-Click)',
  },
  'reports.generate_token_failed': { cs: 'Token se nepodařilo vygenerovat.', en: 'Failed to generate the token.' },
  'reports.pdf_header_subtitle': {
    cs: 'Oficiální garance dostupnosti, výpadky a auditní výkaz SLA',
    en: 'Official Uptime Guarantee, Outages & SLA Audit Report',
  },
  'reports.pdf_audit_report': { cs: 'Auditní výkaz SLA', en: 'SLA Audit Report' },
  'reports.pdf_period': { cs: 'Období: {period}', en: 'Period: {period}' },
  'reports.pdf_generated_at': { cs: 'Vygenerováno: {date} {time}', en: 'Generated: {date} {time}' },
  'reports.pdf_source': { cs: 'Zdroj: {host}', en: 'Source: {host}' },

  // Users
  'users.subtitle': { cs: 'Účty, role a přístup do administrace.', en: 'Accounts, roles, and admin access.' },
  'users.add_user': { cs: 'Nový uživatel', en: 'New User' },
  'users.load_error': { cs: 'Načtení uživatelů selhalo', en: 'Failed to load users' },
  'users.account_list': { cs: 'Seznam účtů', en: 'Account List' },
  'users.none': { cs: 'Žádní uživatelé.', en: 'No users.' },
  'users.col_user': { cs: 'Uživatel', en: 'User' },
  'users.col_security': { cs: 'Zabezpečení', en: 'Security' },
  'users.you_suffix': { cs: '(vy)', en: '(you)' },
  'users.role_admin': { cs: 'Administrátor', en: 'Administrator' },
  'users.role_user': { cs: 'Uživatel', en: 'User' },
  'users.password_only': { cs: 'jen heslo', en: 'password only' },
  'users.edit_aria': { cs: 'Upravit {name}', en: 'Edit {name}' },
  'users.delete_aria': { cs: 'Smazat {name}', en: 'Delete {name}' },
  'users.deleted_notice': { cs: 'Uživatel {name} byl smazán.', en: 'User {name} was deleted.' },
  'users.edit_desc': {
    cs: 'Heslo nechte prázdné, pokud ho nechcete měnit.',
    en: "Leave the password blank if you don't want to change it.",
  },
  'users.new_desc': {
    cs: 'Bez hesla se odešle pozvánka s odkazem na jeho nastavení.',
    en: 'Without a password, an invitation with a setup link will be sent.',
  },
  'users.field_username': { cs: 'Uživatelské jméno', en: 'Username' },
  'users.field_email': { cs: 'E-mail', en: 'Email' },
  'users.field_phone': { cs: 'Telefon', en: 'Phone' },
  'users.field_role': { cs: 'Role', en: 'Role' },
  'users.field_monitors': { cs: 'Přístup k monitorům', en: 'Monitor access' },
  'users.monitors_admin': { cs: 'Administrátor vidí všechny monitory.', en: 'An administrator sees every monitor.' },
  'users.monitors_count': { cs: '{count} přiřazeno', en: '{count} assigned' },
  'users.monitors_hint': {
    cs: 'Uživatel uvidí jen zaškrtnuté monitory a jen je může sledovat. Měnit je může dál jen administrátor. Zapnout pronajatý server mu můžete povolit v úpravě monitoru, v části Panel hostingu.',
    en: 'The user sees only the ticked monitors and can only view them. Changes stay with administrators. You can let them switch a rented server on when you edit its monitor, under Hosting panel.',
  },
  'users.monitors_load_error': {
    cs: 'Seznam monitorů se nepodařilo načíst.',
    en: 'The monitor list could not be loaded.',
  },
  'users.monitors_none': { cs: 'Zatím tu nejsou žádné monitory.', en: 'There are no monitors yet.' },
  'users.field_new_password': { cs: 'Nové heslo', en: 'New Password' },
  'users.field_password': { cs: 'Heslo', en: 'Password' },
  'users.password_unchanged': { cs: 'Beze změny', en: 'Unchanged' },
  'users.password_invite': { cs: 'Prázdné = poslat pozvánku', en: 'Empty = send invitation' },
  'users.save_updated': { cs: 'Uživatel {name} byl upraven.', en: 'User {name} was updated.' },
  'users.save_invited': {
    cs: 'Účet {name} byl vytvořen, pozvánka odeslána na {email}.',
    en: 'Account {name} was created, invitation sent to {email}.',
  },
  'users.save_created': { cs: 'Účet {name} byl vytvořen.', en: 'Account {name} was created.' },
  'users.save_created_no_invite': {
    cs: 'Účet {name} byl vytvořen, ale pozvánku se nepodařilo odeslat.',
    en: 'Account {name} was created, but the invitation could not be sent.',
  },
  'users.save_failed': { cs: 'Uložení selhalo.', en: 'Save failed.' },
  'users.save_btn': { cs: 'Uložit', en: 'Save' },
  'users.delete_failed': { cs: 'Smazání selhalo.', en: 'Deletion failed.' },
  'users.delete_confirm_title': { cs: 'Smazat uživatele?', en: 'Delete user?' },
  'users.delete_confirm_prefix': { cs: 'Účet', en: 'The account' },
  'users.delete_confirm_suffix': { cs: 'bude nenávratně odstraněn.', en: 'will be permanently removed.' },
  'users.deleting': { cs: 'Mažu…', en: 'Deleting…' },
  'users.login_required_desc': {
    cs: 'Správa uživatelů je dostupná jen přihlášeným administrátorům.',
    en: 'User management is only available to logged-in administrators.',
  },
  'users.insufficient_perms_desc': {
    cs: 'Správu uživatelů může otevřít jen administrátor.',
    en: 'Only an administrator can open user management.',
  },

  // API & Agents
  'api_agents.title': { cs: 'API a agenti', en: 'API & Agents' },
  'api_agents.subtitle': {
    cs: 'Verze agentů, jejich klíče a postup instalace.',
    en: 'Agent versions, their keys and how to install them.',
  },
  'api_agents.copy_cmd': { cs: 'Kopírovat příkaz', en: 'Copy Command' },
  'api_agents.desc_linux': {
    cs: 'Automatický sběr CPU, RAM, zátěže disku, běžících procesů a služeb pro Debian, Ubuntu, CentOS a RHEL.',
    en: 'Automatic collection of CPU, RAM, disk load, running processes, and services for Debian, Ubuntu, CentOS, and RHEL.',
  },
  'api_agents.desc_openwrt': {
    cs: 'Lehký shell agent přímo pro routery OpenWrt/LEDE. Využívá ubus, iwinfo, /proc a podporuje bezpečné vzdálené akce (potvrzovací pingy).',
    en: 'A lightweight shell agent built for OpenWrt/LEDE routers. Uses ubus, iwinfo, /proc, and supports secure Remote Actions (confirmation pings).',
  },
  'api_agents.desc_windows': {
    cs: 'PowerShell agent pro Windows Server 2016 / 2019 / 2022. Do Plánovače úloh ho zaregistruje příkaz z postupu níže, agent sám to nedělá.',
    en: 'PowerShell agent for Windows Server 2016 / 2019 / 2022. The command in the steps below registers it in Task Scheduler, the agent does not do it itself.',
  },
  'api_agents.desc_cpanel': {
    cs: 'Není to agent, ale skript v kořenové složce webu. Monitoring z něj při kontrole webu čte disk, paměť, procesy a databázi hostingu. Bez klíče neodpoví nikomu.',
    en: "Not an agent but a script in the website's root folder. The monitoring reads the hosting's disk, memory, processes and database from it along with the check of the website. Without the key it answers nobody.",
  },
  'api_agents.note_cpanel': {
    cs: 'Příkazy spusťte v kořenové složce webu, třeba v Terminálu cPanelu. Poslední vypíše klíč. Do nastavení monitoru toho webu, v části Nastavení webu a cPanelu, pak zadejte adresu skriptu a za ni ?key= a ten klíč.',
    en: "Run the commands in the website's root folder, for example in cPanel's Terminal. The last one prints the key. Then enter the script's address in the settings of that website's monitor, under Website & cPanel Settings, followed by ?key= and that key.",
  },
  'api_agents.desc_docker': {
    cs: 'Izolovaný Docker kontejner pro provoz v prostředí Docker / Kubernetes bez zásahu do hostitelského OS.',
    en: 'An isolated Docker container for running in Docker / Kubernetes environments without touching the host OS.',
  },
  'api_agents.install_scripts_title': {
    cs: 'Instalační skripty agentů dle platformy',
    en: 'Agent Installation Scripts by Platform',
  },
  'api_agents.install_scripts_desc': {
    cs: 'Vyberte váš cílový systém pro zobrazení správného příkazu a postupu instalace',
    en: 'Select your target system to see the correct command and installation steps',
  },
  'api_agents.setup_note_label': { cs: 'Poznámka k nastavení:', en: 'Setup note:' },
  'api_agents.version_status_title': {
    cs: 'Stav verzí a automatické aktualizace agentů ({count})',
    en: 'Version Status & Automatic Agent Updates ({count})',
  },
  'api_agents.status_outdated': { cs: 'Zjištěna neaktuální verze agenta', en: 'Outdated agent version detected' },
  'api_agents.status_all_ok': { cs: 'Všichni agenti aktuální', en: 'All agents up to date' },
  'api_agents.loading': { cs: 'Načítám agenty…', en: 'Loading agents…' },
  'api_agents.load_failed': { cs: 'Seznam agentů se nepodařilo načíst.', en: 'Failed to load the list of agents.' },
  'api_agents.no_agents': { cs: 'Žádní registrovaní agenti v databázi.', en: 'No registered agents in the database.' },
  'api_agents.inactive': { cs: 'Neaktivní', en: 'Inactive' },
  'api_agents.activity_unknown': { cs: 'Aktivita neznámá', en: 'Activity unknown' },
  'api_agents.version_outdated': {
    cs: 'v{version} (neaktuální, doporučeno v{latest})',
    en: 'v{version} (Outdated — Recommended v{latest})',
  },
  'api_agents.version_current': { cs: 'v{version} (aktuální verze)', en: 'v{version} (Current Version)' },
  'api_agents.version_unreported': { cs: 'Verze nehlášena', en: 'Version not reported' },
  'api_agents.auto_update_on': { cs: 'Auto-updates: Zapnuto', en: 'Auto-updates: On' },
  'api_agents.auto_update_off': { cs: 'Auto-updates: Vypnuto', en: 'Auto-updates: Off' },
  'api_agents.outdated_warning_title': { cs: 'Agent je neaktuální!', en: 'The agent is outdated!' },
  'api_agents.outdated_warning_desc': {
    cs: 'Běží verze v{version}, na serveru je připravená v{latest}.',
    en: 'It runs version v{version}, and the server has v{latest} ready.',
  },
  'api_agents.outdated_updates_itself': {
    cs: 'Agent se má aktualizovat sám. Když tu stará verze zůstane do druhého dne, stáhněte novou ručně.',
    en: 'The agent should update itself. If the old version is still here the next day, download the new one by hand.',
  },
  'api_agents.outdated_failed': {
    cs: 'Agent se zkusil aktualizovat sám, ale nepovedlo se to.',
    en: 'The agent tried to update itself and could not.',
  },
  'api_agents.outdated_failed_why': { cs: 'Důvod je na stránce zařízení', en: "The device's page says why" },
  'api_agents.outdated_download': {
    cs: 'Novou verzi stáhněte ručně.',
    en: 'Download the new version by hand.',
  },
  'api_agents.privacy_title': { cs: 'Soukromí a žádná telemetrie', en: 'Privacy and no telemetry' },
  'api_agents.privacy_chip': { cs: 'Bez telemetrie', en: 'No telemetry' },
  // Alerts and a few questions do leave the server. The website's documentation
  // names them all, and its claims.test.ts compares that list with the code.
  'api_agents.privacy_desc': {
    cs: 'Naměřená data se ukládají do databáze na vašem serveru, pod vaší kontrolou, a aplikace neposílá žádnou telemetrii. Ven jdou upozornění, která si nastavíte, a pár dotazů, třeba registru, kdy končí vaše doména. Celý seznam je v dokumentaci.',
    en: 'Measured data is stored in the database on your server, under your control, and the app sends no telemetry. What leaves it are the alerts you set up and a few questions, such as when your domain ends. The documentation has the whole list.',
  },
  'api_agents.auth_title': {
    cs: 'Autentizace agentů a upozornění na verzi',
    en: 'Agent authentication and version alerts',
  },
  'api_agents.auth_desc': {
    cs: 'Každé hlášení agenta ověřuje jeho klíč a vzdálené akce se podepisují HMAC-SHA256. Zastaralou verzi agenta ukazuje tato stránka a týdenní souhrn. Incident, SMS ani samostatný e-mail kvůli ní nevznikne, stejně jako kvůli neúspěšné akci, kterou poslal správce. Když nepomůže restart, který monitoring spustil sám, správci zprávu dostanou.',
    en: 'Every agent report is checked against its key, and remote actions are signed with HMAC-SHA256. An outdated agent shows on this page and in the weekly digest. Neither that nor a failed action an administrator sent opens an incident or sends an SMS or an e-mail of its own. When a restart the monitoring started by itself does not help, the administrators get a message.',
  },
  'api_agents.key_hmac_badge': { cs: 'Klíč + HMAC-SHA256', en: 'Key + HMAC-SHA256' },

  // Setup / Login
  'setup.verifying': { cs: 'Ověřuji údaje...', en: 'Verifying credentials...' },
  'setup.confirm_2fa': { cs: 'Potvrdit 2FA kód a přihlásit se', en: 'Confirm 2FA Code & Log In' },
  'setup.login_success': {
    cs: 'Přihlášení úspěšné! Přesměrovávám na dashboard...',
    en: 'Login successful! Redirecting to dashboard...',
  },
  'setup.recovery_used': {
    cs: 'Přihlásili jste se záložním kódem, podruhé už platit nebude.',
    en: 'You signed in with a recovery code, it will not work again.',
  },
  'setup.go_on': { cs: 'Pokračovat', en: 'Continue' },
  'setup.totp_required_error': {
    cs: 'Účet má aktivní 2FA. Zadejte šestimístný kód z autentikační aplikace (Google/Microsoft Authenticator) a klikněte na Přihlásit znovu.',
    en: 'This account has 2FA enabled. Enter the 6-digit code from your authenticator app (Google/Microsoft Authenticator) and click Log In again.',
  },
  'setup.login_failed': {
    cs: 'Přihlášení selhalo. Zkontrolujte své přihlašovací údaje.',
    en: 'Login failed. Check your login credentials.',
  },
  'setup.refused_credentials': {
    cs: 'Nesprávné uživatelské jméno nebo heslo.',
    en: 'Invalid username or password.',
  },
  'setup.refused_code': {
    cs: 'Kód nesedí. Zadejte ten, který aplikace ukazuje právě teď, nebo záložní kód, který jste ještě nepoužili.',
    en: 'The code does not match. Enter the one the app shows right now, or a recovery code you have not used yet.',
  },
  'setup.refused_used': {
    cs: 'Tenhle kód už jednou přihlásil a podruhé neplatí. Počkejte na další, aplikace ho ukáže do půl minuty.',
    en: 'This code has signed in once already and does not work again. Wait for the next one, the app shows it within half a minute.',
  },
  'setup.refused_locked': {
    cs: 'Příliš mnoho neúspěšných pokusů. Zkuste to znovu za {n} min.',
    en: 'Too many failed attempts. Try again in {n} min.',
  },
  'setup.refused_no_pending': {
    cs: 'Přihlášení už na kód nečeká. Začněte prosím znovu jménem a heslem.',
    en: 'The sign-in is no longer waiting for a code. Please start again with your name and password.',
  },
  'setup.install_failed': { cs: 'Instalace selhala.', en: 'Installation failed.' },
  'setup.forgot_processed': {
    cs: 'Žádost o reset hesla pro {email} byla zpracována. Pokud účet existuje, obdržíte e-mail s instrukcemi.',
    en: 'The password reset request for {email} has been processed. If the account exists, you will receive an email with instructions.',
  },
  'setup.forgot_failed_http': {
    cs: 'Žádost o obnovu hesla se nepodařilo odeslat (HTTP {status}). Zkuste to prosím znovu.',
    en: 'The password reset request could not be sent (HTTP {status}). Please try again.',
  },
  'setup.forgot_failed_network': {
    cs: 'Žádost o obnovu hesla se nepodařilo odeslat - server je nedostupný. Zkuste to prosím znovu.',
    en: 'The password reset request could not be sent - the server is unreachable. Please try again.',
  },
  'setup.ended': {
    cs: 'Přihlášení mezitím skončilo. Přihlaste se prosím znovu.',
    en: 'Your sign-in has ended in the meantime. Please sign in again.',
  },
  'setup.login_subtitle': {
    cs: 'Přihlášení správce do monitorovacího systému',
    en: 'Administrator login to the monitoring system',
  },
  'setup.install_subtitle': {
    cs: 'Vítejte v instalaci monitorovacího rozhraní. Vytvořte první administrátorský účet.',
    en: 'Welcome to the monitoring interface installation. Create the first administrator account.',
  },
  'setup.password_placeholder': { cs: 'Zadejte heslo', en: 'Enter your password' },
  'setup.username_placeholder': { cs: 'Např. admin', en: 'e.g. admin' },
  'setup.admin_email_label': { cs: 'E-mail administrátora', en: 'Administrator Email' },
  'setup.forgot_password': { cs: 'Zapomenuté heslo?', en: 'Forgot password?' },
  'setup.totp_hint': {
    cs: 'Zadejte 6místný kód z autentikační aplikace, nebo jeden ze záložních kódů (xxxxx-xxxxx).',
    en: 'Enter the 6-digit code from your authenticator app, or one of your recovery codes (xxxxx-xxxxx).',
  },
  'setup.oauth_or': { cs: 'Nebo se přihlaste jedním kliknutím:', en: 'Or sign in with one click:' },
  'setup.forgot_title': { cs: 'Obnovení zapomenutého hesla', en: 'Password Recovery' },
  'setup.forgot_email_placeholder': { cs: 'Váš e-mail', en: 'Your email' },
  'setup.forgot_submit': { cs: 'Odeslat', en: 'Submit' },
  'setup.totp_code_label': { cs: 'Ověřovací kód 2FA', en: '2FA verification code' },
  'setup.oauth_with': { cs: 'Přihlásit se přes {provider}', en: 'Sign in with {provider}' },
  'setup.pending_2fa_hint': {
    cs: 'Přihlášení čeká na kód dvoufázového ověření. Zadejte kód z autentikační aplikace, nebo jeden ze záložních kódů.',
    en: 'The sign-in is waiting for its two-factor code. Enter the code from your authenticator app, or one of your recovery codes.',
  },
  'setup.pending_2fa_other': { cs: 'Přihlásit se jinak', en: 'Sign in another way' },
  'oauth.error_state': {
    cs: 'Odpověď poskytovatele nepatří k přihlášení, které tento prohlížeč začal (neplatný nebo starý stav). Zkuste to znovu.',
    en: 'The provider answered for a sign-in this browser did not start (an invalid or old state). Try again.',
  },
  'oauth.error_generic': {
    cs: 'Přihlášení přes externí účet se nepodařilo dokončit. Zkuste to znovu.',
    en: 'The sign-in with an external account did not finish. Try again.',
  },
  'oauth.error_unavailable': {
    cs: 'Přihlášení přes {provider} není na tomto serveru nastavené.',
    en: 'Sign-in with {provider} is not set up on this server.',
  },
  'oauth.error_denied': {
    cs: 'Přihlášení přes {provider} bylo u poskytovatele zrušeno.',
    en: 'The sign-in with {provider} was cancelled at the provider.',
  },
  'oauth.error_not_linked': {
    cs: 'Tenhle účet {provider} není propojený s žádným uživatelem. Přihlaste se heslem a propojte ho v Profilu.',
    en: 'This {provider} account is not linked to any user. Sign in with your password and link it in your Profile.',
  },
  'oauth.error_taken': {
    cs: 'Tenhle účet {provider} už má propojený jiný uživatel. Nic se nepropojilo.',
    en: 'Another user already has this {provider} account linked. Nothing was linked.',
  },
  'oauth.error_provider': {
    cs: 'Poskytovatel {provider} účet nepotvrdil: výměna kódu za token nebo načtení identity selhala. Zkuste to znovu.',
    en: '{provider} did not confirm the account: exchanging the code for a token or reading the identity failed. Try again.',
  },
  'oauth.error_link_session': {
    cs: 'Propojení začal účet, který tu už není přihlášený. Nic se nepropojilo. Přihlaste se a začněte znovu v Profilu.',
    en: 'The link was started by an account that is no longer signed in here. Nothing was linked. Sign in and start again in your Profile.',
  },
  'oauth.linked': { cs: 'Účet {provider} je propojený.', en: 'Your {provider} account is linked.' },
  'install.title': { cs: 'Instalace', en: 'Installation' },
  'install.progress': { cs: 'Postup instalace', en: 'Installation progress' },
  'install.step_database': { cs: 'Databáze', en: 'Database' },
  'install.step_account': { cs: 'Účet správce', en: 'Admin account' },
  'install.step_cron': { cs: 'Cron', en: 'Cron' },
  'install.loading': { cs: 'Zjišťuji stav instalace…', en: 'Checking the installation…' },
  'install.status_failed': {
    cs: 'Stav serveru se nepodařilo zjistit ({error}).',
    en: 'Could not read the state of the server ({error}).',
  },
  'install.unreachable_title': {
    cs: 'Databáze neodpovídá, nebo chybí config.php.',
    en: 'The database does not answer, or config.php is missing.',
  },
  'install.unreachable_desc': {
    cs: 'Pokud monitoring už běžel, bývá to jen krátký výpadek databáze. Zkuste to za chvíli znovu. Když to trvá, opravte přes FTP údaje k databázi v config.php. Soubor nemažte, je v něm nastavení a bez něj by instalaci mohl dokončit kdokoli.',
    en: 'If the monitoring already ran here, this is usually a short outage of the database. Try again in a moment. If it lasts, correct the database settings in config.php over FTP. Do not delete the file, it holds your settings and without it anybody could finish the installation.',
  },
  'install.working': { cs: 'Pracuji…', en: 'Working…' },
  'install.db_intro': {
    cs: 'Vytvořte v administraci hostingu prázdnou databázi a uživatele a zadejte je sem.',
    en: 'Create an empty database and a user in your hosting panel and enter them here.',
  },
  'install.requirements': {
    cs: 'PHP {php} nesplňuje požadavky. Chybějící rozšíření: {missing}',
    en: 'PHP {php} does not meet the requirements. Missing extensions: {missing}',
  },
  'install.db_host': { cs: 'Server databáze', en: 'Database host' },
  'install.db_name': { cs: 'Název databáze', en: 'Database name' },
  'install.db_user': { cs: 'Uživatel databáze', en: 'Database user' },
  'install.db_password': { cs: 'Heslo databáze', en: 'Database password' },
  'install.db_ok': { cs: 'Spojení s databází funguje.', en: 'The database connection works.' },
  'install.db_not_empty': {
    cs: 'Databáze není prázdná (tabulek: {tables}, účtů: {users}). Jde o existující instalaci?',
    en: 'The database is not empty ({tables} tables, {users} accounts). Is this an existing installation?',
  },
  'install.test_db': { cs: 'Otestovat spojení', en: 'Test the connection' },
  'install.write_config': { cs: 'Uložit config.php', en: 'Save config.php' },
  'install.copy_where': { cs: 'Uložte ho jako {file} do {dir}.', en: 'Save it as {file} in {dir}.' },
  'install.copy_placeholder': {
    cs: 'Místo {placeholder} vloží tlačítko Kopírovat vaše heslo.',
    en: 'The Copy button puts your password in place of {placeholder}.',
  },
  'install.copy_failed': {
    cs: 'Schránka není dostupná. Zkopírujte text ručně a heslo doplňte sami.',
    en: 'The clipboard is not available. Copy the text by hand and fill in the password yourself.',
  },
  'install.copy': { cs: 'Kopírovat s heslem', en: 'Copy with the password' },
  'install.saved_it': { cs: 'config.php je nahraný, pokračovat', en: 'config.php is uploaded, continue' },
  'install.schema_intro': {
    cs: 'Teď se v databázi vytvoří tabulky monitoringu.',
    en: 'Now the monitoring tables are created in the database.',
  },
  'install.schema_partial': {
    cs: 'Část tabulek už existuje. Import doplní chybějící a existující nechá být.',
    en: 'Some tables already exist. The import adds the missing ones and leaves the rest alone.',
  },
  'install.import_schema': { cs: 'Vytvořit tabulky', en: 'Create the tables' },
  'install.schema_failed_statement': {
    cs: 'Selhal příkaz č. {n} v schema.sql.',
    en: 'Statement {n} of schema.sql failed.',
  },
  'install.password_min': { cs: 'Aspoň 8 znaků.', en: 'At least 8 characters.' },
  'install.create_account': { cs: 'Vytvořit účet a pokračovat', en: 'Create the account and continue' },
  'install.cron_intro': {
    cs: 'Monitoring měří jen tehdy, když ho cron spouští každou minutu. V administraci hostingu k tomu zadejte příkaz, nebo adresu, podle toho, co hosting umí.',
    en: 'Monitoring measures only while cron runs it every minute. Give your hosting panel a command or an address for that, whichever it takes.',
  },
  'install.cron_loading': { cs: 'Připravuji řádek pro cron…', en: 'Preparing the cron line…' },
  'install.cron_tab_cli': { cs: 'crontab -e', en: 'crontab -e' },
  'install.cron_schedule': { cs: 'Jak často', en: 'How often' },
  'install.cron_every_minute': { cs: 'Jednou za minutu', en: 'Once a minute' },
  'install.cron_command': { cs: 'Příkaz', en: 'Command' },
  'install.cron_url': { cs: 'Adresa', en: 'Address' },
  'install.cron_url_key': {
    cs: 'Je v ní klíč, který kontroly spouští, takže ji nikde nezveřejňujte.',
    en: 'It holds the key that starts the checks, so do not publish it.',
  },
  'install.cron_later': {
    cs: 'Příkaz i adresu najdete potom v Nastavení.',
    en: 'You will find the command and the address in Settings.',
  },
  'install.cron_php_path': {
    cs: 'Pokud cron hlásí „php: command not found“, nahraďte php plnou cestou k PHP 8.2 nebo novějšímu. Říká ji nápověda hostingu.',
    en: 'If cron reports "php: command not found", replace php with the full path to PHP 8.2 or newer. The help of your hosting says what it is.',
  },
  'install.cron_user': {
    cs: 'Patří do crontabu uživatele {user}, pod kterým běží web (sudo crontab -u {user} -e). Jiný uživatel nemusí umět přečíst config.php a kontroly by neběžely.',
    en: 'It belongs in the crontab of the user {user}, which the website runs as (sudo crontab -u {user} -e). Another user may not be able to read config.php, and the checks would not run.',
  },
  'install.cron_user_unknown': {
    cs: 'Patří do crontabu uživatele, pod kterým běží web. Jiný uživatel nemusí umět přečíst config.php a kontroly by neběžely.',
    en: 'It belongs in the crontab of the user the website runs as. Another user may not be able to read config.php, and the checks would not run.',
  },
  'install.cron_waiting': { cs: 'Čekám na první běh cronu…', en: 'Waiting for the first cron run…' },
  'install.cron_ok': {
    cs: 'Cron běží, první běh doběhl v {time}.',
    en: 'Cron is running, the first run finished at {time}.',
  },
  'install.cron_health_failed': {
    cs: 'Stav cronu se nepodařilo zjistit ({error}). Zkouším to znovu.',
    en: 'Could not read the cron status ({error}). Trying again.',
  },
  'install.open_dashboard': { cs: 'Otevřít přehled', en: 'Open the dashboard' },
  'install.skip_cron': { cs: 'Dokončím později, otevřít přehled', en: 'Finish later, open the dashboard' },

  // Settings
  'settings.subtitle': {
    cs: 'Správa parametrů platformy, notifikačních kanálů, OAuth integrací a brandingu.',
    en: 'Manage platform parameters, notification channels, OAuth integrations, and branding.',
  },
  'settings.load_error': { cs: 'Nepodařilo se načíst nastavení z API.', en: 'Failed to load settings from the API.' },
  'settings.save_error': { cs: 'Chyba při ukládání.', en: 'Error while saving.' },
  'settings.digest_unknown_result': { cs: 'Neznámý výsledek.', en: 'Unknown result.' },
  'settings.digest_comm_error': { cs: 'Chyba při komunikaci se serverem.', en: 'Error communicating with the server.' },
  'settings.login_required_desc': {
    cs: 'Konfigurace nastavení je přístupná pouze přihlášeným administrátorům.',
    en: 'Settings configuration is only accessible to logged-in administrators.',
  },
  'settings.go_to_login': { cs: 'Přejít na přihlášení', en: 'Go to Login' },
  'settings.insufficient_perms_desc_prefix': {
    cs: 'Konfigurace systémových nastavení je přístupná výhradně uživatelům s rolí',
    en: 'System settings configuration is only accessible to users with the role',
  },
  'settings.role_admin': { cs: 'administrátor', en: 'administrator' },
  'settings.loading': { cs: 'Načítání nastavení…', en: 'Loading settings…' },
  'settings.tab_general': { cs: 'Obecné', en: 'General' },
  'settings.tab_notifications': { cs: 'Notifikace', en: 'Notifications' },
  'settings.tab_integrations': { cs: 'Integrace', en: 'Integrations' },
  'settings.tab_appearance': { cs: 'Vzhled', en: 'Appearance' },
  'settings.general_section': { cs: 'Obecné nastavení', en: 'General Settings' },
  'settings.site_title_label': { cs: 'Název stavové stránky', en: 'Status Page Title' },
  'settings.site_url_label': {
    cs: 'Veřejná URL stavové stránky (bez lomítka na konci)',
    en: 'Public Status Page URL (no trailing slash)',
  },
  'settings.site_url_hint': {
    cs: 'Adresa, na které běží /status i /app (např. https://bloodkings.eu). Vedou sem odkazy z e-mailů, instalace agentů i RSS. Cesta za doménou se ignoruje.',
    en: 'The address that serves /status and /app (e.g. https://bloodkings.eu). Links in emails, agent installs and RSS lead here. Any path after the domain is ignored.',
  },
  'settings.cron_key_label': {
    cs: 'Bezpečnostní klíč cronu (parametr ?key=... v adrese)',
    en: 'Cron Security Key (URL parameter ?key=...)',
  },
  'settings.cron_key_placeholder': { cs: 'Např. secure123key', en: 'e.g. secure123key' },
  'settings.cron_key_hint': {
    cs: 'Když klíč změníte, opravte adresu i v plánovači hostingu. Příkaz klíč nepotřebuje.',
    en: 'After changing the key, correct the address in the hosting scheduler too. The command needs no key.',
  },
  'settings.cron_title': { cs: 'Spouštění kontrol (cron)', en: 'Running the checks (cron)' },
  'settings.cron_location_label': { cs: 'Lokace hlavního serveru', en: 'Main Server Location' },
  'settings.cron_location_placeholder': {
    cs: 'Necháte prázdné pro AUTO detekci nebo např. 🇩🇪 Frankfurt, DE',
    en: 'Leave empty for AUTO detection, or e.g. 🇩🇪 Frankfurt, DE',
  },
  'settings.cron_location_hint': {
    cs: 'Prázdné nebo AUTO = automaticky zjištěno dle IP hostingu.',
    en: 'Empty or AUTO = automatically detected from the hosting IP.',
  },
  'settings.sla_goal_label': { cs: 'Cílová dostupnost SLA (%)', en: 'SLA Uptime Target (%)' },
  'settings.sla_goal_hint': {
    cs: 'Používá se v měsíčním infrastructure reportu.',
    en: 'Used in the monthly infrastructure report.',
  },
  'settings.ssl_alert_label': { cs: 'Varování před vypršením SSL (dní)', en: 'SSL Expiry Warning (days)' },
  'settings.domain_alert_label': { cs: 'Varování před koncem domény (dní)', en: 'Domain Expiry Warning (days)' },
  'settings.domain_alert_hint': {
    cs: 'Kdy která doména končí, řekne její registr. Kde to neřekne, zadá se to na stránce Weby. 0 = domény nehlídat.',
    en: 'The registry of each domain says when it ends. Where it does not, enter it on the Websites page. 0 = do not watch domains.',
  },
  'settings.collection_max_age_label': {
    cs: 'Limit stáří sběru dat (sekundy)',
    en: 'Data collection staleness limit (seconds)',
  },
  'settings.collection_max_age_hint': {
    cs: 'Když poslední dokončený běh cronu zestárne nad tuhle hodnotu, ohlásí to hlídač běžící mimo tenhle server. Výchozí 900 s = 15 minut.',
    en: 'When the last completed cron run grows older than this, the watchdog running outside this server reports it. Default 900 s = 15 minutes.',
  },
  'settings.ts3_version_label': {
    cs: 'Poslední známá verze TeamSpeak serveru',
    en: 'Latest known TeamSpeak server version',
  },
  'settings.ts3_version_hint': {
    cs: 'Volitelné. Podle toho se pozná, že běžící server je pozadu.',
    en: 'Optional. Used to tell whether a running server is behind.',
  },
  'settings.proc_days_label': { cs: 'Historie procesů (dní)', en: 'Process history (days)' },
  'settings.proc_days_hint': {
    cs: 'Jak dlouho držet, kdo kdy žral CPU a paměť. 0 = nesbírat vůbec a smazat, co je uložené. Čtyři agenti za 30 dní zaberou zhruba 250 MB.',
    en: 'How long to keep who used CPU and memory when. 0 = do not collect at all and drop what is stored. Four agents over 30 days take about 250 MB.',
  },
  'settings.proc_peak_after_label': { cs: 'Prořezat na špičky po (dnech)', en: 'Thin to peaks after (days)' },
  'settings.proc_peak_after_hint': {
    cs: 'Po téhle době zůstanou jen vzorky ze špiček. 0 = neprořezávat, držet vše po celou dobu.',
    en: 'After this long only peak samples are kept. 0 = never thin, keep everything for the full retention.',
  },
  'settings.proc_peak_pct_label': { cs: 'Co je špička (% CPU / MB RAM)', en: 'Peak threshold (% CPU / MB RAM)' },
  'settings.proc_peak_pct_hint': { cs: 'Použije se jen při prořezávání.', en: 'Only used when thinning.' },
  'settings.trusted_proxies_label': {
    cs: 'Důvěryhodné proxy (CIDR, oddělené čárkou)',
    en: 'Trusted proxies (CIDR, comma separated)',
  },
  'settings.trusted_proxies_hint': {
    cs: 'Jen pro vlastní reverzní proxy (nginx, HAProxy), která přidává adresu návštěvníka do X-Forwarded-For - rozsahy Cloudflare jsou zabudované. Z těchto adres se věří hlavičce s IP návštěvníka. Odjinud by si každý mohl do protokolu zapsat cizí adresu a obejít zamykání účtu. Prázdné = důvěřuje se jen Cloudflare.',
    en: 'Only for your own reverse proxy (nginx, HAProxy) that appends the visitor address to X-Forwarded-For - Cloudflare ranges are built in. The visitor IP header is trusted from these addresses. From anywhere else anyone could write a foreign address into the log and bypass account lockout. Empty = only Cloudflare is trusted.',
  },
  'settings.smtp_desc': {
    cs: 'SMTP připojení pro odesílání notifikací. Prázdný SMTP server = výchozí PHP mail().',
    en: 'SMTP connection for sending notifications. Empty SMTP server = default PHP mail().',
  },
  'settings.smtp_locked': { cs: 'SMTP je nastaveno pevně v', en: 'SMTP is hardcoded in' },
  'settings.smtp_locked_suffix': { cs: 'a nelze ho změnit odsud.', en: 'and cannot be changed from here.' },
  'settings.email_lang_label': {
    cs: 'Výchozí jazyk odchozích e-mailů (uživatelé si mohou nastavit vlastní v profilu)',
    en: 'Default outgoing email language (users can override it in their profile)',
  },
  'settings.lang_cs': { cs: 'Čeština', en: 'Czech' },
  'settings.smtp_user_label': { cs: 'SMTP účet a odesílatel (e-mail)', en: 'SMTP account and sender (email)' },
  'settings.smtp_user_hint': {
    cs: 'Přihlašuje se jím k SMTP serveru a zprávy odcházejí z něj. Musí to být schránka, ke které patří heslo níže.',
    en: 'It signs in to the SMTP server and the messages are sent from it. It must be the mailbox the password below belongs to.',
  },
  'settings.smtp_host_label': { cs: 'SMTP server (host)', en: 'SMTP Server (Host)' },
  'settings.smtp_secure_label': { cs: 'Zabezpečení SMTP', en: 'SMTP Security' },
  'settings.smtp_secure_none': { cs: 'Bez zabezpečení', en: 'No encryption' },
  'settings.smtp_pass_label': { cs: 'Heslo SMTP', en: 'SMTP Password' },
  'settings.smtp_pass_placeholder': { cs: 'Heslo k e-mailové schránce', en: 'Password for the mailbox' },
  'settings.channel_email': { cs: 'E-mail (SMTP)', en: 'Email (SMTP)' },
  'settings.sms_title': { cs: 'Notifikace přes SMS bránu', en: 'SMS Gateway Notifications' },
  'settings.sms_gateway_label': { cs: 'Placená SMS brána', en: 'Paid SMS Gateway' },
  'settings.sms_gateway_none': { cs: 'Žádná (SMS notifikace vypnuty)', en: 'None (SMS notifications disabled)' },
  'settings.twilio_from_label': { cs: 'Odesílací číslo Twilio (From)', en: 'Twilio Sending Number (From)' },
  'settings.smsbrana_user_label': { cs: 'SMSbrana.cz: přihlašovací jméno (API)', en: 'SMS Gateway - Login Name (API)' },
  'settings.smsbrana_pass_label': { cs: 'SMSbrana.cz: heslo (API)', en: 'SMS Gateway - Password (API)' },
  'settings.agent_offline_timeout_label': {
    cs: 'Časový limit pro označení agenta za offline (minuty)',
    en: 'Timeout to Mark Agent Offline (minutes)',
  },
  'settings.agent_offline_timeout_hint': {
    cs: 'Doba neaktivity, po které bude agent považován za odpojeného. 0 = detekce neaktivity vypnuta.',
    en: 'Period of inactivity after which the agent is considered disconnected. 0 = inactivity detection disabled.',
  },
  'settings.agent_alerts_label': {
    cs: 'Upozornění z agentů: WAN, LTE, disky, firewall, DNS, limity CPU/RAM/HDD, restarty, paměť, služby a napájení',
    en: 'Agent alerts: WAN, LTE, disks, firewall, DNS, CPU/RAM/HDD limits, restarts, memory, services and power',
  },
  'settings.agent_admin_only_label': {
    cs: 'Upozornění z agentů doručovat pouze administrátorům',
    en: 'Deliver agent alerts to administrators only',
  },
  'settings.agent_outdated_hint': {
    cs: 'Zastaralou verzi agenta systém pozná, označí u monitoru a uvede v týdenním souhrnu. Samostatný e-mail o ní neposílá.',
    en: 'An outdated agent version is detected, flagged on the monitor and listed in the weekly digest. It gets no email of its own.',
  },
  'settings.alert_grouping_label': {
    cs: 'Stejné změny u více monitorů poslat v jedné zprávě',
    en: 'Send the same change of several monitors as one message',
  },
  'settings.alert_grouping_hint': {
    cs: 'Když v jednom kole kontrol spadne víc webů, přijde o nich jedna zpráva, po návratu také. Zpráva kvůli tomu může čekat až minutu. Každý v ní najde jen monitory, o kterých má dostávat upozornění. Do PagerDuty jde každý monitor zvlášť.',
    en: 'When several sites go down in the same round of checks, one message comes about all of them, and one when they return. A message may wait up to a minute for that. Everybody finds in it only the monitors they are to hear about. Each monitor goes to PagerDuty on its own.',
  },
  'settings.quiet_hours_label': {
    cs: 'Tiché hodiny: posílat jen to, co nepočká',
    en: 'Quiet hours: send only what cannot wait',
  },
  'settings.quiet_hours_from': { cs: 'Začínají v', en: 'Start at' },
  'settings.quiet_hours_to': { cs: 'Končí v', en: 'End at' },
  'settings.quiet_hours_hint': {
    cs: 'Varování, jejich konec a plánovaná údržba počkají na konec tichých hodin a přijdou v jedné zprávě. Dál hned přijde výpadek a návrat, mlčící agent, ztráta připojení nebo LTE zálohy, selhávající disk, router bez firewallu, spadlá služba, napájení z baterie a eskalace. Platí pro všechny příjemce, v čase serveru. Co zrovna čeká, ukazují Odchozí zprávy.',
    en: "Warnings, the end of one and planned maintenance wait until the quiet hours end and come in one message. An outage and a return, a silent agent, a lost connection or LTE backup, a failing disk, a router without its firewall, a failed service, power from a battery and escalation still come at once. This applies to every recipient, in the server's time. What is waiting is shown in Outgoing messages.",
  },
  // Escalation: until now configurable only in the legacy admin.
  'settings.escalation_title': {
    cs: 'Eskalace nepřevzatých výpadků',
    en: 'Escalation of unacknowledged outages',
  },
  'settings.escalation_enabled_label': { cs: 'Zapnout eskalaci', en: 'Enable escalation' },
  'settings.escalation_enabled_hint': {
    cs: 'Když výpadek nikdo nepřevezme (tlačítko Převzít u incidentu) do nastavené doby, ohlásí se ještě jednou na jiný kanál. Každý incident eskaluje nejvýš jednou.',
    en: 'If nobody acknowledges an outage (the Acknowledge button on an incident) within the set time, it is reported once more to a different channel. Each incident escalates at most once.',
  },
  'settings.escalation_after_label': { cs: 'Lhůta na převzetí (minuty)', en: 'Time to acknowledge (minutes)' },
  'settings.escalation_after_hint': {
    cs: 'Počítá se od vzniku incidentu. Výchozí 15 minut.',
    en: 'Measured from when the incident started. Default 15 minutes.',
  },
  'settings.escalation_webhook_label': {
    cs: 'Eskalační webhook (Discord/Slack)',
    en: 'Escalation webhook (Discord/Slack)',
  },
  'settings.escalation_webhook_hint': {
    cs: 'Záměrně jiný kanál než běžná upozornění - eskalace má smysl tam, kde první zpráva zapadla.',
    en: 'Deliberately a different channel from regular alerts - escalation only helps where the first message went unnoticed.',
  },
  'settings.escalation_no_channel': {
    cs: 'Eskalace je zapnutá, ale nemá kam hlásit. Bez vyplněného webhooku se nic neodešle a incidenty na eskalaci čekají dál.',
    en: 'Escalation is enabled but has nowhere to report. Without a webhook nothing is sent and incidents keep waiting to escalate.',
  },
  'settings.agent_token_label': { cs: 'Token pro auto-registraci agentů', en: 'Agent Auto-Registration Token' },
  'chart.tool_restore': { cs: 'Zrušit přiblížení', en: 'Reset zoom' },
  'chart.tool_png': { cs: 'Uložit PNG', en: 'Save PNG' },
  'chart.tool_csv': { cs: 'Export CSV', en: 'Export CSV' },
  'chart.aria_over_time': { cs: '{title} v čase', en: '{title} over time' },
  'chart.summary_no_data': { cs: '{label}: žádná data', en: '{label}: no data' },
  'chart.summary_stats': {
    cs: '{label}: minimum {min} {unit}, maximum {max} {unit}, průměr {avg} {unit}',
    en: '{label}: minimum {min} {unit}, maximum {max} {unit}, average {avg} {unit}',
  },
  'chart.summary_gaps': { cs: '{n} přerušení měření', en: '{n} breaks in measurement' },
  'chart.tooltip_range': { cs: 'Rozsah dne', en: 'Range that day' },
  'chart.tooltip_samples': { cs: '{n} měření', en: '{n} measurements' },
  'metric.gaps': { cs: 'Přerušení měření', en: 'Breaks in measurement' },
  'metric.typical': { cs: 'Obvykle (medián)', en: 'Typically (median)' },
  'metric.of_daily_averages': { cs: 'z denních průměrů', en: 'of daily averages' },
  'metric.per_day': { cs: 'za den', en: 'per day' },
  'metric.worse_end_high': { cs: 'Horší konec (p95)', en: 'Worse end (p95)' },
  'metric.worse_end_low': { cs: 'Horší konec (p5)', en: 'Worse end (p5)' },
  'metric.worst_high': { cs: 'Nejhorší (špička)', en: 'Worst (peak)' },
  'metric.worst_low': { cs: 'Nejhorší', en: 'Worst' },
  'metric.best_high': { cs: 'Nejlepší', en: 'Best' },
  'metric.samples': { cs: 'Měření v období', en: 'Measurements in the window' },
  'metric.measured_from': { cs: 'Měřeno z: {place}.', en: 'Measured from: {place}.' },
  'metric.is_it_good': { cs: 'Je to v pořádku?', en: 'Is this all right?' },
  'metric.verdict_threshold_ok': { cs: 'pod nastaveným prahem', en: 'below the configured threshold' },
  'metric.verdict_threshold_warning': { cs: 'nad varovným prahem', en: 'above the warning threshold' },
  'metric.verdict_threshold_critical': { cs: 'nad kritickým prahem', en: 'above the critical threshold' },
  'metric.verdict_usual': { cs: 'v obvyklém rozmezí', en: 'in the usual range' },
  'metric.verdict_unusual': { cs: 'na horším konci období', en: 'at the worse end of the window' },
  'metric.verdict_none': { cs: 'bez měřítka', en: 'no yardstick' },
  'metric.p95_neutral': { cs: 'Horní pásmo (p95)', en: 'Upper band (p95)' },
  'metric.peak_neutral': { cs: 'Špička', en: 'Peak' },
  'metric.min_neutral': { cs: 'Minimum', en: 'Minimum' },
  'metric.verdict_against_limit': {
    cs: 'Porovnáno s limitem nastaveným u monitoru ({value}).',
    en: 'Compared against the limit configured on the monitor ({value}).',
  },
  'metric.verdict_against_band': {
    cs: 'Porovnáno s varovným pásmem ({band}), které leží pod nastaveným limitem ({limit}).',
    en: 'Compared against the warning band ({band}), which sits below the configured limit ({limit}).',
  },
  'metric.verdict_against_tail': {
    cs: 'Horší konec období je {value} a aktuální hodnota je za ním.',
    en: 'The worse end of the window is {value}, and the current value is past it.',
  },
  'culprits.at_picked_when': {
    cs: 'Okamžik vybraný v grafu: {when}. Klikněte jinam pro jiný.',
    en: 'The moment picked in the chart: {when}. Click elsewhere for another.',
  },
  'culprits.at_peak_when': {
    cs: 'Špička zvoleného období: {when}. Kliknutím do grafu se podíváte jinam.',
    en: 'The peak of the chosen window: {when}. Click the chart to look elsewhere.',
  },
  'metric.verdict_against_window': {
    cs: 'Porovnáno se zvoleným obdobím, kde obvyklá hodnota je {value}.',
    en: 'Compared against the chosen window, where the usual value is {value}.',
  },
  'metric.verdict_no_yardstick': {
    cs: 'Pro tuhle metriku není nastavený práh ani pevná stupnice.',
    en: 'This metric has neither a configured threshold nor a fixed scale.',
  },
  'corr.show_all': { cs: 'Zobrazit všechny', en: 'Show all' },
  'asset.more_metrics': { cs: 'Další měřené metriky ({count})', en: 'Other measured metrics ({count})' },
  // The alert strip's toggle and the one-line summaries it shows folded.
  'collector.never_short': { cs: 'Cron se nikdy nepřihlásil.', en: 'Cron never reported in.' },
  'collector.stale_short': { cs: 'Poslední běh cronu před {minutes} min.', en: 'Cron last ran {minutes} min ago.' },
  'sitehealth.self_off_short': {
    cs: 'V nastavení chybí adresa webu (site_url).',
    en: 'The site address (site_url) is missing in the settings.',
  },
  'collector.heading': { cs: 'Sběr dat neběží', en: 'Data collection is not running' },
  'collector.last_known': {
    cs: 'Stavy a hodnoty jsou jen poslední známé.',
    en: 'States and values are only the last known ones.',
  },
  'collector.unverified': {
    cs: 'Sběr dat neběží, stav služeb nelze ověřit.',
    en: 'Data collection is not running, service status cannot be verified.',
  },
  'collector.probe_failed': { cs: 'Kontrola sběru dat se nepovedla', en: 'The data collection check failed' },
  'avail.title': { cs: 'Dostupnost', en: 'Availability' },
  'avail.load_failed': { cs: 'Dostupnost se nepodařilo načíst.', en: 'Could not load the availability.' },
  'notif.title': { cs: 'Odeslané notifikace', en: 'Notifications sent' },
  'iftraffic.title': { cs: 'Provoz po dnech (30 dní)', en: 'Traffic by day (30 days)' },
  'iftraffic.load_failed': {
    cs: 'Provoz po dnech se nepodařilo načíst.',
    en: 'Could not load the daily traffic.',
  },
  'proctop.title': { cs: 'Kdo bral výkon za posledních 24 hodin', en: 'What used the machine in the last 24 hours' },
  'settings.confirm_failures_label': {
    cs: 'Potvrdit výpadek až po N neúspěšných kontrolách',
    en: 'Confirm an outage only after N failed checks',
  },
  'settings.confirm_failures_hint': {
    cs: '1 = hlásit hned při první neúspěšné kontrole. Jedna neúspěšná kontrola bývá zopakované spojení, pomalá odpověď DNS nebo zahozený paket. Každá se zapíše do historie i tak, čeká jen verdikt.',
    en: '1 = alert on the first failed check. One failed check is often a retried connection, a slow DNS answer or a dropped packet. Every one is recorded either way, only the verdict waits.',
  },
  'settings.confirm_recoveries_label': {
    cs: 'Potvrdit obnovení až po N úspěšných kontrolách',
    en: 'Confirm a recovery only after N passing checks',
  },
  'settings.confirm_recoveries_hint': {
    cs: '1 = ukončit výpadek hned při první úspěšné kontrole. Když server padá a vrací se, jedna úspěšná kontrola uzavře incident a další neúspěšná otevře nový, pokaždé se dvěma upozorněními. Vyšší číslo z nich udělá jeden výpadek. Do historie se zapíše každá kontrola.',
    en: '1 = end an outage on the first passing check. When a server keeps dropping off and coming back, one passing check closes the incident and the next failure opens a new one, with two notices each time. A higher number keeps them one outage. Every check is recorded either way.',
  },
  'proctop.hint': {
    cs: 'Průměr a špička za období, ne jen poslední hlášení. Průměr je přes všechny minuty období. Minuta, kdy proces nebyl mezi deseti největšími, se počítá jako nula, takže krátká špička nepředběhne celodenní zátěž.',
    en: 'The average and the peak over the window, not just the last report. The average is over every minute of the window. A minute when the process was not among the ten largest counts as zero, so a short spike does not outrank a load that lasted all day.',
  },
  'proctop.cpu': { cs: 'Procesor', en: 'Processor' },
  'infra.own_channels': { cs: 'Vlastní kanály pro tenhle monitor', en: 'Channels for this monitor' },
  'maint.start': { cs: 'Zapnout údržbu', en: 'Start maintenance' },
  'shell.skip_to_content': { cs: 'Přeskočit na obsah', en: 'Skip to content' },
  'app_shell.nav_label': { cs: 'Navigace', en: 'Navigation' },
  'metric.forecast_label': {
    cs: 'Odhad zaplnění (za {days} {days:den|dny|dní})',
    en: 'Projected full (in {days} {days:day|days})',
  },
  'metric.compare_toggle': { cs: 'Porovnat s předchozím obdobím', en: 'Compare with the previous period' },
  'metric.compare_label': { cs: 'Předchozí období', en: 'The previous period' },
  'asset.traffic_combined': { cs: 'Provoz po linkách (WAN + LTE)', en: 'Traffic by link (WAN + LTE)' },
  'metric.zoom_window': {
    cs: 'Čísla níž popisují přiblížený výsek: {from} až {to}.',
    en: 'The numbers below describe the zoomed window: {from} to {to}.',
  },
  'metric.heatmap_no_sample': { cs: 'bez měření', en: 'not measured' },
  'metric.heatmap_aria': {
    cs: 'Hodinová mřížka naměřených hodnot po dnech',
    en: 'Hour-by-day grid of measured values',
  },
  'metric.heatmap_summary': {
    cs: 'Nejvyšší hodnota {value} {unit} připadá na {day} v {hour}:00.',
    en: 'The highest value, {value} {unit}, falls on {day} at {hour}:00.',
  },
  'corr.summary': {
    cs: 'Nejsilnější souběh má {label} ({value}), porovnáno {total} metrik.',
    en: 'The strongest relationship is {label} ({value}), out of {total} metrics compared.',
  },
  'corr.summary_none': {
    cs: 'Žádná z porovnávaných metrik nemá spočitatelný souběh.',
    en: 'None of the compared metrics has a computable relationship.',
  },
  'settings.show_secret': { cs: 'Zobrazit hodnotu', en: 'Show the value' },
  'settings.hide_secret': { cs: 'Skrýt hodnotu', en: 'Hide the value' },
  'settings.redetect_location': { cs: 'Zjistit lokalitu znovu', en: 'Detect the location again' },
  'infra.clear_history': { cs: 'Smazat historii měření', en: 'Erase the measured history' },
  'infra.clear_history_hint': {
    cs: 'Smaže všechna měření, logy i denní agregace tohohle monitoru. Incidenty, anotace, odběry a záznamy odeslaných zpráv a vzdálených akcí zůstanou. Nevratné. Pro potvrzení opište přesný název monitoru.',
    en: 'Erases every measurement, log row and daily aggregate of this monitor. Incidents, annotations, subscriptions and the records of messages sent and remote actions run stay. Irreversible. Type the exact monitor name to confirm.',
  },
  'infra.clear_history_name': { cs: 'Přesný název monitoru', en: 'The exact name of the monitor' },
  'infra.clear_history_done': { cs: 'Historie smazána.', en: 'History erased.' },
  'maint.cancel_plan': { cs: 'Zrušit naplánovanou údržbu', en: 'Cancel scheduled maintenance' },
  'maint.end': { cs: 'Ukončit údržbu', en: 'End maintenance' },
  'maint.explain': {
    cs: 'Dokud trvá, výpadky se nehlásí a do dostupnosti se nepočítají.',
    en: 'While it lasts, outages are not reported and do not count into the availability.',
  },
  'maint.prompt': { cs: 'Popis údržby (nepovinné)', en: 'What the maintenance is (optional)' },
  'maint.prompt_example': { cs: 'např. Výměna disku', en: 'e.g. Replacing a disk' },
  'maint.seen': { cs: 'Uvidí ho i návštěvníci stavové stránky.', en: 'Visitors of the status page see it too.' },
  'maint.seen_at': {
    cs: 'Návštěvníci stavové stránky ho uvidí u: {names}',
    en: 'Visitors of the status page see it at: {names}',
  },
  'maint.unseen': { cs: 'Na stavové stránce vidět nebude.', en: 'The status page does not show it.' },
  'maint.ends': { cs: 'Konec (nepovinné)', en: 'End (optional)' },
  'maint.hours': { cs: '{n} {n:hodina|hodiny|hodin}', en: '{n} {n:hour|hours}' },
  'maint.endless': { cs: 'Bez konce', en: 'No end' },
  'maint.span_endless': { cs: 'od {at}, bez konce', en: 'from {at}, no end' },
  'maint.until_ended': { cs: 'Trvá, dokud ji neukončíte.', en: 'It lasts until you end it.' },
  'maint.services_hint': {
    cs: 'Zaškrtnuté budou v údržbě spolu s ním.',
    en: 'The ticked ones go into maintenance with it.',
  },
  'maint.own_active': {
    cs: '{name}: údržbu už má ({span}), ta zůstane beze změny.',
    en: '{name}: already in maintenance ({span}), that stays as it is.',
  },
  'maint.own_planned': {
    cs: '{name}: údržba je naplánovaná ({span}) a zůstane beze změny. Dokud nezačne, výpadky se hlásí.',
    en: '{name}: maintenance is scheduled ({span}) and stays as it is. Until it begins, outages are reported.',
  },
  'maint.end_text': {
    cs: 'Údržbu mají i jeho služby. U zaškrtnutých skončí spolu s ním.',
    en: 'Its services are in maintenance too. It ends for the ticked ones as well.',
  },
  'maint.kept': { cs: 'Vlastní údržba zůstala: {names}', en: 'Kept their own maintenance: {names}' },
  'infra.own_channels_hint': {
    cs: 'Prázdné pole znamená globální kanál z Nastavení. Vyplněné přebíjí jen pro tenhle monitor.',
    en: 'An empty field means the global channel from Settings. A filled one overrides it for this monitor only.',
  },
  'infra.own_discord': { cs: 'Discord webhook URL', en: 'Discord webhook URL' },
  'infra.own_slack': { cs: 'Slack webhook URL', en: 'Slack webhook URL' },
  'infra.own_tg_token': { cs: 'Telegram bot token', en: 'Telegram bot token' },
  'infra.own_tg_chat': { cs: 'Telegram chat ID', en: 'Telegram chat ID' },
  'proctop.ram': { cs: 'Paměť', en: 'Memory' },
  'proctop.avg': { cs: 'prům.', en: 'avg' },
  'proctop.max': { cs: 'špička', en: 'peak' },
  'proctop.empty': {
    cs: 'Za posledních 24 hodin nejsou uložené žádné vzorky procesů.',
    en: 'No process samples are stored for the last 24 hours.',
  },
  'proctop.disabled': {
    cs: 'Historie procesů je vypnutá (Nastavení → Obecné → Historie procesů), takže tuhle otázku zatím zodpovědět nejde.',
    en: 'Process history is switched off (Settings → General → Process history), so this question cannot be answered yet.',
  },
  'iftraffic.hint': {
    cs: 'Součet za každý den a rozhraní, jak ho hlásí agent. Chybějící den znamená, že se ten den nehlásilo, ne nulový provoz.',
    en: 'The total for each day and interface as the agent reports it. A missing day means nothing was reported that day, not zero traffic.',
  },
  'iftraffic.rx': { cs: 'Staženo', en: 'Downloaded' },
  'iftraffic.tx': { cs: 'Odesláno', en: 'Uploaded' },
  'incidents.escalated_at': { cs: 'Eskalováno {when}', en: 'Escalated {when}' },
  'notif.desc': {
    cs: 'Co o tomhle monitoru odešlo, kterým kanálem a jestli to kanál přijal.',
    en: 'What went out about this monitor, on which channel, and whether the channel took it.',
  },
  'notif.failed': { cs: '{n} neodesláno', en: '{n} not delivered' },
  'notif.empty': {
    cs: 'V protokolu o tomhle monitoru nic není.',
    en: 'The log has nothing about this monitor.',
  },
  'notif.not_delivered': { cs: 'kanál zprávu nepřijal', en: 'the channel did not take the message' },
  'notif.unconfirmed': { cs: '{n} nepotvrzeno', en: '{n} unconfirmed' },
  'notif.grouped': {
    cs: 'společná zpráva o {n} {n:monitoru|monitorech|monitorech}',
    en: 'one message about {n} {n:monitor|monitors}',
  },
  'avail.d1': { cs: '24 hodin', en: '24 hours' },
  'avail.since': { cs: '(data od {date})', en: '(data from {date})' },
  'avail.note': {
    cs: 'Podíl času, kdy služba běžela, v každém okně. Čas, kdy se neměřilo, se do podílu nepočítá, mlčící agent se počítá jako výpadek. Prázdné okno znamená, že se v něm neměřilo - ne stoprocentní dostupnost.',
    en: 'The share of time the service was up in each window. Time nobody measured is left out of the share, a silent agent counts as an outage. An empty window means nothing was measured in it, not full availability.',
  },
  'collector.never': {
    cs: 'Cron se nikdy nepřihlásil, takže žádná hodnota na téhle stránce není čerstvá.',
    en: 'Cron has never checked in, so nothing on this page is current.',
  },
  'collector.stale': {
    cs: 'Poslední běh cronu byl před {minutes} min, limit je {limit} min. Čísla níž jsou z té doby, ne z teď.',
    en: 'The last cron run was {minutes} min ago, the limit is {limit} min. The numbers below are from then, not now.',
  },
  'collector.last_run': { cs: 'Poslední běh', en: 'Last run' },
  'collector.checked': {
    cs: '{n:zkontrolován|zkontrolovány|zkontrolováno} {n} {n:monitor|monitory|monitorů}',
    en: '{n} {n:monitor|monitors} checked',
  },
  'collector.hint_never': {
    cs: 'V plánovači hostingu nejspíš ještě není. Příkaz i adresu pro něj ukazuje Nastavení.',
    en: 'It is probably not in the hosting scheduler yet. Settings show the command and the address for it.',
  },
  'collector.to_cron': { cs: 'Příkaz pro cron', en: 'The cron command' },
  'collector.hint': {
    cs: 'Nejčastější příčina: cron úloha na hostingu se přestala spouštět, nebo běh spadl na chybě. Zkontrolujte plánovač a log cronu.',
    en: 'Most likely: the hosting cron job stopped firing, or a run died on an error. Check the scheduler and the cron log.',
  },
  'asset.tl_agent_connected': { cs: 'Agent se ozval', en: 'The agent reported in' },
  'asset.tl_agent_disconnected': { cs: 'Agent přestal hlásit', en: 'The agent stopped reporting' },
  'asset.tl_dns_lost': { cs: 'DNS nefunguje', en: 'DNS is not working' },
  'asset.tl_dns_recovered': { cs: 'DNS obnoveno', en: 'DNS recovered' },
  'asset.tl_latency_degraded': { cs: 'Trvale zhoršená odezva', en: 'Persistently degraded response' },
  'asset.tl_latency_recovered': { cs: 'Odezva zpět v normálu', en: 'Response back to normal' },
  'asset.tl_maintenance_ended': { cs: 'Údržba skončila', en: 'Maintenance ended' },
  'asset.tl_service_discovered': { cs: 'Objevena běžící služba', en: 'A running service was discovered' },
  'asset.tl_service_lost': { cs: 'Služba zmizela', en: 'A service disappeared' },
  'asset.tl_process_restarted': { cs: 'Proces byl restartován', en: 'A process was restarted' },
  'asset.tl_cert_renewed': { cs: 'Certifikát obnoven', en: 'Certificate renewed' },
  'asset.tl_scheme_upgraded': { cs: 'Přechod na HTTPS', en: 'Upgraded to HTTPS' },
  'asset.tl_wan_reconnected': { cs: 'WAN se znovu připojila', en: 'WAN reconnected' },
  'asset.tl_config_change': { cs: 'Změna konfigurace cíle', en: 'The target configuration changed' },
  // Router statuses of release 0.1.7 (contract X14). The last three are
  // timeline-only: no notification, no digest line, so this is the only
  // place the user ever reads them.
  'asset.tl_wan_link_degraded': { cs: 'Port WAN spojen pomaleji', en: 'WAN port linked at a lower rate' },
  'asset.tl_wan_link_restored': { cs: 'Port WAN opět na plné rychlosti', en: 'WAN port is back at full rate' },
  'asset.tl_conntrack_full': { cs: 'Tabulka spojení byla plná', en: 'The connection table was full' },
  'asset.tl_conntrack_normal': { cs: 'Tabulka spojení má zase místo', en: 'The connection table has room again' },
  'asset.tl_firewall_disabled': { cs: 'Pravidla firewallu nebyla načtená', en: 'Firewall rules were not loaded' },
  'asset.tl_firewall_restored': { cs: 'Pravidla firewallu jsou opět načtená', en: 'Firewall rules are loaded again' },
  'asset.tl_dns_resolver_failed': {
    cs: 'DNS resolver routeru neodpovídal',
    en: 'The router DNS resolver did not answer',
  },
  'asset.tl_dns_resolver_restored': {
    cs: 'DNS resolver routeru opět odpovídá',
    en: 'The router DNS resolver answers again',
  },
  'asset.tl_router_rebooted': { cs: 'Router se restartoval', en: 'The router rebooted' },
  'asset.tl_oom_kill': { cs: 'Došla paměť, systém ukončil proces', en: 'Out of memory: the system killed a process' },
  'asset.tl_server_rebooted': { cs: 'Server se restartoval', en: 'The server restarted' },
  'asset.tl_oom_kill_host': { cs: 'Hostiteli serveru došla paměť', en: 'The host of the server ran out of memory' },
  'asset.tl_ups_on_battery': { cs: 'Napájení z baterie', en: 'Running on battery' },
  'asset.tl_ups_power_back': { cs: 'Napájení ze sítě je zpět', en: 'Mains power is back' },
  'asset.tl_service_failed': { cs: 'Služba serveru spadla', en: 'A service of the server failed' },
  'asset.tl_service_restored': { cs: 'Služba serveru je v pořádku', en: 'A service of the server is fine again' },
  'asset.tl_unit_failed': { cs: 'Služba systemd selhala', en: 'A systemd unit failed' },
  'asset.tl_unit_restored': { cs: 'Služba systemd je v pořádku', en: 'A systemd unit is fine again' },
  'asset.tl_disk_smart_failed': { cs: 'Disk hlásí selhání SMART', en: 'A disk reports a SMART failure' },
  'asset.tl_disk_smart_ok': { cs: 'Disk už selhání nehlásí', en: 'A disk no longer reports a failure' },
  'asset.tl_disk_errors_growing': { cs: 'Na disku přibývají chyby', en: 'Errors are growing on a disk' },
  'asset.tl_disk_wear_high': { cs: 'Disk je opotřebený', en: 'A disk is worn' },
  'asset.tl_disk_emmc_eol': { cs: 'Paměť eMMC je na konci životnosti', en: 'The eMMC is at the end of its life' },
  'asset.tl_disk_temp_critical': { cs: 'Disk se přehřívá', en: 'A disk is overheating' },
  'asset.tl_disk_temp_normal': { cs: 'Disk zchladl', en: 'A disk has cooled down' },
  'asset.tl_disk_replaced': { cs: 'Disk byl vyměněn', en: 'A disk was replaced' },
  'asset.tl_fs_full': { cs: 'Oddíl je téměř plný', en: 'A partition is nearly full' },
  'asset.tl_fs_freed': { cs: 'Na oddílu je zase místo', en: 'A partition has room again' },
  'asset.tl_fs_readonly': { cs: 'Na oddíl nejde zapisovat', en: 'A partition cannot be written to' },
  'asset.tl_fs_writable': { cs: 'Na oddíl jde zase zapisovat', en: 'A partition can be written to again' },
  'asset.tl_public_ipv4_lost': { cs: 'Router přišel o veřejnou IPv4', en: 'Router lost its public IPv4' },
  'asset.tl_public_ipv4_restored': { cs: 'Router má opět veřejnou IPv4', en: 'Router has a public IPv4 again' },
  'asset.tl_wan_ipv6_lost': { cs: 'WAN přišla o veřejnou IPv6', en: 'WAN lost its public IPv6' },
  'asset.tl_wan_ipv6_restored': { cs: 'WAN má opět veřejnou IPv6', en: 'WAN has a public IPv6 again' },
  'asset.tl_ipv6_prefix_changed': { cs: 'Změnil se IPv6 prefix', en: 'IPv6 prefix changed' },
  'asset.tl_server_start': { cs: 'Příkaz k zapnutí serveru', en: 'Command to switch the server on' },
  'asset.tl_server_start_failed': { cs: 'Server se nezapnul', en: 'The server was not switched on' },
  'asset.tl_server_back': { cs: 'Server po zapnutí zase běží', en: 'The server runs again after the start' },
  'asset.tl_server_online': { cs: 'Dotaz na panel hostingu', en: 'Hosting panel asked' },
  'asset.tl_wan_restart': { cs: 'Pokyn k restartu WAN', en: 'WAN restart requested' },
  'asset.tl_wan_restart_failed': { cs: 'Router WAN nerestartoval', en: 'The router did not restart its WAN' },
  'asset.tl_wan_restart_gave_up': {
    cs: 'Monitoring už WAN nerestartuje',
    en: 'The monitoring no longer restarts the WAN',
  },
  'asset.tl_service_restart': { cs: 'Monitoring restartoval službu', en: 'The monitoring restarted a service' },
  'asset.tl_service_restart_failed': { cs: 'Restart služby se nepovedl', en: 'The restart of a service failed' },
  'asset.tl_service_restart_gave_up': {
    cs: 'Monitoring už službu nerestartuje',
    en: 'The monitoring no longer restarts the service',
  },
  'asset.more_metrics_hint': {
    cs: 'Tohle zařízení je hlásí každou minutu a historie se ukládá. Klikněte na kteroukoli pro graf, rozložení hodnot a souvislosti.',
    en: 'This device reports them every minute and the history is stored. Open any of them for its chart, distribution and correlations.',
  },
  'nav.incidents_badge': { cs: 'Otevřené incidenty: {count}', en: 'Open incidents: {count}' },
  'metric.gaps_unit': { cs: 'x', en: 'x' },
  'metric.hist_summary': {
    cs: 'Histogram: nejčastější pásmo {band} {unit} ({count}×).',
    en: 'Histogram: most frequent band {band} {unit} ({count}×).',
  },
  'metric.analysis': { cs: 'Rozbor', en: 'Analysis' },
  'metric.analysis_constant': {
    cs: 'Hodnota se za celé období nezměnila: denní rytmus, rozložení ani souvislosti s jinými metrikami z ní nic nevyčtou.',
    en: 'The value did not change all period: the daily rhythm, the distribution and the correlations cannot tell anything from it.',
  },
  'metric.analysis_few': {
    cs: 'Jen {n} různé hodnoty: denní rytmus, rozložení ani souvislosti k větě nahoře skoro nic nepřidají.',
    en: 'Only {n} different values: the daily rhythm, the distribution and the correlations add little to the sentence above.',
  },
  'metric.constant_few': { cs: 'Celé období jen {values}', en: 'The whole period only {values}' },
  'metric.constant_one': { cs: 'Celé období {value}', en: 'The whole period: {value}' },
  'metric.constant_range': { cs: 'Celé období mezi {min} a {max}', en: 'The whole period between {min} and {max}' },
  'metric.events_in_window': {
    cs: 'Svislé čáry v grafu jsou události ({count} v zobrazeném období), najetím se zobrazí která.',
    en: 'Vertical lines are events ({count} in the period shown). Hover to see which.',
  },
  'metric.forecast_clipped': { cs: 'plno za {days} {days:den|dny|dní} →', en: 'full in {days} {days:day|days} →' },
  'metric.gaps_one': { cs: '{n} přerušení', en: '{n} break' },
  'metric.gaps_other': { cs: '{n} přerušení', en: '{n} breaks' },
  'metric.heatmap_since': {
    cs: 'Měří se od {date}, dny před tím v mřížce nejsou.',
    en: 'Measured since {date}, the days before are left out of the grid.',
  },
  'metric.list_and': { cs: ' a ', en: ' and ' },
  'metric.related_all': { cs: 'Všechny metriky ({n})', en: 'All metrics ({n})' },
  'metric.samples_few': { cs: '{n} měření', en: '{n} samples' },
  'metric.samples_one': { cs: '{n} měření', en: '{n} sample' },
  'metric.samples_other': { cs: '{n} měření', en: '{n} samples' },
  'speed.history_title': { cs: 'Naměřená rychlost v čase', en: 'Measured speed over time' },
  'reports.not_measured': { cs: 'Bez měření', en: 'Not measured' },
  'reports.csv_budget_min': { cs: 'Rozpočet výpadku (min)', en: 'Downtime allowance (min)' },
  'reports.csv_measured_min': { cs: 'Změřeno (min)', en: 'Measured (min)' },
  'reports.kpi_compliant': { cs: 'Splňuje SLA', en: 'Meeting the SLA' },
  'reports.kpi_compliant_hint': { cs: 'monitorů v cíli', en: 'monitors on target' },
  'reports.kpi_unmeasured': { cs: '{n} bez měření', en: '{n} not measured' },
  'reports.load_failed': {
    cs: 'SLA výkaz za období {period} se nepodařilo sestavit ({error}). Čísla za toto období teď nejsou známá.',
    en: 'The SLA report for {period} could not be built ({error}). The figures for this period are unknown right now.',
  },
  'reports.no_monitors_hint': {
    cs: 'Výkaz se naplní, jakmile budou monitory a první kontroly.',
    en: 'The report fills in once there are monitors and their first checks.',
  },
  'net.lte_quality': { cs: 'Kvalita LTE signálu', en: 'LTE signal quality' },
  'net.wifi_noise': { cs: 'Šum na kanálu', en: 'Channel noise' },
  'net.busy_label': { cs: 'Vytížení kanálu', en: 'Channel airtime' },
  'help.ram_free_mb_what': { cs: 'Kolik paměti je skutečně volné.', en: 'How much memory is actually free.' },
  'help.ram_free_mb_how': {
    cs: 'Z /proc/meminfo, hodnota MemAvailable.',
    en: 'From /proc/meminfo, the MemAvailable value.',
  },
  'help.ram_free_mb_caveat': {
    cs: 'Je to druhá strana téže mince jako využití paměti: tady je lepší vyšší číslo.',
    en: 'The other side of the same coin as memory usage: here a higher number is the good one.',
  },
  'help.load1_what': {
    cs: 'Průměrný počet procesů čekajících na procesor za poslední minutu.',
    en: 'Average number of processes waiting for the processor over the last minute.',
  },
  'help.load1_how': { cs: 'První hodnota z /proc/loadavg.', en: 'The first value in /proc/loadavg.' },
  'help.load1_caveat': {
    cs: 'Porovnávejte s počtem jader: load 4 je na čtyřjádru plné vytížení, na jednojádru čtyřnásobné přetížení.',
    en: 'Read it against the core count: a load of 4 is full utilisation on four cores and fourfold overload on one.',
  },
  'help.load5_what': {
    cs: 'Zátěž procesoru průměrovaná přes pět minut.',
    en: 'Processor load averaged over five minutes.',
  },
  'help.load5_how': { cs: 'Druhá hodnota z /proc/loadavg.', en: 'The second value in /proc/loadavg.' },
  'help.load15_what': {
    cs: 'Zátěž procesoru průměrovaná přes patnáct minut.',
    en: 'Processor load averaged over fifteen minutes.',
  },
  'help.load15_how': { cs: 'Třetí hodnota z /proc/loadavg.', en: 'The third value in /proc/loadavg.' },
  'help.load15_caveat': {
    cs: 'Delší průměr ukazuje trend: když je vyšší než minutový, zátěž odeznívá.',
    en: 'The longer average shows the trend: higher than the one-minute figure means the load is receding.',
  },
  'help.iowait_what': {
    cs: 'Podíl času, kdy procesor čekal na disk.',
    en: 'The share of time the processor spent waiting for disk.',
  },
  'help.iowait_how': {
    cs: 'Sloupec iowait v /proc/stat, rozdíl mezi hlášeními.',
    en: 'The iowait column in /proc/stat, differenced between reports.',
  },
  'help.iowait_caveat': {
    cs: 'Vysoké čekání při nízkém využití CPU znamená, že úzké hrdlo je úložiště, ne procesor.',
    en: 'High waiting with low CPU usage means the bottleneck is storage, not the processor.',
  },
  'help.cpu_steal_what': {
    cs: 'Čas, který hypervizor odebral tomuto virtuálnímu stroji.',
    en: 'Time the hypervisor took away from this virtual machine.',
  },
  'help.cpu_steal_how': { cs: 'Sloupec steal v /proc/stat.', en: 'The steal column in /proc/stat.' },
  'help.cpu_steal_caveat': {
    cs: 'Trvale nenulová hodnota znamená přetížený hostitel u poskytovatele - na vaší straně se s tím nedá nic dělat.',
    en: 'A persistently non-zero value means an overloaded host at the provider, nothing on your side fixes it.',
  },
  'help.inode_usage_what': {
    cs: 'Zaplnění tabulky inodů, tedy počtu souborů.',
    en: 'How full the inode table is, that is the file count.',
  },
  'help.inode_usage_how': {
    cs: 'df -i na stejném oddílu jako zaplnění disku.',
    en: 'df -i on the same partition as the disk usage.',
  },
  'help.inode_usage_caveat': {
    cs: 'Dojít mohou dřív než místo - typicky u milionů malých souborů, třeba cache nebo relací.',
    en: 'They can run out before space does, typically with millions of small files such as caches or sessions.',
  },
  'help.net_what': { cs: 'Provoz na WAN rozhraní.', en: 'Traffic on the WAN interface.' },
  'help.net_how': {
    cs: 'Přírůstek bajtů rozhraní mezi hlášeními, přepočtený na KB/s.',
    en: 'The interface byte counters differenced between reports, converted to KB/s.',
  },
  'help.net_caveat': {
    cs: 'Jen WAN. Provoz na LAN a mezi rozhraními se sem nepočítá.',
    en: 'WAN only. Traffic on the LAN and between interfaces is not included.',
  },
  'help.net_lte_what': { cs: 'Provoz na LTE záložním rozhraní.', en: 'Traffic on the LTE backup interface.' },
  'help.net_lte_how': {
    cs: 'Stejný výpočet jako u WAN, jen na LTE zařízení.',
    en: 'The same calculation as WAN, on the LTE device.',
  },
  'help.net_lte_caveat': {
    cs: 'Nenulová hodnota mimo výpadek znamená, že něco teče přes zálohu - obvykle placená data.',
    en: 'A non-zero value outside an outage means something is flowing over the backup, usually metered data.',
  },
  'help.net_ipv4_what': {
    cs: 'Provoz protokolem IPv4 přes všechna rozhraní.',
    en: 'IPv4 traffic across all interfaces.',
  },
  'help.netstat_how': {
    cs: 'Z /proc/net/netstat, rozdíl mezi hlášeními.',
    en: 'From /proc/net/netstat, differenced between reports.',
  },
  'help.net_ipv4_caveat': {
    cs: 'Počítá i LAN, takže je to jiné číslo než provoz na WAN - nesčítejte je.',
    en: 'It counts the LAN too, so it is a different number from WAN traffic. Do not add them together.',
  },
  'help.net_ipv6_what': {
    cs: 'Provoz protokolem IPv6 přes všechna rozhraní.',
    en: 'IPv6 traffic across all interfaces.',
  },
  'help.net_ipv6_caveat': {
    cs: 'Nula znamená, že IPv6 neteče - buď není nasazené, nebo nefunguje.',
    en: 'Zero means no IPv6 is flowing: either it is not deployed, or it is broken.',
  },
  'help.net_errors_what': { cs: 'Chyby na síťových rozhraních.', en: 'Errors on the network interfaces.' },
  'help.net_errors_how': {
    cs: 'Součet chybových počítadel rozhraní, rozdíl mezi hlášeními.',
    en: 'The sum of the error counters of the interfaces, differenced between reports.',
  },
  'help.net_errors_caveat': {
    cs: 'Rostoucí počet ukazuje na vadný kabel, port nebo rušení, ne na zahlcení.',
    en: 'A rising count points at a faulty cable, port or interference rather than congestion.',
  },
  'help.zombie_count_what': { cs: 'Počet zombie procesů.', en: 'Number of zombie processes.' },
  'help.zombie_count_how': { cs: 'Procesy ve stavu Z v /proc.', en: 'Processes in state Z under /proc.' },
  'help.zombie_count_caveat': {
    cs: 'Zombie samy nic nespotřebují, ale jejich přibývání znamená, že rodičovský proces nesklízí potomky.',
    en: 'Zombies consume nothing themselves, but a growing count means a parent process is not reaping its children.',
  },
  'help.fork_rate_what': {
    cs: 'Kolik nových procesů systém spustil od minulého hlášení agenta.',
    en: 'How many new processes the system started since the agent last reported.',
  },
  'help.fork_rate_how': {
    cs: 'Hodnota processes v /proc/stat, rozdíl mezi hlášeními.',
    en: 'The processes value in /proc/stat, differenced between reports.',
  },
  'help.fork_rate_caveat': {
    cs: 'Náhlý skok často znamená smyčku ve skriptu nebo restartující se službu.',
    en: 'A sudden jump often means a loop in a script or a service restarting over and over.',
  },
  'help.wifi_band_clients_what': {
    cs: 'Počet zařízení připojených k rádiím v tomto pásmu.',
    en: 'Number of devices connected to the radios in this band.',
  },
  'help.wifi_band_clients_how': {
    cs: 'Klienti rádií daného pásma podle iwinfo, server je sčítá z každého hlášení routeru.',
    en: "Clients of this band's radios according to iwinfo, the server adds them up from every router report.",
  },
  'help.wifi_6e_capable_what': {
    cs: 'Kolik klientů v tomto pásmu uvádí podporu 6 GHz, tedy Wi-Fi 6E.',
    en: 'How many clients in this band list support for 6 GHz, which is Wi-Fi 6E.',
  },
  'help.wifi_6e_capable_how': {
    cs: 'Seznam provozních tříd, který klient pošle při připojení (hostapd_cli all_sta). Třídy 131 až 137 jsou 6 GHz.',
    en: 'The list of operating classes a client sends when it connects (hostapd_cli all_sta). Classes 131 to 137 are 6 GHz.',
  },
  'help.wifi_6e_capable_caveat': {
    cs: 'Ne každé zařízení Wi-Fi 6 seznam posílá. U kolika klientů je podpora známá, ukazuje graf se známou podporou pásem. Zbytek je neznámý, ne bez podpory. Starší zařízení (Wi-Fi 4 a 5) se od agenta 0.1.7 počítají jako známá bez podpory.',
    en: 'Not every Wi-Fi 6 device sends the list. The chart of clients with known band support shows for how many it is known. The rest are unknown, not unsupported. From agent 0.1.7 older devices (Wi-Fi 4 and 5) count as known without support.',
  },
  'help.wifi_6e_known_what': {
    cs: 'U kolika klientů v tomto pásmu je podpora pásem známá.',
    en: 'For how many clients in this band band support is known.',
  },
  'help.wifi_6e_known_how': {
    cs: 'Klienti, u kterých router ví, zda 6 GHz umí: zařízení Wi-Fi 6 a 7, která při připojení poslala seznam provozních tříd, a na síti Wi-Fi 6 také starší zařízení (Wi-Fi 4 a 5), která 6 GHz umět nemohou. Takto se počítá od agenta 0.1.7. Starší agent počítal jen zařízení, která seznam poslala, takže řada může při aktualizaci agenta skokově vzrůst. Úplný údaj potřebuje balíček hostapd-utils.',
    en: 'Clients for which the router knows whether they can use 6 GHz: Wi-Fi 6 and 7 devices that sent their list of operating classes when connecting, and on a Wi-Fi 6 network also older devices (Wi-Fi 4 and 5), which cannot support 6 GHz. Counted this way from agent 0.1.7. An older agent counted only the devices that sent the list, so the series may jump when the agent is updated. The full figure needs the hostapd-utils package.',
  },
  'help.wifi_noise_band_what': {
    cs: 'Šum na kanálu rádií v tomto pásmu, při více rádiích ten nejhorší.',
    en: "Noise on the channel of this band's radios, with several radios the worst.",
  },
  'help.wifi_noise_band_how': {
    cs: 'iwinfo <rádio> info (Noise), hodnota z ovladače karty.',
    en: 'iwinfo <radio> info (Noise), as reported by the driver.',
  },
  'help.wifi_busy_band_what': {
    cs: 'Jak velkou část času byl kanál obsazený (kýmkoli, i sousedy).',
    en: 'Share of time the channel was busy (anyone, neighbours too).',
  },
  'help.wifi_busy_band_how': {
    cs: 'iw dev <rádio> survey dump: přírůstek busy/active času mezi dvěma hlášeními.',
    en: 'iw dev <radio> survey dump: growth of busy/active time between two reports.',
  },
  'help.wifi_busy_band_caveat': {
    cs: 'Některé ovladače čas nepočítají, pak zůstane prázdné.',
    en: 'Some drivers do not count the time, then it stays empty.',
  },
  'help.wifi_busy_other_what': {
    cs: 'Část vytížení, která nepatří vaší síti: obsazený čas bez vlastního vysílání a příjmu.',
    en: "The part of the airtime that is not your network's: busy time minus own transmit and receive.",
  },
  'help.wifi_busy_other_how': {
    cs: 'iw dev <rádio> survey dump: přírůstek času busy bez vlastního vysílání (transmit) a bez příjmu vlastní sítě (BSS receive), dělený přírůstkem času active mezi dvěma hlášeními.',
    en: 'iw dev <radio> survey dump: growth of the busy time minus own transmit and minus BSS receive, divided by the growth of the active time between two reports.',
  },
  'help.wifi_weak_clients_what': {
    cs: 'Kolik klientů slyší router na −75 dBm a slaběji.',
    en: 'How many clients the router hears at −75 dBm or weaker.',
  },
  'help.wifi_weak_clients_how': {
    cs: 'iwinfo <rádio> assoclist: klienti se signálem −75 dBm a slabším, sečtení přes všechna rádia. Klient s neznámým signálem se nepočítá.',
    en: 'iwinfo <radio> assoclist: clients with a signal of −75 dBm or weaker, summed over all radios. A client with an unknown signal is not counted.',
  },
  'help.wifi_wpa2_clients_what': {
    cs: 'Kolik klientů se přihlásilo přes WPA2 (PSK).',
    en: 'How many clients signed in with WPA2 (PSK).',
  },
  'help.wifi_wpa2_clients_how': {
    cs: 'hostapd_cli all_sta: klienti, jejichž AKMSuiteSelector je WPA2 (PSK). Potřebuje balíček hostapd-utils, bez něj zůstane prázdné.',
    en: 'hostapd_cli all_sta: clients whose AKMSuiteSelector is WPA2 (PSK). Needs the hostapd-utils package, without it the value stays empty.',
  },
  'help.wifi_6e_unserved_what': {
    cs: 'Podíl času, kdy byli připojeni aspoň dva klienti s podporou 6 GHz a router na 6 GHz nevysílal.',
    en: 'Share of time with at least two 6 GHz-capable clients connected while the router had no 6 GHz radio.',
  },
  'help.wifi_6e_unserved_how': {
    cs: 'Server ji počítá z každého hlášení: žádné rádio nevysílá na 6 GHz a aspoň dva připojení klienti uvádějí provozní třídu 6 GHz (131–137). Když to nejde rozhodnout, protože část klientů podporu neuvedla, hlášení se nezapočítá.',
    en: 'The server computes it from every report: no radio is on 6 GHz and at least two connected clients list a 6 GHz operating class (131–137). When that cannot be decided because some clients did not state their support, the report is not counted.',
  },
  'help.wifi_5g_capable_what': {
    cs: 'Kolik klientů na 2,4 GHz uvádí podporu 5 GHz.',
    en: 'How many 2.4 GHz clients list 5 GHz support.',
  },
  'help.wifi_5g_capable_how': {
    cs: 'hostapd_cli all_sta: klienti na 2,4 GHz, kteří v seznamu provozních tříd (supp_op_classes) uvádějí třídu pásma 5 GHz (115–130). Potřebuje balíček hostapd-utils.',
    en: 'hostapd_cli all_sta: 2.4 GHz clients whose list of operating classes (supp_op_classes) contains a 5 GHz class (115–130). Needs the hostapd-utils package.',
  },
  'help.step_caveat': {
    cs: 'Po restartu routeru nebo změně portu se přírůstek nepočítá, takže jde o dolní odhad. V delším období graf ukazuje součet, ne průměr.',
    en: 'After a router restart or a change of the port the growth is not counted, so this is a lower bound. Over a longer period the chart shows the sum, not the average.',
  },
  'help.cpu_core_max_what': {
    cs: 'Vytížení nejvytíženějšího jádra procesoru za poslední minutu.',
    en: 'Load of the busiest CPU core over the last minute.',
  },
  'help.cpu_core_max_how': {
    cs: 'Z /proc/stat, řádky cpu0, cpu1, …: rozdíl čítačů mezi dvěma hlášeními pro každé jádro zvlášť, ukazuje se to nejvytíženější.',
    en: 'From /proc/stat, the cpu0, cpu1, … lines: the counter difference between two reports for each core separately, the busiest one is shown.',
  },
  'help.cpu_core_max_caveat': {
    cs: 'Průměr přes všechna jádra může být poloviční, protože přeposílání paketů často zatíží jediné jádro. Po startu routeru zůstane prázdné.',
    en: 'The all-core average can be half of this, because packet forwarding often loads a single core. It stays empty right after the router starts.',
  },
  'help.cpu_core_max_softirq_what': {
    cs: 'Jakou část času strávilo nejvytíženější jádro zpracováním paketů a přerušení (irq + softirq).',
    en: 'Share of time the busiest core spent processing packets and interrupts (irq + softirq).',
  },
  'help.cpu_core_max_softirq_how': {
    cs: 'Z /proc/stat: přírůstek sloupců irq a softirq téhož jádra, dělený přírůstkem všech sloupců.',
    en: "From /proc/stat: growth of that core's irq and softirq columns divided by the growth of all columns.",
  },
  'help.cpu_core_max_softirq_caveat': {
    cs: 'Část síťové práce (vlákna NAPI, ovladač Wi-Fi) jádro účtuje jako system, ne softirq, takže skutečný podíl sítě může být vyšší.',
    en: 'The kernel books part of the network work (NAPI threads, the Wi-Fi driver) as system, not softirq, so the real network share can be higher.',
  },
  'help.wan_rx_mbps_what': {
    cs: 'Rychlost stahování na rozhraní WAN, průměr za minutu.',
    en: 'Download rate on the WAN interface, averaged over the minute.',
  },
  'help.wan_tx_mbps_what': {
    cs: 'Rychlost odesílání na rozhraní WAN, průměr za minutu.',
    en: 'Upload rate on the WAN interface, averaged over the minute.',
  },
  'help.wan_rate_how': {
    cs: 'Přírůstek počítadel rx_bytes a tx_bytes rozhraní WAN mezi dvěma hlášeními, dělený časem podle uptime routeru.',
    en: "Growth of the WAN interface's rx_bytes and tx_bytes counters between two reports, divided by the time from the router's uptime.",
  },
  'help.wan_rate_caveat': {
    cs: 'Minutový průměr, krátká špička se v něm rozpustí. Po startu routeru nebo změně rozhraní WAN zůstane prázdné.',
    en: 'A one-minute average, so a short burst is diluted. It stays empty after a router restart or a change of the WAN interface.',
  },
  'help.wan_errors_what': {
    cs: 'Nové chyby příjmu a odesílání na fyzickém portu WAN od předchozího hlášení.',
    en: 'New receive and transmit errors on the physical WAN port since the previous report.',
  },
  'help.wan_errors_how': {
    cs: 'Počítadla rx_errors a tx_errors portu WAN v /sys/class/net, server ukládá přírůstek mezi dvěma hlášeními.',
    en: "The WAN port's rx_errors and tx_errors counters in /sys/class/net, the server stores the growth between two reports.",
  },
  'help.wan_errors_caveat': {
    cs: 'Na některých ovladačích (mvneta na Turris Omnii) se sem počítají i rámce, které router nestihl převzít, nejen poškozené rámce z linky. Většinu příčin rozliší řady chyb CRC, přetečení přijímací fronty FIFO, nedoplněných bufferů a příliš dlouhých rámců. Některé příčiny vlastní počítadlo nemají.',
    en: 'On some drivers (mvneta on the Turris Omnia) this also counts frames the router could not take in time, not only damaged frames from the line. The CRC error, receive FIFO overrun, failed buffer refill and oversize frame series show most of it. Some causes have no counter of their own.',
  },
  'help.wan_drops_what': {
    cs: 'Nově zahozené pakety na portu WAN od předchozího hlášení (včetně neznámých protokolů).',
    en: 'Packets newly dropped on the WAN port since the previous report (includes unhandled protocols).',
  },
  'help.wan_drops_how': {
    cs: 'Počítadla rx_dropped a tx_dropped portu WAN v /sys/class/net, server ukládá přírůstek mezi dvěma hlášeními.',
    en: "The WAN port's rx_dropped and tx_dropped counters in /sys/class/net, the server stores the growth between two reports.",
  },
  'help.wan_drops_caveat': {
    cs: 'Většinou jde o neškodné rámce, které router nezpracovává (LLDP, cizí VLAN, PPPoE discovery), ne o přetížení. Se zapnutým packet steeringem se sem počítá i přeplněná fronta procesoru. Žádné doporučení z této hodnoty nevychází.',
    en: 'Mostly harmless frames the router does not handle (LLDP, foreign VLANs, PPPoE discovery), not overload. With packet steering on, a full CPU backlog is counted here too. No recommendation is based on this value.',
  },
  'help.wan_ring_drops_what': {
    cs: 'Rámce, které port WAN zahodil: filtr adres nebo nedostatek místa (rx_discard) a plná přijímací fronta FIFO (rx_overrun).',
    en: 'Frames the WAN port discarded: address filtering or lack of room (rx_discard) and a full receive FIFO (rx_overrun).',
  },
  'help.wan_ring_drops_how': {
    cs: 'ethtool -S <port WAN>, čte se jednou za hodinu. Server ukládá přírůstek mezi dvěma čteními. Potřebuje balíček ethtool, bez něj zůstane prázdné.',
    en: 'ethtool -S <WAN port>, read once an hour. The server stores the growth between two readings. Needs the ethtool package, without it the value stays empty.',
  },
  'help.conntrack_drops_what': {
    cs: 'Pakety nově zahozené sledováním spojení od předchozího hlášení.',
    en: 'Packets newly dropped by connection tracking since the previous report.',
  },
  'help.conntrack_drops_how': {
    cs: 'Sloupec drop v /proc/net/stat/nf_conntrack, součet přes jádra. Server ukládá přírůstek mezi dvěma hlášeními.',
    en: 'The drop column of /proc/net/stat/nf_conntrack, summed over the cores. The server stores the growth between two reports.',
  },
  'help.conntrack_drops_caveat': {
    cs: 'O odmítnutá spojení jde jen tehdy, když je zároveň plná tabulka spojení (Conntrack tabulka na 90 % a výš).',
    en: 'These are refused connections only when the connection table is full at the same time (the conntrack table at 90 % or more).',
  },
  'help.wan_link_flaps_what': {
    cs: 'Kolikrát od předchozího hlášení spadla linka na fyzickém portu WAN.',
    en: 'How many times the link on the physical WAN port went down since the previous report.',
  },
  'help.wan_link_flaps_how': {
    cs: 'Počítadlo carrier_down_count portu WAN v /sys/class/net, server ukládá přírůstek mezi dvěma hlášeními.',
    en: "The WAN port's carrier_down_count counter in /sys/class/net, the server stores the growth between two reports.",
  },
  'help.wan_port_counter_how': {
    cs: 'ethtool -S <port WAN>, čte se jednou za hodinu. Server ukládá přírůstek mezi dvěma čteními. Starší agent ho neposílá, pak zůstane prázdné.',
    en: 'ethtool -S <WAN port>, read once an hour. The server stores the growth between two readings. An older agent does not send it, the value then stays empty.',
  },
  'help.wan_line_counter_caveat': {
    cs: 'Rostoucí počet ukazuje na linku: kabel nebo optiku, modul SFP nebo zařízení poskytovatele. S metalickým modulem SFP vidí port spoj s modulem a z kabelu jen to, co modul propustí.',
    en: "A growing count points at the line: the cable or fibre, the SFP module or the provider's device. With a copper SFP module the port sees the link to the module and only what the module passes on from the cable.",
  },
  'help.wan_crc_errors_what': {
    cs: 'Nové rámce s chybným kontrolním součtem (CRC), které port WAN přijal z linky (počítadlo bad_crc_event).',
    en: 'New frames with a bad checksum (CRC) that the WAN port received from the line (the bad_crc_event counter).',
  },
  'help.wan_mac_rx_errors_what': {
    cs: 'Nové chyby příjmu, které MAC portu WAN zaznamenala na lince (počítadlo mac_receive_error).',
    en: "New receive errors the WAN port's MAC saw on the line (the mac_receive_error counter).",
  },
  'help.wan_rx_overrun_what': {
    cs: 'Rámce, které port WAN ztratil, protože byla plná jeho přijímací fronta FIFO (počítadlo rx_overrun).',
    en: 'Frames the WAN port lost because its receive FIFO was full (the rx_overrun counter).',
  },
  'help.wan_rx_overrun_caveat': {
    cs: 'Router nestíhal příjem, například při testu rychlosti nebo velkém stahování. Nejde o závadu linky.',
    en: 'The router could not keep up with reception, for example during a speed test or a large download. It is not a line fault.',
  },
  'help.wan_rx_discard_what': {
    cs: 'Rámce, které port WAN zahodil kvůli filtru adres (rámce pro jiné zařízení) nebo kvůli nedostatku místa (počítadlo rx_discard).',
    en: 'Frames the WAN port discarded, by its address filter (frames for another device) or for lack of room (the rx_discard counter).',
  },
  'help.wan_rx_discard_caveat': {
    cs: 'Samo o sobě neodliší neškodný filtr od přetížení. Roste-li i na nečinné lince, jde o filtr.',
    en: 'On its own it cannot tell harmless filtering from overload. If it also grows while the line is idle, it is filtering.',
  },
  'help.wan_refill_errors_what': {
    cs: 'Kolikrát ovladač portu WAN nestihl doplnit přijímací buffer (počítadlo refill_errors).',
    en: "How many times the WAN port's driver could not refill a receive buffer (the refill_errors counter).",
  },
  'help.wan_refill_errors_caveat': {
    cs: 'Ukazuje na zátěž nebo paměť routeru, ne na linku. Na některých ovladačích (mvneta na Turris Omnii) se tyto události počítají i do chyb na portu WAN.',
    en: "Points at the router's load or memory, not at the line. On some drivers (mvneta on the Turris Omnia) these events are also counted in the WAN port errors.",
  },
  'help.wan_oversize_what': {
    cs: 'Rámce delší, než port WAN přijímá (počítadlo oversize_received).',
    en: 'Frames longer than the WAN port accepts (the oversize_received counter).',
  },
  'help.wan_oversize_caveat': {
    cs: 'Ukazuje na nesoulad MTU mezi portem a stranou poskytovatele, ne na závadu hardwaru.',
    en: "Points at an MTU mismatch between the port and the provider's side, not at a hardware fault.",
  },
  'help.agent_run_ms_what': {
    cs: 'Jak dlouho agentovi trvalo jedno měření, od startu po sestavení hlášení.',
    en: 'How long one run of the agent took, from its start until the report was assembled.',
  },
  'help.agent_run_ms_how': {
    cs: 'Čas od začátku běhu po sestavení hlášení, v milisekundách.',
    en: 'The time from the start of the run to the assembly of the report, in milliseconds.',
  },
  'help.agent_run_ms_caveat': {
    cs: 'Odeslání hlášení se nepočítá. Běh delší než interval mezi hlášeními některá vynechá.',
    en: 'Sending the report is not included. A run longer than the interval between reports skips some of them.',
  },
  // Terse and without a caveat on purpose: this dictionary is on the critical
  // path, which agent 0.1.9 found at 799 of its 800 kB.
  'help.agent_prev_cpu_ms_what': {
    cs: 'CPU čas předchozího běhu agenta i se vším, co spustil.',
    en: "CPU time of the agent's previous run and all it started.",
  },
  'help.agent_prev_cpu_ms_how': {
    cs: 'Počítá ho systém. Na Windows jde jen o samotný skript.',
    en: 'Counted by the system. On Windows it covers the script alone.',
  },
  'help.clock_skew_s_what': {
    cs: 'O kolik sekund se hodiny zařízení liší od hodin monitoringu, bez ohledu na směr.',
    en: "By how many seconds the device's clock differs from the monitoring's, whichever way.",
  },
  'help.clock_skew_s_how': {
    cs: 'Server odečte čas uvedený v hlášení od času, kdy hlášení přijal, a uloží absolutní hodnotu.',
    en: 'The server subtracts the time in the report from the time it received the report and stores the absolute value.',
  },
  'help.clock_skew_s_caveat': {
    cs: 'Zhruba 2 sekundy připadají na přenos hlášení. Při rozdílu nad 30 sekund agent odmítá vzdálené akce.',
    en: "About 2 seconds are the report's travel time. Beyond 30 seconds the agent refuses remote actions.",
  },
  'help.wifi_clients_what': { cs: 'Počet zařízení připojených k Wi-Fi.', en: 'Number of devices connected to Wi-Fi.' },
  'help.wifi_clients_how': {
    cs: 'Součet klientů všech rádií podle iwinfo.',
    en: 'The sum of clients across all radios, from iwinfo.',
  },
  'help.conntrack_count_what': { cs: 'Počet sledovaných spojení.', en: 'Number of tracked connections.' },
  'help.conntrack_count_how': { cs: 'Z nf_conntrack_count.', en: 'From nf_conntrack_count.' },
  'help.conntrack_count_caveat': {
    cs: 'Absolutní číslo. Jak blízko je stropu, říká metrika Conntrack tabulka.',
    en: 'An absolute number. How close it is to the ceiling is what the conntrack table metric says.',
  },
  'help.dhcp_leases_count_what': {
    cs: 'Kolik zařízení má právě zapůjčenou adresu.',
    en: 'How many devices currently hold a lease.',
  },
  'help.dhcp_leases_count_how': {
    cs: 'Počet záznamů v souboru zápůjček dnsmasq.',
    en: 'The number of records in the dnsmasq lease file.',
  },
  'help.lte_rssi_what': {
    cs: 'Celková síla přijímaného signálu včetně rušení.',
    en: 'Total received signal strength, interference included.',
  },
  'help.lte_rssi_how': { cs: 'Z modemu přes ModemManager nebo uqmi.', en: 'From the modem via ModemManager or uqmi.' },
  'help.lte_rssi_caveat': {
    cs: 'Na LTE je vypovídající spíš RSRP: RSSI sčítá i cizí signály na stejné frekvenci.',
    en: 'On LTE, RSRP says more: RSSI also sums up foreign signals on the same frequency.',
  },
  'help.lte_uptime_what': {
    cs: 'Jak dlouho stojí současné LTE spojení.',
    en: 'How long the current LTE connection has stood.',
  },
  'help.lte_uptime_how': { cs: 'Doba běhu rozhraní podle netifd.', en: 'Interface uptime as reported by netifd.' },
  'help.lte_uptime_caveat': {
    cs: 'Krátká doba po nedávném výpadku znamená, že se spojení právě obnovilo.',
    en: 'A short time after a recent outage means the connection has just been re-established.',
  },
  'help.ts_clients_what': {
    cs: 'Počet uživatelů na TeamSpeak serveru.',
    en: 'Number of users on the TeamSpeak server.',
  },
  'help.ts_clients_how': {
    cs: 'Dotaz ServerQuery na běžící server.',
    en: 'A ServerQuery request to the running server.',
  },
  'help.mc_players_what': { cs: 'Počet hráčů na Minecraft serveru.', en: 'Number of players on the Minecraft server.' },
  'help.mc_players_how': { cs: 'Ze status odpovědi serveru.', en: 'From the server status response.' },
  'help.discord_presence_what': {
    cs: 'Kolik lidí je online na Discord serveru.',
    en: 'How many people are online on the Discord server.',
  },
  'help.discord_presence_how': { cs: 'Z widget API Discordu.', en: 'From the Discord widget API.' },
  'help.tailscale_peers_what': {
    cs: 'Počet protějšků v síti Tailscale.',
    en: 'Number of peers in the Tailscale network.',
  },
  'help.tailscale_peers_how': { cs: 'Z tailscale status.', en: 'From tailscale status.' },
  'help.source_agent': {
    cs: 'Agent na zařízení, při každém hlášení (obvykle jednou za minutu).',
    en: 'The agent on the device, with every report (usually once a minute).',
  },
  'help.source_server': {
    cs: 'Kontrola ze serveru monitoringu, při každém běhu cronu.',
    en: 'A check from the monitoring server, on every cron run.',
  },
  'help.response_time_what': {
    cs: 'Doba, za kterou služba odpověděla na kontrolu.',
    en: 'How long the service took to answer the check.',
  },
  'help.response_time_how': {
    cs: 'Změří se celý požadavek - navázání spojení, TLS i odpověď.',
    en: 'The whole request is timed: connection, TLS and the response.',
  },
  'help.response_time_caveat': {
    cs: 'Měří se z jednoho místa, takže vysoká hodnota může znamenat i problém na cestě, ne u služby.',
    en: 'Measured from one place, so a high value can also mean trouble on the way rather than at the service.',
  },
  'help.cpu_what': {
    cs: 'Podíl času, kdy procesor nebyl nečinný.',
    en: 'The share of time the processor was not idle.',
  },
  'help.cpu_how': {
    cs: 'Rozdíl hodnot v /proc/stat mezi dvěma hlášeními.',
    en: 'The difference in /proc/stat between two reports.',
  },
  'help.cpu_caveat': {
    cs: 'Krátká špička mezi dvěma hlášeními se do průměru nemusí promítnout.',
    en: 'A short spike between two reports may not show up in the average.',
  },
  'help.ram_what': { cs: 'Obsazená paměť v procentech.', en: 'Memory in use, as a percentage.' },
  'help.ram_how': {
    cs: 'Z /proc/meminfo: (MemTotal - MemAvailable) / MemTotal.',
    en: 'From /proc/meminfo: (MemTotal - MemAvailable) / MemTotal.',
  },
  'help.ram_caveat': {
    cs: 'Počítá se z MemAvailable, takže cache se nezapočítává jako obsazená.',
    en: 'It is computed from MemAvailable, so cache does not count as used.',
  },
  'help.swap_what': { cs: 'Kolik odkládacího prostoru je použito.', en: 'How much swap space is in use.' },
  'help.swap_how': {
    cs: 'Z /proc/meminfo: (SwapTotal - SwapFree) / SwapTotal.',
    en: 'From /proc/meminfo: (SwapTotal - SwapFree) / SwapTotal.',
  },
  'help.swap_caveat': {
    cs: 'Router bez swapu hlásí prázdnou hodnotu, ne nulu - to jsou dvě různé věci.',
    en: 'A router without swap reports an empty value, not a zero. Those are two different things.',
  },
  'help.hdd_what': { cs: 'Zaplnění hlavního úložiště.', en: 'How full the main storage is.' },
  'help.hdd_how': {
    cs: 'df na /overlay (běžný OpenWrt) nebo na / (Turris a systémy s zapisovatelným rootem).',
    en: 'df on /overlay (ordinary OpenWrt) or on / (Turris and systems with a writable root).',
  },
  'help.hdd_caveat': {
    cs: 'Je to jen jeden oddíl. Připojené disky najdete v přehledu úložiště níže.',
    en: 'It is one partition only. Attached disks are in the storage panel below.',
  },
  'help.disk_io_read_what': { cs: 'Rychlost čtení z disků.', en: 'Read throughput of the disks.' },
  'help.disk_io_read_how': {
    cs: 'Přírůstek přečtených sektorů v /proc/diskstats mezi hlášeními, přepočtený na kB/s.',
    en: 'The increase of sectors read in /proc/diskstats between reports, converted to kB/s.',
  },
  'help.disk_io_write_what': { cs: 'Rychlost zápisu na disky.', en: 'Write throughput of the disks.' },
  'help.disk_io_write_how': {
    cs: 'Přírůstek zapsaných sektorů v /proc/diskstats mezi hlášeními, přepočtený na kB/s.',
    en: 'The increase of sectors written in /proc/diskstats between reports, converted to kB/s.',
  },
  'help.disk_io_write_caveat': {
    cs: 'U routerů s flash pamětí je trvale vysoký zápis důvod ke kontrole - flash má omezený počet přepisů.',
    en: 'On a router with flash storage, sustained writing is worth investigating: flash takes a limited number of rewrites.',
  },
  'help.wan_latency_ms_what': {
    cs: 'Odezva směrem do internetu měřená z routeru.',
    en: 'Latency towards the internet, measured from the router.',
  },
  'help.wan_latency_ms_how': {
    cs: 'Ping přes WAN na bránu poskytovatele, a když brána na ping neodpovídá, na 1.1.1.1.',
    en: "A ping over the WAN to the provider's gateway, or to 1.1.1.1 when the gateway does not answer pings.",
  },
  'help.wan_latency_ms_caveat': {
    cs: 'Měří se z routeru, takže vylučuje vaši domácí síť - je to jiná hodnota než odezva služby z internetu.',
    en: 'Measured from the router, so it excludes your home network. A different figure from the service latency measured over the internet.',
  },
  'help.dns_latency_ms_what': {
    cs: 'Jak dlouho trvá přeložit doménové jméno.',
    en: 'How long it takes to resolve a domain name.',
  },
  'help.dns_latency_ms_how': {
    cs: 'Router a agent.sh pošlou skutečný dotaz přes nslookup a změří čas. Agent v Pythonu a agent pro Windows se ptají systémového resolveru, který může odpovědět ze své mezipaměti.',
    en: 'The router and agent.sh send a real query with nslookup and time it. The Python and Windows agents ask the system resolver, which may answer from its cache.',
  },
  'help.dns_latency_ms_caveat': {
    cs: 'Na routeru a v agent.sh je potřeba nslookup. Kde chybí, hodnota zůstává prázdná. Čas z mezipaměti systému bývá kratší, takže hodnoty různých agentů nejsou přímo srovnatelné.',
    en: 'The router and agent.sh need nslookup. Where it is missing, the value stays empty. A time from the system cache tends to be shorter, so the figures of different agents are not directly comparable.',
  },
  'help.tcp_retrans_what': {
    cs: 'Kolik TCP segmentů se muselo poslat znovu.',
    en: 'How many TCP segments had to be sent again.',
  },
  'help.tcp_retrans_how': {
    cs: 'Sloupec RetransSegs v /proc/net/snmp, rozdíl mezi hlášeními.',
    en: 'The RetransSegs column in /proc/net/snmp, differenced between reports.',
  },
  'help.tcp_retrans_caveat': {
    cs: 'Roste dřív, než si někdo stěžuje na pomalé připojení - je to dobrý včasný signál.',
    en: 'It rises before anyone complains about a slow connection, which makes it a good early signal.',
  },
  'help.conntrack_what': {
    cs: 'Jak zaplněná je tabulka sledovaných spojení.',
    en: 'How full the connection tracking table is.',
  },
  'help.conntrack_how': {
    cs: 'Podíl nf_conntrack_count a nf_conntrack_max.',
    en: 'nf_conntrack_count over nf_conntrack_max.',
  },
  'help.conntrack_caveat': {
    cs: 'Při 100 % router odmítá nová spojení, i když má volný procesor i paměť.',
    en: 'At 100 % the router refuses new connections even with a free processor and free memory.',
  },
  'help.temperature_c_what': { cs: 'Teplota procesoru nebo desky.', en: 'Processor or board temperature.' },
  'help.temperature_c_how': {
    cs: 'Z thermal zón jádra (/sys/class/thermal).',
    en: 'From the kernel thermal zones (/sys/class/thermal).',
  },
  'help.temperature_c_caveat': {
    cs: 'Zařízení, které teplotní čidlo nevystavuje, hodnotu neposílá - proto je prázdná, ne nulová.',
    en: 'A device that exposes no temperature sensor sends nothing, hence empty rather than zero.',
  },
  'help.entropy_what': {
    cs: 'Kolik náhodnosti má jádro k dispozici.',
    en: 'How much randomness the kernel has available.',
  },
  'help.entropy_how': {
    cs: 'Z /proc/sys/kernel/random/entropy_avail.',
    en: 'From /proc/sys/kernel/random/entropy_avail.',
  },
  'help.entropy_caveat': {
    cs: 'Trvale nízká hodnota umí zdržovat navazování šifrovaných spojení.',
    en: 'A persistently low value can slow down establishing encrypted connections.',
  },
  'help.ups_battery_pct_what': {
    cs: 'Nabití baterie záložního zdroje.',
    en: 'Charge of the backup power supply battery.',
  },
  'help.ups_battery_pct_how': { cs: 'Dotaz na démona UPS (NUT).', en: 'A query to the UPS daemon (NUT).' },
  'help.fw_dropped_what': { cs: 'Kolik paketů firewall zahodil.', en: 'How many packets the firewall dropped.' },
  'help.fw_dropped_how': {
    cs: 'Součet počítadel u pravidel s verdiktem drop (nftables, jinak iptables).',
    en: 'The sum of counters on rules with a drop verdict (nftables, otherwise iptables).',
  },
  'help.fw_dropped_caveat': {
    cs: 'Pakety zahozené politikou řetězce nemají počítadlo, takže se do součtu nepromítnou.',
    en: 'Packets dropped by the chain policy have no counter, so they never appear in the sum.',
  },
  'help.lte_rsrp_what': {
    cs: 'Síla signálu z vysílače v místě routeru.',
    en: 'Strength of the tower signal at the router.',
  },
  'help.lte_how': {
    cs: 'Z modemu přes ModemManager nebo uqmi, u HiLink modemů z /api/device/signal.',
    en: 'From the modem via ModemManager or uqmi, on HiLink modems from /api/device/signal.',
  },
  'help.lte_rsrp_caveat': {
    cs: 'Stupnice: nad -80 dBm výborný, do -90 dobrý, do -100 slabší, níž špatný. Sama o sobě neřekne všechno: se špatným RSRQ nebo SINR jde o rušení, ne o vzdálenost, a posun antény k oknu nepomůže.',
    en: 'Scale: above -80 dBm excellent, to -90 good, to -100 fair, below that poor. On its own it does not say everything: with a poor RSRQ or SINR the problem is interference rather than distance, and moving the antenna to a window will not help.',
  },
  'help.lte_rsrq_what': {
    cs: 'Kolik z přijatého signálu je užitečné a kolik rušení.',
    en: 'How much of the received signal is wanted and how much is interference.',
  },
  'help.lte_rsrq_caveat': {
    cs: 'Stupnice: nad -10 dB výborný, do -15 dobrý, do -20 slabší, níž špatný. Nízká hodnota při dobrém RSRP znamená přetíženou nebo zarušenou buňku.',
    en: 'Scale: above -10 dB excellent, to -15 good, to -20 fair, below that poor. A low value next to a good RSRP means a congested or interfered cell.',
  },
  'help.lte_sinr_what': {
    cs: 'Poměr signálu k šumu, tedy kolik rychlosti linka utáhne.',
    en: 'Signal-to-noise ratio: what throughput the link can carry.',
  },
  'help.lte_sinr_caveat': {
    cs: 'Stupnice: nad 20 dB výborný, do 13 dobrý, do 0 slabší, záporný špatný. Pomáhá směrová anténa, která odfiltruje okolní rušení.',
    en: 'Scale: above 20 dB excellent, to 13 good, down to 0 fair, negative poor. A directional antenna, which rejects surrounding interference, is what helps.',
  },
  'signal.level_excellent': { cs: 'výborný', en: 'excellent' },
  'signal.level_good': { cs: 'dobrý', en: 'good' },
  'signal.level_fair': { cs: 'slabší', en: 'fair' },
  'signal.level_poor': { cs: 'špatný', en: 'poor' },
  'signal.scale': { cs: 'Stupnice:', en: 'Scale:' },
  'signal.what_to_do': { cs: 'Co s tím:', en: 'What helps:' },
  'signal.nothing_to_do': { cs: 'Není co zlepšovat.', en: 'Nothing to improve here.' },
  'signal.aria_help': { cs: 'Co znamená {label}', en: 'What {label} means' },
  'signal.what_rsrp': {
    cs: 'Síla signálu z vysílače v místě routeru. Ovlivňuje ji vzdálenost, zdi a umístění antény.',
    en: 'How strong the cell tower signal is at the router. Distance, walls and antenna placement move it.',
  },
  'signal.what_rsrq': {
    cs: 'Kolik z toho, co dorazí, je užitečný signál a kolik rušení na stejné frekvenci.',
    en: 'How much of what arrives is the wanted signal rather than interference on the same frequency.',
  },
  'signal.what_sinr': {
    cs: 'Poměr signálu k šumu. Určuje, jakou rychlost linka reálně utáhne.',
    en: 'Signal-to-noise ratio. It decides what throughput the link can actually carry.',
  },
  'signal.what_noise': {
    cs: 'Šumové pozadí na kanálu. Čím nižší číslo, tím víc místa zbývá na užitečný signál.',
    en: 'Noise floor on the channel. The lower the number, the more room the wanted signal has.',
  },
  'signal.what_busy': {
    cs: 'Jak velkou část času je kanál obsazený vysíláním, ať už vaším, nebo cizím.',
    en: "What share of the time the channel is busy transmitting, yours or anyone else's.",
  },
  'signal.advice_rsrp': {
    cs: 'Signál je slabý. Pomůže posunout modem nebo anténu k oknu či výš, ven z kovové skříně, případně přidat směrovou anténu mířenou na nejbližší vysílač. Nižší pásmo (800 MHz) prochází zdmi lépe než 1800 nebo 2600 MHz.',
    en: 'The signal is weak. Move the modem or antenna to a window or higher up and out of any metal enclosure, or add a directional antenna aimed at the nearest tower. A lower band (800 MHz) gets through walls better than 1800 or 2600 MHz.',
  },
  'signal.advice_rsrq': {
    cs: 'Signál sice dorazí, ale je zarušený nebo je buňka přetížená. Zkuste směrovou anténu, jiné pásmo, nebo měřte v jinou denní dobu - přetížení bývá ve špičce.',
    en: 'The signal arrives but is noisy, or the cell is congested. Try a directional antenna, another band, or measure at a different time of day - congestion peaks with usage.',
  },
  'signal.advice_sinr': {
    cs: 'Poměr signálu k šumu je nízký, linka utáhne méně, než by síla signálu slibovala. Pomáhá směrová anténa, která odfiltruje okolní rušení.',
    en: 'The signal-to-noise ratio is low, so the link carries less than its signal strength suggests. A directional antenna, which rejects surrounding interference, is what helps.',
  },
  'signal.advice_interference': {
    cs: 'Síla signálu je v pořádku, ale kvalita ne - to je rušení nebo přetížená buňka, ne vzdálenost. Přesouvání antény k oknu tady nepomůže, zkuste ji nasměrovat, změnit pásmo, nebo ověřit rychlost v jinou denní dobu.',
    en: 'The strength is fine but the quality is not - that is interference or a congested cell, not distance. Moving the antenna to a window will not help. Aim it, change band, or check the speed at a different time of day.',
  },
  'signal.advice_noise': {
    cs: 'Na kanálu je hluk z okolních sítí nebo jiných zdrojů. Pomůže změnit kanál, upřednostnit pásmo 5 GHz a zúžit šířku kanálu na 40 MHz.',
    en: 'The channel carries noise from neighbouring networks or other sources. Change channel, prefer the 5 GHz band, and narrow the channel width to 40 MHz.',
  },
  'signal.advice_busy': {
    cs: 'Kanál je obsazený velkou část času a klienti čekají na vysílání. Vyberte volnější kanál (na 2,4 GHz jen 1, 6 nebo 11) nebo přesuňte klienty na 5 GHz.',
    en: 'The channel is busy much of the time and clients wait for their turn. Pick a quieter channel (on 2.4 GHz only 1, 6 or 11) or move clients to 5 GHz.',
  },
  'settings.digest_title': { cs: 'Týdenní a měsíční souhrn', en: 'Weekly and monthly digest' },
  'settings.digest_desc': {
    cs: 'Souhrn posílá cron sám, týdenní vždy v pondělí a měsíční 1. den v měsíci. Tady ho můžete poslat ručně všem administrátorům.',
    en: 'The digest is sent automatically by cron (every Monday / 1st of the month). Here you can manually send an email digest to all administrators.',
  },
  'settings.weekly_digest_title': { cs: 'Týdenní souhrn', en: 'Weekly digest' },
  'settings.weekly_digest_desc': {
    cs: 'Dostupnost, výpadky a průměrná odezva za celý minulý týden, od pondělí do neděle. K tomu aktualizace, které na zařízeních čekají, a opravy, které monitoring udělal sám.',
    en: 'Availability, outages and the average response of the whole last week, from Monday to Sunday. Also the updates that wait on your devices and the repairs the monitoring made by itself.',
  },
  'settings.sending': { cs: 'Odesílám…', en: 'Sending…' },
  'settings.send_weekly_digest': { cs: 'Odeslat týdenní souhrn', en: 'Send Weekly Digest' },
  'settings.preview': { cs: 'Náhled', en: 'Preview' },
  'settings.monthly_digest_title': { cs: 'Měsíční souhrn', en: 'Monthly Summary (Monthly Digest)' },
  'settings.monthly_digest_desc': {
    cs: 'Dostupnost a výpadky za celý minulý měsíc, plnění SLA, nejlepší a nejhorší den a srovnání s měsícem předtím.',
    en: 'Availability and outages of the whole last month, whether the SLA goal was met, the best and the worst day, and a comparison with the month before.',
  },
  'settings.send_monthly_digest': { cs: 'Odeslat měsíční souhrn', en: 'Send Monthly Digest' },
  'settings.telegram_desc': {
    cs: 'Stačí token bota. Založíte ho v Telegramu u @BotFather příkazem /newbot. Každá instalace monitoringu potřebuje vlastního bota.',
    en: 'The token of a bot is enough. You make one in Telegram with @BotFather and its command /newbot. Each installation of the monitoring needs a bot of its own.',
  },
  'settings.telegram_to_profile': { cs: 'Propojit svůj chat v profilu', en: 'Link your chat in the profile' },
  'settings.telegram_token_label': { cs: 'Token bota', en: 'Bot token' },
  'settings.telegram_token_hint': {
    cs: 'Vlastní chat si pak každý propojí sám ve svém profilu a vybere si, co mu tam má chodit.',
    en: 'Everybody then links their own chat in their profile and chooses what comes there.',
  },
  'settings.telegram_chat_label': { cs: 'Společný chat (Chat ID)', en: 'Shared chat (Chat ID)' },
  'settings.telegram_chat_hint': {
    cs: 'Nepovinný, třeba skupina. Chodí do něj upozornění na všechny monitory a vidí je každý, kdo v něm je.',
    en: 'Optional, a group say. Alerts about every monitor go there and everybody in it sees them.',
  },
  'settings.subs_title': { cs: 'Odběr notifikací pro můj účet', en: 'Notification Subscriptions for My Account' },
  'settings.subs_desc': {
    cs: 'Zvolte, o kterých monitorech a kudy vám mají chodit upozornění.',
    en: 'Choose the monitors you want alerts about and the way they come.',
  },
  'settings.subs_loading': { cs: 'Načítám odběry…', en: 'Loading subscriptions…' },
  'settings.subs_none': { cs: 'Žádné monitory k odběru.', en: 'No monitors to subscribe to.' },
  'settings.subs_load_error': { cs: 'Odběry se nepodařilo načíst.', en: 'The subscriptions could not be loaded.' },
  'settings.subs_save': { cs: 'Uložit odběry', en: 'Save Subscriptions' },
  'settings.subs_profile_changed': {
    cs: 'Profil se mezitím změnil. Zaškrtnutí mohou ukazovat stav před touto změnou. Po uložení odběrů se načtou znovu.',
    en: 'The profile has changed since. The boxes may show the state before that change. They reload after you save the subscriptions.',
  },
  // R100: the profile's SMS switch is the account's master switch.
  'settings.subs_sms_off': {
    cs: 'SMS máte v profilu vypnuté: nepřijde žádná, ať je tu u monitoru zaškrtnutá jakkoli.',
    en: 'SMS is switched off in your profile: none arrives, however a monitor is ticked here.',
  },
  'settings.subs_telegram_off': {
    cs: 'Telegram máte v profilu vypnutý: nic do něj nepřijde, ať je tu u monitoru zaškrtnutý jakkoli.',
    en: 'Telegram is switched off in your profile: nothing arrives there, however a monitor is ticked here.',
  },
  'settings.subs_reload_error': {
    cs: 'Odběry se po změně profilu nepodařilo znovu načíst. Zaškrtnutí mohou ukazovat stav před ní.',
    en: 'The subscriptions could not be reloaded after the profile change. The boxes may show the state before it.',
  },
  'settings.metrics_token_label': {
    cs: 'Přístupový token pro /status/metrics.php',
    en: 'Access Token for /status/metrics.php',
  },
  'settings.metrics_token_placeholder': { cs: 'Prázdné = endpoint vypnutý', en: 'Empty = endpoint disabled' },
  'settings.metrics_token_hint': {
    cs: 'Scraper předává token jako ?token=... nebo hlavičkou Authorization: Bearer. Vygenerujte např. openssl rand -hex 24.',
    en: 'The scraper passes the token as ?token=... or via the Authorization: Bearer header. Generate one with e.g. openssl rand -hex 24.',
  },
  'settings.oauth_title': { cs: 'Přihlášení přes OAuth (SSO)', en: 'OAuth Login (SSO)' },
  'settings.oauth_desc_prefix': {
    cs: 'OAuth přihlášení funguje jen pro účty, které si ho samy propojily v Profilu. Jako Authorization/Redirect callback URL u každého poskytovatele zadejte URL vaší',
    en: 'OAuth login only works for accounts that have linked it themselves in their Profile. As the Authorization/Redirect callback URL for each provider, enter the URL of your',
  },
  'settings.branding_title': { cs: 'Vlastní branding', en: 'Custom Branding' },
  'settings.logo_url_label': { cs: 'Adresa loga (Logo URL)', en: 'Logo Address (Logo URL)' },
  'settings.accent_color_label': { cs: 'Akcentová barva (hex)', en: 'Accent Color (Hex Color)' },
  // R119: the colour is applied, fitted to each theme (lib/accent-color.ts).
  'settings.accent_color_hint': {
    cs: 'Barva tlačítek a zvýraznění v /app i na veřejné stránce. Příliš světlou barvu aplikace ztmaví, aby bílý text na ní zůstal čitelný (WCAG AA). Prázdné pole nechá barvu designu.',
    en: 'The colour of buttons and highlights in /app and on the public page. A colour too light is darkened so white text on it stays legible (WCAG AA). Leave it empty for the design colour.',
  },
  'settings.nav_links_label': { cs: 'Vlastní odkazy v menu (JSON formát)', en: 'Custom Menu Links (JSON format)' },
  'settings.nav_links_hint': {
    cs: 'Zadejte pole objektů: [{"name": "Nápověda", "url": "..."}]',
    en: 'Enter an array of objects: [{"name": "Help", "url": "..."}]',
  },
  'settings.portal_url_label': { cs: 'Odkaz na nadřazený portál (nepovinné)', en: 'Parent Portal Link (optional)' },
  'settings.portal_url_hint': {
    cs: "Zobrazí se v menu jako 'Portál'. Prázdné = odkaz se nezobrazí.",
    en: "Displayed in the menu as 'Portal'. Empty = link is not shown.",
  },
  'privacy.title': { cs: 'Ochrana soukromí', en: 'Privacy' },
  'privacy.missing': {
    cs: 'Provozovatel tuto stránku zatím nevyplnil.',
    en: 'The operator has not filled in this page yet.',
  },
  'settings.privacy_hint': {
    cs: 'S provozovatelem a kontaktem vznikne veřejná stránka /app/privacy a odkazy na ni. Údaje a lhůty na ní odpovídají tomu, co aplikace dělá. Za text odpovídáte vy, proto si ho po uložení přečtěte.',
    en: 'With an operator and a contact there is a public page /app/privacy and links to it. The data and times on it match what the app does. You answer for the text, so read it after saving.',
  },
  'settings.privacy_operator': { cs: 'Provozovatel (správce údajů)', en: 'Operator (data controller)' },
  'settings.privacy_operator_ph': { cs: 'Jméno nebo firma, adresa', en: 'Name or company, address' },
  'settings.privacy_contact': {
    cs: 'Kontakt: e-mail nebo adresa formuláře',
    en: 'Contact: e-mail or address of a form',
  },
  'settings.privacy_policy': { cs: 'Odkaz na úplné zásady (nepovinné)', en: 'Link to the full policy (optional)' },
  'settings.saving': { cs: 'Ukládání…', en: 'Saving…' },
  'settings.saved': { cs: 'Uloženo!', en: 'Saved!' },
  'settings.save_all': { cs: 'Uložit všechna nastavení', en: 'Save All Settings' },
  'settings.env_locked_title': { cs: 'Definováno v config.php / prostředí', en: 'Defined in config.php / environment' },

  // Keys that were wrapped in t() with a Czech string as the "fallback" -
  // that fallback only applies in English mode, so it needs to actually be
  // English. Filled in properly here instead of leaving the key undefined.
  'api_agents.login_required_desc': {
    cs: 'Správa API klíčů a instalačních skriptů je přístupná pouze přihlášeným administrátorům.',
    en: 'Managing API keys and installation scripts is only accessible to logged-in administrators.',
  },
  'dashboard.showing': {
    cs: 'Zobrazeno {shown} z {total} monitorovaných služeb',
    en: 'Showing {shown} of {total} monitored services',
  },

  'incidents.public_notice': {
    cs: 'Prohlížení incidentů je veřejné. Pro ruční zakládání a úpravu incidentů se přihlaste.',
    en: 'Browsing incidents is public. Log in to manually create or edit incidents.',
  },
  'websites.responding_count': { cs: 'Z {count} odpovídajících webů', en: 'From {count} responding websites' },

  // Sidebar
  'sidebar.main_nav_aria': { cs: 'Hlavní navigace', en: 'Main Navigation' },
  'sidebar.expand_nav': { cs: 'Rozbalit navigaci', en: 'Expand Navigation' },
  'sidebar.collapse_nav': { cs: 'Sbalit navigaci', en: 'Collapse Navigation' },

  'breadcrumb.aria': { cs: 'Drobečková navigace', en: 'Breadcrumb' },

  // Collection issues (data-collection outages, not service outages)
  'collection.heading': { cs: 'Výpadek sběru dat', en: 'Data Collection Outage' },
  'collection.intro': {
    cs: 'Monitoring běží, ale některá data se nesbírají. Grafy a statistiky mohou být neúplné:',
    en: 'Monitoring is running, but some data is not being collected. Charts and statistics may be incomplete:',
  },
  'collection.since': { cs: 'od', en: 'since' },
  // What stopped being collected. The server writes the sentence, the app
  // names the kind - three of the eight are about a router's disks or its
  // reports and read alike in a list of one-line messages.
  'collection.kind_cpanel': { cs: 'Statistiky cPanel', en: 'cPanel stats' },
  'collection.kind_agent_silent': { cs: 'Agent', en: 'Agent' },
  'collection.kind_checks': { cs: 'Kontroly dostupnosti', en: 'Availability checks' },
  'collection.kind_smart_probe': { cs: 'Čtení SMART', en: 'SMART read' },
  'collection.kind_smart_read': { cs: 'SMART disku', en: 'Disk SMART' },
  'collection.kind_details_dropped': { cs: 'Podrobnosti routeru', en: 'Router details' },
  'collection.kind_ingest_dropped': { cs: 'Ukládání hlášení', en: 'Report ingest' },
  'collection.kind_metrics_unstored': { cs: 'Ukládání hodnot', en: 'Storing of values' },
  'collection.kind_reports_missing': { cs: 'Minutová hlášení', en: 'Minute reports' },
  'collection.kind_report_unreadable': { cs: 'Formát hlášení', en: 'Report format' },
  'collection.kind_collector_stuck': { cs: 'Zaseknutý příkaz', en: 'Stuck command' },
  'collection.kind_collector_timeout': { cs: 'Nedoběhlý sběr', en: 'Collector timeout' },

  // Service Discovery
  'discovery.title': { cs: 'Objevené služby', en: 'Discovered Services' },
  'discovery.subtitle': {
    cs: 'Agenti zjistili tyto běžící služby, které se zatím nesledují. Import vytvoří nový monitor ve stejném assetu.',
    en: 'Agents detected these running services that are not monitored yet. Importing creates a new monitor in the same asset.',
  },
  'discovery.agent_header': { cs: 'Agent: {name}', en: 'Agent: {name}' },
  'discovery.running_on': { cs: 'běžící na {host}', en: 'running on {host}' },
  'discovery.evidence': { cs: 'Důkazy', en: 'Evidence' },
  'discovery.missing': { cs: 'Chybí', en: 'Missing' },
  'discovery.importing': { cs: 'Importuji…', en: 'Importing…' },
  'discovery.import_btn': { cs: 'Sledovat', en: 'Monitor It' },
  'discovery.import_failed': { cs: 'Import se nezdařil.', en: 'Import failed.' },

  // Placeholder

  // Routes / Error Boundaries
  'routes.error_title': { cs: 'Stránku se nepodařilo zobrazit', en: 'The page could not be shown' },
  'routes.error_desc': {
    cs: 'V aplikaci nastala chyba. Obnovení stránky ji často vyřeší.',
    en: 'The app ran into an error. Reloading the page often fixes it.',
  },
  'routes.reload_app': { cs: 'Obnovit aplikaci', en: 'Reload App' },
  'routes.load_failed_title': { cs: 'Stránku se nepodařilo načíst', en: 'The page did not load' },
  'routes.load_failed_desc': {
    cs: 'Zkontrolujte připojení a zkuste to znovu.',
    en: 'Check the connection and try again.',
  },

  // Uptime Heatmap
  'incidents.action_failed': { cs: 'Akce se nezdařila.', en: 'Action failed.' },
  'incidents.ack_by': { cs: 'Převzal: {user}', en: 'Acknowledged by: {user}' },
  'incidents.ack_btn': { cs: 'Převzít incident', en: 'Acknowledge' },
  'incidents.collapse': { cs: 'Sbalit', en: 'Collapse' },
  'incidents.detail_btn': { cs: 'Zprávy a akce', en: 'Messages & actions' },
  'incidents.timeline_btn': { cs: 'Průběh', en: 'Timeline' },
  'incidents.postmortem': { cs: 'Postmortem', en: 'Postmortem' },
  'incidents.resolve_btn': { cs: 'Uzavřít incident', en: 'Resolve incident' },
  'incidents.no_open_incident': {
    cs: 'K výpadku není otevřený žádný incident, monitor je stále nedostupný.',
    en: 'No incident is open for this outage, and the monitor is still down.',
  },
  'incidents.reopen_btn': { cs: 'Otevřít incident', en: 'Open an incident' },
  'incidents.with_server': { cs: 'Kvůli tomu nejde', en: 'Down because of it' },
  'incidents.outage_of': { cs: 'Výpadek: {name}', en: 'Outage: {name}' },
  'incidents.still_down_badge': { cs: 'Monitor je stále nedostupný', en: 'The monitor is still down' },
  'incidents.postmortem_placeholder': {
    cs: 'Postmortem: co se stalo, proč, a co uděláme jinak…',
    en: 'Postmortem: what happened, why, and what we will change…',
  },
  'incidents.postmortem_save': { cs: 'Uložit postmortem', en: 'Save postmortem' },
  'timeline.newest_first': { cs: 'Nejnovější první', en: 'Newest first' },
  'timeline.oldest_first': { cs: 'Nejstarší první', en: 'Oldest first' },
  'timeline.page_size': { cs: 'Počet na stránku', en: 'Rows per page' },
  'timeline.page_unit': { cs: 'stránku', en: 'page' },
  'net.lte_state': { cs: 'LTE spojení', en: 'LTE connection' },
  'net.lte_ip': { cs: 'LTE adresa', en: 'LTE address' },
  'net.lte_iface_up': { cs: 'Rozhraní běží', en: 'Interface up' },
  'net.lte_backup': { cs: 'LTE záloha', en: 'LTE backup' },
  'net.lte_backup_no_internet': { cs: 'NEFUNKČNÍ - data neprojdou', en: 'NOT WORKING - no data gets through' },
  'net.lte_backup_carries': { cs: 'Funkční - data procházejí', en: 'Working - data gets through' },
  'net.lte_backup_ok': { cs: 'Funkční - modem přihlášen, SIM připravená', en: 'Working - modem registered, SIM ready' },
  'net.lte_backup_no_sim': { cs: 'NEFUNKČNÍ - SIM karta nenalezena', en: 'NOT WORKING - no SIM card' },
  'net.lte_backup_pin': { cs: 'NEFUNKČNÍ - SIM čeká na PIN', en: 'NOT WORKING - SIM waiting for PIN' },
  'net.lte_backup_puk': { cs: 'NEFUNKČNÍ - SIM zablokovaná (PUK)', en: 'NOT WORKING - SIM blocked (PUK)' },
  'net.lte_backup_invalid': {
    cs: 'NEFUNKČNÍ - SIM odmítnuta sítí (neaktivní / zablokovaná)',
    en: 'NOT WORKING - SIM rejected by the network (inactive / blocked)',
  },
  'net.lte_backup_not_connected': {
    cs: 'NEFUNKČNÍ - modem není přihlášen do sítě',
    en: 'NOT WORKING - modem not registered to the network',
  },
  'net.lte_backup_iface_down': { cs: 'NEFUNKČNÍ - rozhraní vypnuté', en: 'NOT WORKING - interface down' },
  'net.lte_backup_unverified': {
    cs: 'Neověřeno - modem nehlásí stav SIM',
    en: 'Unverified - the modem reports no SIM state',
  },
  'asset.tl_lte_lost': { cs: 'LTE záloha nefunkční', en: 'LTE backup down' },
  'asset.tl_lte_restored': { cs: 'LTE záloha obnovena', en: 'LTE backup restored' },
  'asset.tl_wan_lost': { cs: 'Výpadek primárního připojení (WAN)', en: 'Primary link (WAN) down' },
  'asset.tl_wan_restored': { cs: 'Primární připojení (WAN) obnoveno', en: 'Primary link (WAN) restored' },
  'net.lte_no_signal_data': {
    cs: 'Spojení běží, ale sílu signálu router nehlásí — modem ji nevystavuje ani přes ModemManager, ani přes HTTP API na své bráně. U modemu v mPCIe slotu pomůže doinstalovat balíček modemmanager nebo uqmi. Modem připojený jako ethernet (HiLink) tudy signál nedá.',
    en: 'The link is up but the router reports no signal strength — the modem exposes it neither through ModemManager nor through an HTTP API on its gateway. For a modem in an mPCIe slot, installing modemmanager or uqmi helps. An ethernet-attached (HiLink) modem will not deliver signal that way.',
  },
  'rsvc.wan_latency': { cs: 'Odezva WAN', en: 'WAN latency' },
  'rsvc.mwan3': { cs: 'Multi-WAN (mwan3)', en: 'Multi-WAN (mwan3)' },
  'rsvc.bandwidth': { cs: 'Šířka pásma', en: 'Bandwidth' },
  'rsvc.wan_no_internet': { cs: 'Nahoře, ale bez internetu', en: 'Up, but no internet' },
  'settings.test_uses_saved': {
    cs: 'Test používá uložené nastavení, neuložené změny se do něj nepromítnou.',
    en: 'The test uses the saved settings, unsaved changes are not included.',
  },
  'dashboard.refresh_failed': {
    cs: 'Obnovení selhalo, data mohou být zastaralá',
    en: 'Refresh failed, data may be stale',
  },
  'asset.event_unknown': { cs: 'Stav neznámý (agent nehlásí)', en: 'State unknown (agent not reporting)' },
  'asset.event_recovered': { cs: 'Služba obnovena', en: 'Service recovered' },
  'dashboard.outages': { cs: 'Výpadky', en: 'Outages' },
  'asset.down_for': { cs: 'Výpadek trvá', en: 'Down for' },
  'asset.data_as_of': { cs: 'Data z posledního hlášení', en: 'Data as of the last report' },
  'asset.data_old': { cs: 'Poslední hlášení, není to živý stav', en: 'Last report, this is not live' },
  'infra.agent_silent': { cs: 'Agent mlčí, naposledy', en: 'Agent silent, last seen' },
  'infra.agent_silent_badge': { cs: 'Agent nehlásí ⚠️', en: 'Agent not reporting ⚠️' },
  'net.link_traffic_title': { cs: 'Provoz podle linky', en: 'Traffic by link' },
  'net.link_failed': { cs: 'Provoz podle linky se nepodařilo načíst.', en: 'Could not load the traffic by link.' },
  'net.link_today': { cs: 'Dnes', en: 'Today' },
  'net.link_primary': { cs: 'Primární (WAN)', en: 'Primary (WAN)' },
  'net.link_backup': { cs: 'Záloha (LTE)', en: 'Backup (LTE)' },
  'net.link_unknown_primary': {
    cs: 'Agent nehlásí WAN zařízení - buď je starší než 0.1.3, nebo router nemá rozhraní jménem wan (přístupový bod, uplink na wwan). Primární strana je neznámá.',
    en: 'The agent does not report a WAN device - either it is older than 0.1.3 or the router has no interface called wan (access point, uplink on wwan). The primary side is unknown.',
  },
  'net.link_no_backup': { cs: 'Bez LTE zařízení.', en: 'No LTE device.' },
  'net.link_time_on_backup': { cs: 'Výpadky primární linky (30 dní)', en: 'Primary link outages (30 days)' },
  'net.link_never': { cs: 'žádný', en: 'none' },
  'net.link_on_backup_now': { cs: 'Primární linka je teď mimo provoz.', en: 'The primary link is down right now.' },
  'net.link_periods': { cs: 'Období bez primární linky', en: 'Periods without the primary link' },
  'net.link_since_before': { cs: 'před začátkem okna', en: 'before the window' },
  'net.link_still': { cs: 'dosud', en: 'still' },
  'net.link_period_label': { cs: 'Primární linka mimo provoz', en: 'Primary link down' },
  // The LTE tile's verdict comes from the modem's own SIM/registration report,
  // not from the interface flag (which is up with no SIM in a HiLink modem).
  'rsvc.lte_backup_ok': { cs: 'Záloha funkční', en: 'Backup working' },
  'rsvc.lte_unverified_note': {
    cs: 'Rozhraní k modemu běží, ale modem nehlásí stav SIM ani registraci - zálohu nelze potvrdit. Bez SIM nebo se špatným PINem vypadá rozhraní úplně stejně.',
    en: 'The interface to the modem is up, but the modem reports neither SIM state nor registration - the backup cannot be confirmed. With no SIM, or a wrong PIN, the interface looks exactly the same.',
  },
  'rsvc.lte_reason_no_sim': { cs: 'SIM karta nenalezena', en: 'No SIM card' },
  'rsvc.lte_reason_pin': { cs: 'SIM čeká na PIN', en: 'SIM waiting for PIN' },
  'rsvc.lte_reason_puk': { cs: 'SIM zablokovaná (PUK)', en: 'SIM blocked (PUK)' },
  'rsvc.lte_reason_invalid': { cs: 'SIM odmítnuta sítí', en: 'SIM rejected by network' },
  'rsvc.lte_reason_not_connected': { cs: 'Bez registrace v síti', en: 'Not registered to the network' },
  'rsvc.lte_reason_no_internet': { cs: 'Data neprojdou', en: 'No data gets through' },
  'rsvc.lte_reason_interface_down': { cs: 'Rozhraní vypnuté', en: 'Interface down' },
  'rsvc.sim_ready': { cs: 'připravená', en: 'ready' },
  'rsvc.pin_attempts': { cs: 'zbývá pokusů: {count}', en: 'attempts left: {count}' },
  'rsvc.registration': { cs: 'Registrace v síti', en: 'Network registration' },
  'rsvc.registered': { cs: 'přihlášen', en: 'registered' },
  'rsvc.not_registered': { cs: 'nepřihlášen', en: 'not registered' },
  'rsvc.active': { cs: 'Aktivní', en: 'Active' },
  'rsvc.inactive': { cs: 'Vypnutý', en: 'Disabled' },
  'rsvc.lte_rssi_only': {
    cs: 'Modem hlásí RSSI, ale ne RSRP — tuhle hodnotu prostě nevyplňuje. Pro sílu signálu se řiďte RSSI.',
    en: 'The modem reports RSSI but not RSRP - it simply leaves that field empty. Use RSSI as the signal strength.',
  },
  'rsvc.cell': { cs: 'Buňka', en: 'Cell' },
  'incidents.history_title': { cs: 'Historie výpadků', en: 'Outage history' },
  'incidents.history_latest': { cs: 'nejnovějších {shown} z {total}', en: 'the latest {shown} of {total}' },
  'incidents.history_more': { cs: 'Zobrazit dalších {count}', en: 'Show {count} more' },
  'rsvc.sqm_off_hint': {
    cs: 'Bez SQM se při plném vytížení linky zhoršuje odezva (bufferbloat).',
    en: 'Without SQM, latency degrades when the link saturates (bufferbloat).',
  },
  'settings.export_title': { cs: 'Export konfigurace', en: 'Configuration export' },
  'settings.export_desc': {
    cs: 'Stáhne zařízení, monitory, presety, stavové stránky, domény a nastavení jako JSON. Účty, hesla, tokeny, adresy webhooků, klíče agentů ani naměřená data v souboru nejsou.',
    en: 'Downloads devices, monitors, presets, status pages, domains and settings as JSON. Accounts, passwords, tokens, webhook addresses, agent keys and measured data are not included.',
  },
  'settings.export_btn': { cs: 'Stáhnout zálohu', en: 'Download backup' },
  'settings.tab_presets': { cs: 'Presety', en: 'Presets' },
  'presets.title': { cs: 'Presety metrik', en: 'Metric presets' },
  'presets.subtitle': {
    cs: 'Pojmenovaná sada zobrazených metrik a prahů. Přiřadíte ji více monitorům a měníte na jednom místě.',
    en: 'A named set of displayed metrics and thresholds. Assign it to several monitors and change it in one place.',
  },
  'presets.new': { cs: 'Nový preset', en: 'New preset' },
  'presets.edit_title': { cs: 'Upravit preset', en: 'Edit preset' },
  'presets.loading': { cs: 'Načítám presety…', en: 'Loading presets…' },
  'presets.load_error': { cs: 'Presety se nepodařilo načíst.', en: 'Failed to load presets.' },
  'presets.save_error': { cs: 'Preset se nepodařilo uložit.', en: 'Failed to save the preset.' },
  'presets.delete_error': { cs: 'Preset se nepodařilo smazat.', en: 'Failed to delete the preset.' },
  'presets.saved': { cs: 'Preset uložen.', en: 'Preset saved.' },
  'presets.deleted': { cs: 'Preset smazán.', en: 'Preset deleted.' },
  'presets.empty': {
    cs: 'Zatím žádný preset. Monitory používají doporučené výchozí nastavení svého typu.',
    en: 'No presets yet. Monitors use the recommended defaults for their type.',
  },
  'presets.used_by': {
    cs: '{count:používá|používají|používá} {count} {count:monitor|monitory|monitorů}',
    en: 'used by {count} {count:monitor|monitors}',
  },
  'presets.metrics_count': { cs: '{count} {count:metrika|metriky|metrik}', en: '{count} {count:metric|metrics}' },
  'presets.delete_confirm': {
    cs: 'Smazat preset „{name}“? {count:Používá|Používají|Používá} ho {count} {count:monitor|monitory|monitorů} a vrátí se ke svému vlastnímu nastavení.',
    en: 'Delete preset "{name}"? It is used by {count} {count:monitor|monitors}, which will go back to {count:its own setting|their own settings}.',
  },
  'presets.field_type': { cs: 'Typ služby', en: 'Service type' },
  'presets.field_metrics': { cs: 'Zobrazené metriky', en: 'Displayed metrics' },
  'presets.type_any': { cs: 'Jakýkoli (jen prahy)', en: 'Any (thresholds only)' },
  'presets.name_placeholder': { cs: 'např. Produkční web', en: 'e.g. Production web' },
  'presets.name_required': { cs: 'Zadejte název presetu.', en: 'Enter a preset name.' },
  'presets.recommended': { cs: 'doporučeno', en: 'recommended' },
  'presets.threshold_placeholder': { cs: 'neřešit', en: 'ignore' },
  'presets.threshold_hint': {
    cs: 'Prázdné pole znamená, že preset práh neřeší a ponechá hodnotu nastavenou u monitoru.',
    en: 'An empty field means the preset does not manage that threshold and leaves the monitor’s own value.',
  },
  'infra.maintenance_from': { cs: 'Údržba od', en: 'Maintenance from' },
  'infra.maintenance_to': { cs: 'Údržba do', en: 'Maintenance until' },
  'infra.maintenance_window_hint': {
    cs: 'Bez vyplněného okna platí údržba trvale, dokud ji nevypnete. S oknem se monitor přepne do údržby jen v zadaném intervalu a mimo něj se kontroluje normálně.',
    en: 'With no window the maintenance stays on until you switch it off. With a window the monitor is in maintenance only inside that interval and is checked normally outside it.',
  },
  'infra.maintenance_window_invalid': {
    cs: 'Konec údržby musí být později než začátek.',
    en: 'Maintenance end must be later than its start.',
  },
  'infra.latency_alert': { cs: 'Upozornit na zpomalení', en: 'Alert on slowdown' },
  'infra.latency_mins': { cs: 'Doba (minuty)', en: 'Duration (minutes)' },
  'infra.latency_alert_hint': {
    cs: 'Odezva v ms a doba v minutách. Upozornění přijde, až budou VŠECHNY kontroly v tom okně nad limitem — jedna pomalá odpověď je šum, ne incident. Prázdné pole = vypnuto.',
    en: 'Latency in ms and a duration in minutes. The alert fires once EVERY check in that window is above the limit — a single slow response is noise, not an incident. Empty field = off.',
  },
  'infra.latency_alert_router': {
    cs: 'U routeru jde o odezvu jeho připojení (WAN), kterou si měří sám.',
    en: 'For a router it is the response of its connection (WAN), which the router measures itself.',
  },
  'infra.preset': { cs: 'Preset metrik', en: 'Metric preset' },
  'infra.preset_none': { cs: 'Bez presetu (vlastní nastavení)', en: 'No preset (own settings)' },
  'infra.preset_num': { cs: 'Preset č. {id}', en: 'Preset no. {id}' },
  'infra.presets_unknown': {
    cs: 'Seznam presetů se nenačetl. Uložená volba zůstane.',
    en: 'The list of presets did not load. The saved choice stays.',
  },
  'infra.preset_hint': {
    cs: 'Preset přebíjí sadu metrik a vyplněné prahy níže. Spravuje se v Nastavení → Presety.',
    en: 'A preset overrides the metric set and the thresholds below. Manage them in Settings → Presets.',
  },
  'discord.subtitle': { cs: 'Živý stav ze serverového widgetu.', en: 'Live state from the server widget.' },
  'discord.invite': { cs: 'Pozvánka', en: 'Invite' },
  'discord.presence': { cs: 'Právě online', en: 'Online now' },
  'discord.presence_unknown': { cs: 'Widget zatím neodpověděl', en: 'The widget has not responded yet' },
  'discord.voice': { cs: 'Hlasové kanály', en: 'Voice channels' },
  'discord.voice_empty': { cs: 'Nikdo v hlasovém kanálu', en: 'Nobody in a voice channel' },
  'discord.voice_users': { cs: '{count} {count:uživatel|uživatelé|uživatelů}', en: '{count} {count:user|users}' },
  'discord.members': { cs: 'Členové online', en: 'Members online' },
  'discord.playing': { cs: 'Hraje {game}', en: 'Playing {game}' },
  'discord.members_note': {
    cs: 'Widget vrací jen právě připojené členy (nejvýš 100), ne celý seznam serveru — počet členů celkem odsud zjistit nelze.',
    en: 'The widget returns only currently connected members (at most 100), not the full roster — total member count cannot be derived from it.',
  },
  'discord.by_status_of': { cs: 'z {n} vypsaných', en: 'of {n} listed' },
  'discord.status_idle': { cs: 'Nepřítomen', en: 'Idle' },
  'discord.status_dnd': { cs: 'Nerušit', en: 'Do not disturb' },
  'asset.last_measurements': { cs: 'Posledních 5 měření', en: 'Last 5 measurements' },
  'asset.last_measurements_desc': {
    cs: 'Včetně odezvy a místa měření.',
    en: 'With the response time and where it was measured from.',
  },
  'asset.no_measurements': { cs: 'Zatím neproběhla žádná kontrola.', en: 'No check has run yet.' },
  'asset.events_failed': { cs: 'Historii kontrol se nepodařilo načíst.', en: 'Failed to load the check history.' },
  'ts3.subtitle': { cs: 'Stav ze ServerQuery', en: 'State from ServerQuery' },
  'ts3.loading': { cs: 'Načítám detail serveru…', en: 'Loading server detail…' },
  'ts3.none_title': { cs: 'Detail ze ServerQuery zatím není k dispozici', en: 'No ServerQuery detail yet' },
  'ts3.none_desc': {
    cs: 'Uloží se při nejbližší kontrole tohoto serveru.',
    en: 'It will be stored on the next check of this server.',
  },
  'ts3.slots': { cs: 'Obsazenost', en: 'Occupancy' },
  'ts3.channels': { cs: '{count} {count:kanál|kanály|kanálů}', en: '{count} {count:channel|channels}' },
  'ts3.active_channels': { cs: '{count} {count:aktivní|aktivní|aktivních}', en: '{count} active' },
  'ts3.query_clients': {
    cs: '{count} {count:query klient|query klienti|query klientů}',
    en: '{count} query {count:client|clients}',
  },
  'ts3.ports': { cs: 'Dostupnost portů', en: 'Port reachability' },
  'ts3.port_unmeasured': { cs: 'Neměří se', en: 'Not measured' },
  'ts3.port_query': { cs: 'ServerQuery', en: 'ServerQuery' },
  'ts3.port_filetransfer': { cs: 'Přenos souborů', en: 'File transfer' },
  'ts3.voice_activity': { cs: 'Aktivita v hlasu', en: 'Voice activity' },
  'ts3.activity_talking': { cs: 'Mluví', en: 'Talking' },
  'ts3.activity_away': { cs: 'Pryč', en: 'Away' },
  'ts3.activity_muted': { cs: 'Ztlumeno', en: 'Muted' },
  'ts3.activity_recording': { cs: 'Nahrává', en: 'Recording' },
  'ts3.no_auth': {
    cs: 'Bez přihlášení k ServerQuery vrací server jen základní údaje. Doplňte jméno a heslo v nastavení monitoru pro detail kanálů a aktivity.',
    en: 'Without a ServerQuery login the server returns only basic data. Add the username and password in the monitor settings for channel and activity detail.',
  },
  'ts3.login_rejected': {
    cs: 'ServerQuery odmítl jméno a heslo z nastavení monitoru, server proto vrací jen základní údaje. Zkontrolujte je pro detail kanálů a aktivity.',
    en: 'ServerQuery rejected the username and password from the monitor settings, so the server returns only basic data. Check them for channel and activity detail.',
  },
  'ts3.login_failed': {
    cs: 'Přihlášení k ServerQuery se nezdařilo, server proto vrací jen základní údaje.',
    en: 'The ServerQuery login did not succeed, so the server returns only basic data.',
  },
  'pipeline.title': { cs: 'Rozpad kontroly', en: 'Check breakdown' },
  'pipeline.subtitle': {
    cs: 'Kolik času zabrala která fáze poslední kontroly.',
    en: 'How long each phase of the last check took.',
  },
  'pipeline.loading': { cs: 'Načítám rozpad kontroly…', en: 'Loading the check breakdown…' },
  'pipeline.load_error': { cs: 'Rozpad kontroly se nepodařilo načíst.', en: 'Failed to load the check breakdown.' },
  'pipeline.none_title': { cs: 'Rozpad kontroly zatím není k dispozici', en: 'No check breakdown yet' },
  'pipeline.none_desc': {
    cs: 'Uloží se při nejbližší HTTP kontrole tohoto cíle.',
    en: 'It will be stored on the next HTTP check of this target.',
  },
  'pipeline.headers': { cs: 'HTTP hlavičky', en: 'HTTP headers' },
  'pipeline.dns': { cs: 'DNS překlad', en: 'DNS resolution' },
  'pipeline.tcp': { cs: 'TCP spojení', en: 'TCP connection' },
  'pipeline.tls': { cs: 'TLS handshake', en: 'TLS handshake' },
  'pipeline.certificate': { cs: 'Certifikát: {problem}', en: 'Certificate: {problem}' },
  'pipeline.http': { cs: 'HTTP odpověď', en: 'HTTP response' },
  'pipeline.body': { cs: 'Obsah stránky', en: 'Page body' },
  'pipeline.expected_text': { cs: 'Text, který tam musí být', en: 'Text that must be there' },
  'pipeline.unwanted_text': { cs: 'Text, který tam být nesmí', en: 'Text that must not be there' },
  'pipeline.text_found': { cs: 'je tam', en: 'it is there' },
  'pipeline.text_missing': { cs: 'není tam', en: 'it is not there' },
  'pipeline.total': { cs: 'Součet fází: {ms} ms', en: 'Phases total: {ms} ms' },
  'pipeline.measured': { cs: 'naměřená odezva {ms} ms', en: 'measured response {ms} ms' },
  'mc.subtitle': { cs: 'Stav serveru', en: 'Server state' },
  'mc.players': { cs: 'Hráči', en: 'Players' },
  'mc.nobody': { cs: 'Nikdo není připojen', en: 'Nobody is connected' },
  'mc.list_hidden': { cs: 'Server jmenný seznam hráčů neposkytuje', en: 'The server does not expose a player list' },
  'mc.tps': { cs: 'TPS (tiků za sekundu)', en: 'TPS (ticks per second)' },
  'mc.tps_1m': { cs: '1 min', en: '1 min' },
  'mc.tps_5m': { cs: '5 min', en: '5 min' },
  'mc.tps_15m': { cs: '15 min', en: '15 min' },
  'mc.tps_error_connect': {
    cs: 'K RCON portu se monitoring nepřipojí. Zkontrolujte port v nastavení monitoru a jestli ho firewall pouští.',
    en: 'The monitoring cannot connect to the RCON port. Check the port in the monitor settings and whether the firewall lets it through.',
  },
  'mc.tps_error_password': {
    cs: 'Server heslo k RCON odmítl. Zadejte ho znovu v nastavení monitoru.',
    en: 'The server refused the RCON password. Enter it again in the monitor settings.',
  },
  'mc.tps_error_answer': {
    cs: 'Přes RCON server TPS nevrátil. Příkaz tps umí jen Paper, Spigot a servery z nich odvozené.',
    en: 'The server returned no TPS over RCON. Only Paper, Spigot and servers based on them know the tps command.',
  },
  'mc.tps_needs_rcon': {
    cs: 'TPS umí vrátit jen RCON. Doplňte RCON port a heslo v nastavení monitoru a hodnoty se začnou sbírat.',
    en: 'Only RCON can report TPS. Add the RCON port and password in the monitor settings and the values will start arriving.',
  },
  'shell.loading_page': { cs: 'Načítám stránku…', en: 'Loading page…' },
  'shell.unsaved': {
    cs: 'Zahodit neuložené změny? Co je na stránce rozepsané, se ztratí.',
    en: 'Discard unsaved changes? What you typed on this page will be lost.',
  },
  'shell.unsaved_discard': { cs: 'Zahodit změny', en: 'Discard changes' },
  // W1-A7: a failed session call is an outage, not a logout.
  'shell.unavailable': { cs: 'Služba je dočasně nedostupná', en: 'The service is temporarily unavailable' },
  'shell.unavailable_desc': {
    cs: 'Přihlášení se teď nepodařilo ověřit. Nejste odhlášeni - zkuste to za chvíli znovu.',
    en: 'Your sign-in could not be verified right now. You are not signed out - try again in a moment.',
  },
  'sp.title': { cs: 'Stavové stránky', en: 'Status Pages' },
  'sp.subtitle': {
    cs: 'Vyberte, které služby uvidí veřejnost, a pod jakou adresou.',
    en: 'Choose which services the public sees, and at which address.',
  },
  'sp.new': { cs: 'Nová stránka', en: 'New page' },
  'sp.new_title': { cs: 'Nová stavová stránka', en: 'New status page' },
  'sp.edit_title': { cs: 'Upravit stránku', en: 'Edit page' },
  'sp.load_error': { cs: 'Stavové stránky se nepodařilo načíst.', en: 'Failed to load status pages.' },
  'sp.save_error': { cs: 'Stránku se nepodařilo uložit.', en: 'Failed to save the page.' },
  'sp.delete_error': { cs: 'Stránku se nepodařilo smazat.', en: 'Failed to delete the page.' },
  'sp.saved': { cs: 'Stránka uložena.', en: 'Page saved.' },
  'sp.deleted': { cs: 'Stránka smazána.', en: 'Page deleted.' },
  'sp.delete_confirm': { cs: 'Smazat stránku „{title}“?', en: 'Delete page "{title}"?' },
  'sp.empty_title': { cs: 'Zatím žádná stavová stránka', en: 'No status page yet' },
  'sp.empty_desc': {
    cs: 'Hlavní přehled na /app/public funguje i bez toho. Vlastní stránka se hodí, když chcete zveřejnit jen část služeb — třeba pro zákazníky.',
    en: 'The main overview at /app/public works regardless. A custom page helps when you want to publish only some services — for customers, for instance.',
  },
  'sp.public': { cs: 'Veřejná', en: 'Public' },
  'sp.hidden': { cs: 'Skrytá', en: 'Hidden' },
  'sp.all_monitors': { cs: 'Zobrazuje všechny veřejné monitory', en: 'Shows all public monitors' },
  'sp.selected_monitors': {
    cs: '{count:Vybrán|Vybrány|Vybráno} {count} {count:monitor|monitory|monitorů}',
    en: '{count} {count:monitor|monitors} selected',
  },
  'sp.field_title': { cs: 'Název', en: 'Title' },
  'sp.field_slug': { cs: 'Adresa (slug)', en: 'Address (slug)' },
  'sp.field_public': { cs: 'Veřejně přístupná', en: 'Publicly accessible' },
  'sp.field_monitors': { cs: 'Zobrazené monitory', en: 'Displayed monitors' },
  'sp.title_placeholder': { cs: 'např. Herní servery', en: 'e.g. Game servers' },
  'sp.title_required': { cs: 'Zadejte název stránky.', en: 'Enter a page title.' },
  'sp.slug_placeholder': { cs: 'odvodí se z názvu', en: 'derived from the title' },
  'sp.slug_hint': {
    cs: 'Použije se v adrese /app/public?page=…. Bez vyplnění se vytvoří z názvu.',
    en: 'Used in the /app/public?page=… address. Left empty, it is generated from the title.',
  },
  'sp.monitors_hint': {
    cs: 'Nevyberete-li nic, stránka ukáže všechny veřejné monitory. Neveřejný monitor stránka nezobrazí, zveřejnit ho jde v jeho nastavení.',
    en: 'Select nothing and the page shows all public monitors. It never shows a private monitor. You can make one public in its settings.',
  },
  'sp.shown_monitors': {
    cs: 'Na stránce je vidět {shown} z {count} vybraných monitorů.',
    en: 'The page shows {shown} of the {count} selected monitors.',
  },
  'sp.monitor_private': { cs: 'neveřejný', en: 'private' },
  'sp.monitor_gone': { cs: 'smazaný nebo v archivu', en: 'deleted or archived' },
  'regions.title': { cs: 'Měřicí místa', en: 'Probe locations' },
  'regions.subtitle': {
    cs: 'Odkud se kontroly za posledních 7 dní skutečně prováděly.',
    en: 'Where the checks of the last 7 days were actually run from.',
  },
  'regions.of_monitor': {
    cs: 'Graf a čísla nahoře jsou z místa, kde běží monitoring. Tady je posledních 7 dní ze všech míst.',
    en: 'The chart and the figures above come from where the monitoring runs. Here are the last 7 days from every place.',
  },
  'regions.load_error': { cs: 'Přehled měřicích míst se nepodařilo načíst.', en: 'Failed to load probe locations.' },
  'regions.empty': { cs: 'Za posledních 7 dní neproběhla žádná kontrola.', en: 'No check ran in the last 7 days.' },
  'regions.unknown': { cs: 'Místo neuvedeno', en: 'Location not reported' },
  'regions.checks': { cs: '{count} {count:kontrola|kontroly|kontrol}', en: '{count} {count:check|checks}' },
  'regions.monitors': { cs: '{count} {count:monitor|monitory|monitorů}', en: '{count} {count:monitor|monitors}' },
  'regions.success': { cs: 'Úspěšnost', en: 'Success rate' },
  'regions.avg_latency': { cs: 'Průměrná odezva', en: 'Average latency' },
  'regions.failures': { cs: '{count} selhání', en: '{count} {count:failure|failures}' },
  'regions.single_hint': {
    cs: 'Kontroly běží z jednoho místa. Další přidá sonda Cloudflare Worker z repozitáře agentů — teprve pak má srovnání regionů smysl.',
    en: 'Checks run from a single location. The Cloudflare Worker probe from the agents repository adds another — only then does comparing regions mean anything.',
  },
  'search.placeholder': { cs: 'Hledat monitory, stránky…', en: 'Search monitors, pages…' },
  'search.no_results': { cs: 'Nic nenalezeno.', en: 'No results.' },
  'search.group_pages': { cs: 'Stránky', en: 'Pages' },
  'search.group_monitors': { cs: 'Monitory', en: 'Monitors' },
  'attention.title': { cs: 'Vyžaduje pozornost', en: 'Needs attention' },
  'attention.all_clear': {
    cs: 'Nic nevyžaduje pozornost — vše v normálu.',
    en: 'Nothing needs attention — all normal.',
  },
  'attention.unknown': {
    cs: 'Stav nelze zjistit — seznam monitorů se nenačetl.',
    en: 'State unknown — the monitor list failed to load.',
  },
  'attention.down': { cs: 'Služba je nedostupná', en: 'Service is down' },
  'attention.server_silent': { cs: 'Server se neozývá', en: 'The server is not reporting' },
  'attention.router_silent': { cs: 'Router se neozývá', en: 'The router is not reporting' },
  'attention.no_process': {
    cs: 'Běží, ale chybí mu hlídaný proces',
    en: 'Running, but a watched process is missing',
  },
  'attention.down_alone': { cs: 'Nedostupná, i když {name} běží', en: 'Down, though {name} is running' },
  'attention.down_alone_server': {
    cs: 'Nedostupná, i když její server běží',
    en: 'Down, though its server is running',
  },
  'attention.down_outside': {
    cs: 'Neodpovídá zvenku, i když na {name} běží',
    en: 'Not answering from outside, though it runs on {name}',
  },
  'attention.down_outside_server': {
    cs: 'Neodpovídá zvenku, i když na svém serveru běží',
    en: 'Not answering from outside, though it runs on its server',
  },
  'attention.down_with': { cs: 'Nedostupná, protože {name} má výpadek', en: 'Down because {name} is down' },
  'attention.down_with_server': {
    cs: 'Nedostupná, protože její server má výpadek',
    en: 'Down because its server is down',
  },
  'attention.warning': { cs: 'Monitor hlásí varování', en: 'Monitor reports a warning' },
  'attention.unreachable': {
    cs: 'Cíl je trvale nedosažitelný — zvažte kontrolu agentem',
    en: 'Target is permanently unreachable — consider an agent check',
  },
  'attention.ssl_invalid': { cs: 'Certifikát neprošel ověřením', en: 'The certificate did not pass the check' },
  'cert.name': { cs: 'Je vystavený na jiné jméno', en: 'Issued for another name' },
  'cert.expired': { cs: 'Vypršel', en: 'Expired' },
  'cert.not_yet': { cs: 'Ještě neplatí', en: 'Not valid yet' },
  'cert.self_signed': { cs: 'Server si ho vystavil sám', en: 'Signed by the server itself' },
  'cert.unknown_ca': {
    cs: 'Vydala ho autorita, kterou monitoring nezná',
    en: 'Issued by an authority the monitoring does not know',
  },
  'cert.issuer': { cs: 'Nepodařilo se ověřit vydavatele', en: 'Its issuer could not be verified' },
  'cert.other': { cs: 'Neprošel ověřením', en: 'Did not pass the check' },
  'cert.last_day': { cs: 'Vyprší do 24 hodin', en: 'Expires within 24 hours' },
  'attention.ssl_last_day': { cs: 'SSL certifikát vyprší do 24 hodin', en: 'SSL certificate expires within 24 hours' },
  'attention.ssl_expiring': {
    cs: 'SSL certifikát vyprší za {days} {days:den|dny|dní}',
    en: 'SSL certificate expires in {days} {days:day|days}',
  },
  'attention.agent_update': {
    cs: 'Agent je zastaralý — k dispozici je verze {version}',
    en: 'Agent is outdated — version {version} is available',
  },
  'attention.metric_high': { cs: '{metric} na {value} %', en: '{metric} at {value} %' },
  'attention.silent': { cs: 'Agent přestal hlásit data', en: 'The agent stopped reporting' },
  'dashboard.metric_worst': { cs: 'Nejvyšší {label}', en: 'Highest {label}' },
  'dashboard.customize': { cs: 'Upravit rozložení', en: 'Customize layout' },
  // FreshnessPill states; the age beside them ("34 s") needs no translation.
  'fresh.live': { cs: 'Živě', en: 'Live' },
  'fresh.late': { cs: 'Zpožděno', en: 'Delayed' },
  'fresh.stale': { cs: 'Zastaralé', en: 'Stale' },
  'fresh.failed': { cs: 'Obnovení selhalo', en: 'Refresh failed' },
  'fresh.unverified': { cs: 'Neověřeno', en: 'Unverified' },
  'layout.title': { cs: 'Rozložení dashboardu', en: 'Dashboard layout' },
  'layout.subtitle': {
    cs: 'Vyberte, co se má zobrazovat a v jakém pořadí. Nabízí se jen to, pro co se opravdu sbírají data.',
    en: 'Choose what to show and in what order. Only items with actually collected data are offered.',
  },
  'layout.loading': { cs: 'Načítám katalog dlaždic…', en: 'Loading tile catalog…' },
  'layout.load_error': { cs: 'Rozložení se nepodařilo načíst.', en: 'Failed to load the layout.' },
  'layout.save_error': { cs: 'Rozložení se nepodařilo uložit.', en: 'Failed to save the layout.' },
  'layout.no_data': {
    cs: 'Zatím se pro tuhle položku nesbírají žádná data',
    en: 'No data is being collected for this item yet',
  },
  'layout.samples': {
    cs: '{count} {count:naměřený vzorek|naměřené vzorky|naměřených vzorků}',
    en: '{count} collected {count:sample|samples}',
  },
  'layout.size_hint': { cs: 'Přepnout šířku dlaždice', en: 'Toggle tile width' },
  'layout.size_wide': { cs: 'široká', en: 'wide' },
  'layout.size_normal': { cs: 'běžná', en: 'normal' },
  'layout.show': { cs: 'Zobrazit', en: 'Show' },
  'layout.save': { cs: 'Uložit rozložení', en: 'Save layout' },
  'layout.default': { cs: 'Výchozí rozložení', en: 'Default layout' },
  'layout.up': { cs: 'Posunout výš', en: 'Move up' },
  'layout.down': { cs: 'Posunout níž', en: 'Move down' },
  'footer.version_link_title': {
    cs: 'Otevřít zdrojový kód této verze na GitHubu',
    en: 'Open the source of this version on GitHub',
  },
  'footer.api_checking': { cs: 'Zjišťuji…', en: 'Checking…' },
  'discovery.target_hint': { cs: 'Adresa, kterou bude kontrola testovat', en: 'Address the check will probe' },
  'asset.model': { cs: 'Model', en: 'Model' },
  'asset.board': { cs: 'Board', en: 'Board' },
  'asset.kernel': { cs: 'Kernel', en: 'Kernel' },
  'asset.virtualization': { cs: 'Virtualizace', en: 'Virtualization' },
  'asset.cloud_provider': { cs: 'Cloud', en: 'Cloud' },
  'asset.timezone': { cs: 'Časová zóna', en: 'Timezone' },
  'asset.os_updates': { cs: 'Aktualizace systému', en: 'System updates' },
  'asset.os_updates_auto': { cs: 'instalují se samy', en: 'installed automatically' },
  'asset.os_updates_auto_n': { cs: 'instalují se samy, čeká {n}', en: 'installed automatically, {n} waiting' },
  'asset.os_updates_manual': { cs: 'ručně', en: 'by hand' },
  'asset.os_updates_n': { cs: 'čeká {n}', en: '{n} waiting' },
  'asset.missing_processes': { cs: 'Neběží hlídané procesy', en: 'Watched processes not running' },
  'asset.ts3_process_title': { cs: 'Proces ts3server', en: 'ts3server process' },
  'asset.ts3_threads': { cs: '{n} {n:vlákno|vlákna|vláken}', en: '{n} {n:thread|threads}' },
  'asset.tab_network': { cs: 'Síť', en: 'Network' },
  'net.wan_title': { cs: 'WAN připojení', en: 'WAN connection' },
  'net.proto': { cs: 'Protokol', en: 'Protocol' },
  'net.gateway': { cs: 'Brána', en: 'Gateway' },
  'net.public_ipv4': { cs: 'Veřejná IPv4', en: 'Public IPv4' },
  'net.public_ipv4_cgnat': { cs: 'ne - za CGNAT poskytovatele', en: "no - behind the ISP's CGNAT" },
  'net.public_ipv4_private': { cs: 'ne - před routerem je další NAT', en: 'no - another NAT in front of the router' },
  'net.public_ipv4_special': { cs: 'ne - nesměrovatelná adresa', en: 'no - an unroutable address' },
  'net.public_ipv6': { cs: 'Veřejná IPv6', en: 'Public IPv6' },
  'net.public_ipv6_local': { cs: 'ne - jen lokální adresa', en: 'no - a local address only' },
  'net.wan_uptime': { cs: 'WAN uptime', en: 'WAN uptime' },
  'net.reconnects': { cs: 'Reconnecty (od startu)', en: 'Reconnects (since boot)' },
  'net.last_reconnect': { cs: 'Poslední reconnect', en: 'Last reconnect' },
  'net.clients': { cs: 'klientů', en: 'clients' },
  'net.clients_one': { cs: 'klient', en: 'client' },
  'net.clients_few': { cs: 'klienti', en: 'clients' },
  'net.wifi6e_known': {
    cs: 'Podpora Wi-Fi 6E: {capable} z {known} klientů, u kterých ji router zná',
    en: 'Wi-Fi 6E support: {capable} of {known} clients the router knows it for',
  },
  'net.wifi6e_unreported': { cs: ', u {count} neznámá', en: ', unknown for {count}' },
  'net.wifi6e_unknown': {
    cs: 'Podpora Wi-Fi 6E: neznámá (router nemá hostapd-utils ani hostapd přes ubus)',
    en: 'Wi-Fi 6E support: unknown (the router has neither hostapd-utils nor hostapd over ubus)',
  },
  'net.wifi_gen': { cs: 'Wi-Fi {n}', en: 'Wi-Fi {n}' },
  'net.wifi_gen_6e': { cs: 'Wi-Fi 6E', en: 'Wi-Fi 6E' },
  'net.wifi_gen_6plus': { cs: 'Wi-Fi 6 nebo novější', en: 'Wi-Fi 6 or newer' },
  'net.wifi_gen_legacy': { cs: 'starší (802.11a/b/g)', en: 'legacy (802.11a/b/g)' },
  'net.wifi_card_supports': {
    cs: 'Karta na tomto pásmu umí: {gen}, až {mhz} MHz',
    en: 'On this band the card supports: {gen}, up to {mhz} MHz',
  },
  'net.enc_open': { cs: 'bez šifrování', en: 'open' },
  'net.enc_owe': { cs: 'OWE (šifrovaná otevřená síť)', en: 'OWE (encrypted open network)' },
  'net.enc_wep': { cs: 'WEP (prolomitelné)', en: 'WEP (breakable)' },
  'net.enc_wpa': { cs: 'WPA (zastaralé)', en: 'WPA (obsolete)' },
  'net.enc_wpa_wpa2': { cs: 'WPA/WPA2 (povoluje zastaralé WPA)', en: 'WPA/WPA2 (allows obsolete WPA)' },
  'net.enc_wpa2': { cs: 'jen WPA2', en: 'WPA2 only' },
  'net.enc_wpa2_wpa3': { cs: 'WPA2/WPA3', en: 'WPA2/WPA3' },
  'net.enc_wpa3': { cs: 'WPA3', en: 'WPA3' },
  'net.enc_enterprise': { cs: '{enc} Enterprise', en: '{enc} Enterprise' },
  'net.enc_unknown': { cs: 'šifrování neznámé', en: 'encryption unknown' },
  'net.wifi_gens': { cs: 'Klienti podle generace: {list}', en: 'Clients by generation: {list}' },
  'net.wifi_gens_unknown': {
    cs: 'Generace klientů: neznámá (router nemá hostapd-utils ani hostapd přes ubus)',
    en: 'Client generations: unknown (neither hostapd-utils nor hostapd over ubus)',
  },
  'net.wifi_gens_ubus': {
    cs: 'Wi-Fi 7 se bez hostapd-utils nerozliší',
    en: 'Wi-Fi 7 cannot be told apart without hostapd-utils',
  },
  'net.wifi_akm': {
    cs: 'Přihlášení klientů: {wpa3}× WPA3 · {wpa2}× WPA2',
    en: 'Client sign-in: {wpa3}× WPA3 · {wpa2}× WPA2',
  },
  'net.wifi_akm_unknown': {
    cs: 'Přihlášení klientů (WPA2/WPA3): neznámé bez hostapd-utils',
    en: 'Client sign-in (WPA2/WPA3): unknown without hostapd-utils',
  },
  'net.wifi_no_clients': { cs: 'bez připojených klientů', en: 'no clients connected' },
  'net.wifi_5g_capable': {
    cs: 'Umí 5 GHz: {capable} z {known} klientů, kteří to uvedli',
    en: '5 GHz capable: {capable} of {known} clients that reported it',
  },
  'net.wifi_5g_unknown': {
    cs: 'Podpora 5 GHz: neznámá (router ji bez hostapd-utils nezjistí)',
    en: '5 GHz support: unknown (the router cannot tell without hostapd-utils)',
  },
  'net.busy_not_installed': {
    cs: 'Vytížení kanálu se neměří – chybí balíček iw',
    en: 'Channel utilisation not measured – the iw package is missing',
  },
  'net.busy_unsupported': {
    cs: 'Ovladač karty vytížení kanálu nehlásí',
    en: 'The card driver does not report channel utilisation',
  },
  'net.busy_warming_up': {
    cs: 'Vytížení kanálu přibude po dalším měření',
    en: 'Channel utilisation arrives with the next sample',
  },
  'net.wifi_channel': { cs: 'kanál {channel}', en: 'channel {channel}' },
  'net.wifi_channel_width': { cs: 'kanál {channel} / {mhz} MHz', en: 'channel {channel} / {mhz} MHz' },
  'net.wifi_clients_one': { cs: '{n} klient', en: '{n} client' },
  'net.wifi_clients_few': { cs: '{n} klienti', en: '{n} clients' },
  'net.wifi_clients_other': { cs: '{n} klientů', en: '{n} clients' },
  'net.wifi_clients_unknown': { cs: 'klienti: —', en: 'clients: —' },
  'net.encryption': { cs: 'Šifrování', en: 'Encryption' },
  'net.wifi_capabilities': { cs: 'Klienti a schopnosti', en: 'Clients and capabilities' },
  'net.wifi_radio_silent': {
    cs: 'Rádio v posledním hlášení neodpovědělo',
    en: 'The radio did not answer in the last report',
  },
  'net.wifi_radio_off': { cs: 'Rádio je vypnuté', en: 'Radio is off' },
  'net.wifi_signal_median': {
    cs: 'Typický signál klientů (jak je slyší router)',
    en: 'Typical client signal (as the router hears it)',
  },
  'net.wifi_signal_min': { cs: 'Nejslabší klient', en: 'Weakest client' },
  'net.wifi_weak_count': {
    cs: 'slabých klientů (−75 dBm a slabší): {n}',
    en: 'weak clients (−75 dBm or weaker): {n}',
  },
  'net.wifi_rate_avg': { cs: 'Průměrná rychlost spojení ke klientům', en: 'Average link rate to clients' },
  'net.wifi_rate_caveat': {
    cs: 'rychlost linky posledních rámců, ne propustnost internetu',
    en: 'link rate of the last frames, not internet throughput',
  },
  'net.busy_other': { cs: 'z toho cizí provoz: {pct} %', en: 'of which foreign traffic: {pct} %' },
  'net.lan_title': { cs: 'LAN a DHCP', en: 'LAN & DHCP' },

  // The router's front panel (components/router-ports/*); the lan.* texts below it are shared.
  'ports.title': { cs: 'Porty routeru', en: 'Router ports' },
  'ports.in_use': { cs: '{n} z {m} portů zapojeno', en: '{n} of {m} ports in use' },
  'ports.unknown_n': { cs: '{n} neznámé', en: '{n} unknown' },
  'ports.group_lan': { cs: 'LAN – přepínač', en: 'LAN switch' },
  'ports.backup': { cs: 'záloha', en: 'backup' },
  'ports.no_internet': { cs: 'bez internetu', en: 'no internet' },
  'ports.as_of': { cs: 'stav před {ago}', en: 'state {ago} ago' },
  'ports.stale': {
    cs: 'Poslední hlášení z {time} – nejde o živý stav.',
    en: 'Last report at {time} – not the live state.',
  },
  'ports.medium': { cs: 'Médium (SFP/RJ45) agent nehlásí.', en: 'Medium (SFP/RJ45) not reported.' },
  'ports.duplex_full': { cs: 'plný', en: 'full' },
  'ports.duplex_half': { cs: 'poloviční duplex', en: 'half duplex' },
  'ports.row_cap': { cs: 'Port umí', en: 'Port can do' },
  'ports.row_partner': { cs: 'Protistrana nabídla', en: 'Partner offered' },
  'ports.row_clients': { cs: 'Zařízení za portem', en: 'Devices behind' },
  'ports.row_rate': { cs: 'Provoz, poslední minuta', en: 'Traffic, last minute' },
  'ports.since_boot': { cs: 'Od startu routeru', en: 'Since router boot' },
  'ports.row_flaps': { cs: 'Ztráty linky', en: 'Link losses' },
  'ports.row_errors': { cs: 'Chyby', en: 'Errors' },
  'ports.legend_in_use': { cs: 'kabel, za ním zařízení', en: 'cable, devices behind' },
  'ports.leds': { cs: 'kontrolky: linka · provoz', en: 'LEDs: link · traffic' },
  'ports.usb_devices': { cs: 'Na USB: {n}', en: 'On USB: {n}' },
  // The switch drawn port by port, shared with the panel above.
  'lan.wired_total': { cs: '{n} na kabelu', en: '{n} wired' },
  'lan.clients': { cs: 'zařízení', en: 'devices' },
  'lan.clients_unknown': { cs: 'nespočítáno', en: 'not counted' },
  // A cable is in and nothing behind it has spoken - not the same as an empty socket.
  'lan.port_idle': { cs: 'nic se neozvalo', en: 'nothing talking' },
  'lan.port_free': { cs: 'volný', en: 'free' },
  'lan.port_unknown': { cs: 'neznámý', en: 'unknown' },
  'lan.slower_partner': {
    cs: '{port} jede {speed} – tolik nabídlo zařízení na druhém konci. Port sám umí {cap}.',
    en: '{port} runs at {speed} – that is what the device at the other end offered. The port itself can do {cap}.',
  },
  'lan.slower_unknown': {
    cs: '{port} jede {speed}, i když port sám umí {cap}.',
    en: '{port} runs at {speed} although the port itself can do {cap}.',
  },
  'lan.conduit_rate': {
    cs: 'Všechny porty vedou do procesoru routeru jedním spojem ({dev}, {rate}) a kabelová zařízení si ho dělí – dohromady tudy víc neprojde.',
    en: 'All ports reach the router CPU over a single link ({dev}, {rate}) and the wired devices share it – together they cannot exceed it.',
  },
  'lan.conduit_plain': {
    cs: 'Všechny porty vedou do procesoru routeru jedním spojem ({dev}) a kabelová zařízení si ho dělí.',
    en: 'All ports reach the router CPU over a single link ({dev}) and the wired devices share it.',
  },
  'lan.agent_outdated': {
    cs: 'Přehled portů posílá agent 0.1.8 a novější (router hlásí {version}).',
    en: 'The port overview comes from agent 0.1.8 and newer (the router reports {version}).',
  },
  'lan.no_switch': { cs: 'Router nehlásí žádné porty.', en: 'The router reports no ports.' },
  'lan.no_switch_why': {
    cs: 'Agent je čte jen z přepínače typu DSA s balíčkem bridge, a zatím ne z mostu s VLAN. Wi-Fi klienti se tu nepočítají.',
    en: 'The agent reads them from a DSA switch with the bridge package, and not yet from a bridge with VLANs. Wi-Fi clients are not counted here.',
  },
  'net.subnet': { cs: 'Subnet', en: 'Subnet' },
  'net.dhcp_leases': { cs: 'Aktivní DHCP lease', en: 'Active DHCP leases' },
  'net.dhcp_reservations': { cs: 'Rezervace', en: 'Reservations' },
  'net.dns_servers': { cs: 'Servery', en: 'Servers' },
  'net.dns_queries': { cs: 'Dotazy od startu dnsmasq', en: 'Queries since dnsmasq started' },
  'net.dns_cache': { cs: 'Cache hit rate od startu', en: 'Cache hit rate since start' },
  'net.fw_title': { cs: 'Firewall a conntrack', en: 'Firewall & Conntrack' },
  'net.fw_accepted': { cs: 'Přijato paketů', en: 'Packets accepted' },
  'net.fw_dropped': { cs: 'Zahozeno', en: 'Dropped' },
  'net.fw_rejected': { cs: 'Odmítnuto', en: 'Rejected' },
  'net.handshake': { cs: 'handshake', en: 'handshake' },
  'net.zerotier_networks': { cs: 'sítě: {n}', en: 'networks: {n}' },
  'net.openvpn_tunnels': { cs: 'tunely: {n}', en: 'tunnels: {n}' },
  'net.no_handshake': { cs: 'bez handshake', en: 'no handshake' },
  'net.ifaces_title': { cs: 'Rozhraní', en: 'Interfaces' },
  'net.sqm_dropped': { cs: 'SQM zahozeno', en: 'SQM dropped' },
  'net.lte_band': { cs: 'Pásmo / operátor', en: 'Band / carrier' },
  'net.sys_title': { cs: 'Systém a služby', en: 'System & Services' },
  'net.packages': { cs: 'Balíčky (instalované / aktualizace)', en: 'Packages (installed / updates)' },
  'net.log_errors_500': { cs: 'Chyby v posledních 500 řádcích logu', en: 'Errors in the last 500 log lines' },
  'net.log_errors_window_h': { cs: 'Chyby v logu za posledních {n} h', en: 'Log errors in the last {n} h' },
  'net.log_errors_window_min': { cs: 'Chyby v logu za posledních {n} min', en: 'Log errors in the last {n} min' },
  'net.log_warnings_500': { cs: 'Varování v posledních 500 řádcích logu', en: 'Warnings in the last 500 log lines' },
  'net.log_warnings_window_h': { cs: 'Varování v logu za posledních {n} h', en: 'Log warnings in the last {n} h' },
  'net.log_warnings_window_min': {
    cs: 'Varování v logu za posledních {n} min',
    en: 'Log warnings in the last {n} min',
  },
  'net.log_lines_summary': { cs: 'Poslední chybové řádky ({count})', en: 'Latest error lines ({count})' },
  'net.log_lines_repeat': { cs: '{count}×', en: '{count}×' },
  'net.log_lines_label': { cs: 'Chybové řádky', en: 'Error lines' },
  'net.log_lines_none': { cs: 'žádná chyba v logu', en: 'no error in the log' },
  'net.log_lines_off_monitor': {
    cs: 'Odesílání řádků je vypnuté (u monitoru)',
    en: 'Sending log lines is switched off (for this monitor)',
  },
  'net.log_lines_off_router': {
    cs: 'Odesílání řádků je vypnuté (na routeru)',
    en: 'Sending log lines is switched off (on the router)',
  },
  'net.log_lines_masked': {
    cs: 'Adresy, MAC a jména zařízení router zamaskoval ještě před odesláním.',
    en: 'The router masked addresses, MACs and device names before sending.',
  },
  'net.entropy': { cs: 'Entropie', en: 'Entropy' },
  'net.service_restarts': {
    cs: 'Zmínky o startu služeb v logu routeru:',
    en: 'Service start mentions in the router log:',
  },
  'net.service_restarts_note': {
    cs: 'Řádky se slovem „start“ v kruhovém bufferu logu. Počítá se i start při bootu, nejsou to restarty.',
    en: 'Lines with the word "start" in the log ring buffer. A start at boot counts too, these are not restarts.',
  },
  'net.dns_latency': { cs: 'Latence dotazu', en: 'Query latency' },
  'net.oom_kills': { cs: 'OOM kills (od startu)', en: 'OOM kills (since boot)' },
  'net.tailscale_peers': { cs: '{n} {n:peer|peery|peerů}', en: '{n} {n:peer|peers}' },
  'net.ups_battery': { cs: 'baterie {n} %', en: 'battery {n} %' },
  'net.boot_time': { cs: 'Systém běží od', en: 'System up since' },
  'net.usb_devices': { cs: 'USB zařízení', en: 'USB devices' },
  // Rows of release 0.1.7 that are not mapped metrics: the router's own
  // resolver (G41) and what the agent's minute run cost (G42).
  'net.dns_engine': { cs: 'Resolver', en: 'Resolver' },
  'net.dns_resolver': { cs: 'DNS resolver', en: 'DNS resolver' },
  'net.dns_resolver_answers': { cs: 'Odpovídá', en: 'Answers' },
  'net.dns_resolver_silent': { cs: 'Neodpovídá', en: 'Does not answer' },
  'net.agent_run': { cs: 'Doba běhu agenta', en: 'Agent run time' },
  'net.agent_run_ms_unit': { cs: '{ms} ms', en: '{ms} ms' },
  'net.agent_run_s_unit': { cs: '{s} s', en: '{s} s' },
  'net.agent_prev_total': { cs: 'předchozí běh i s odesláním {prev}', en: 'previous run incl. its upload {prev}' },
  // Agent 0.1.9: the CPU time of that previous run, and runs killed after 300 s.
  'net.agent_prev_cpu': { cs: 'CPU {cpu}', en: 'CPU {cpu}' },
  'net.agent_prev_cpu_alone': { cs: 'CPU předchozího běhu {cpu}', en: "previous run's CPU {cpu}" },
  'net.agent_skipped': { cs: 'Vynechané běhy za 24 h', en: 'Skipped runs in 24 h' },
  'net.agent_skipped_lock': { cs: '{n}× předchozí běh ještě běžel', en: '{n}× the previous run was still going' },
  'net.agent_skipped_post': { cs: '{n}× se nepodařilo odeslat', en: '{n}× the upload failed' },
  'net.agent_skipped_killed': {
    cs: '{n}× běh visel 5 min a byl ukončen',
    en: '{n}× a run hung for 5 min and was stopped',
  },
  'net.agent_reports': { cs: 'Hlášení za 24 h', en: 'Reports in 24 h' },
  'net.agent_reports_value': {
    cs: '{received} z {expected} minut ({pct} %)',
    en: '{received} of {expected} minutes ({pct} %)',
  },
  'net.just_now': { cs: 'před chvílí', en: 'just now' },
  'net.lte_backup_state': { cs: 'Stav zálohy', en: 'Backup state' },
  'net.port_speed': { cs: 'Rychlost portu', en: 'Port speed' },
  'net.vpn_title': { cs: 'VPN', en: 'VPN' },
  'net.wan_internet': { cs: 'Ping ven přes WAN', en: 'Ping out over the WAN' },
  'net.wan_internet_fail': { cs: 'neodpovídá', en: 'no answer' },
  'net.wan_internet_never': { cs: 'zatím nikdy neodpověděl', en: 'has never answered yet' },
  'net.wan_internet_ok': { cs: 'odpovídá', en: 'answers' },
  'infra.unreachable_title': {
    cs: 'Tento cíl není z hostingu dosažitelný',
    en: 'This target is not reachable from the hosting',
  },
  'infra.unreachable_desc': {
    cs: 'Cíl je v privátní síti nebo je to jen jméno stroje, takže kontrola z hostingu vždy selže a hlásí výpadek, který není. Převeďte monitor na kontrolu agentem, ten ověří běžící proces přímo na stroji.',
    en: 'The target is on a private network or is only the name of a machine, so the check from the hosting always fails and reports an outage that is not there. Convert the monitor to an agent-side check, the agent verifies the running process on the machine itself.',
  },
  'infra.unreachable_prompt': {
    cs: 'Název procesu, který má agent kontrolovat (např. kresd, openvpn, mosquitto):',
    en: 'Process name for the agent to check (e.g. kresd, openvpn, mosquitto):',
  },
  'infra.unreachable_convert': { cs: 'Převést na kontrolu agentem', en: 'Convert to agent-side check' },
  'infra.agent_detected_short': { cs: 'Agent rozpoznán a aktivní', en: 'Agent detected and active' },
  'infra.agent_update_available': { cs: 'K dispozici v{ver}', en: 'v{ver} available' },
  'infra.agent_update_hint': {
    cs: 'Agent se aktualizuje sám, pokud má v agent.cfg AUTO_UPDATE="1" (nebo jednorázově příkazem --update). Jinak stáhněte novou verzi ručně.',
    en: 'The agent updates itself when agent.cfg has AUTO_UPDATE="1" (or one-off via --update). Otherwise download the new version manually.',
  },
  'discovery.import_agent_btn': { cs: 'Sledovat přes agenta', en: 'Monitor via agent' },
  'discovery.agent_mode_hint': {
    cs: 'Z hostingu se tahle služba zkontrolovat nedá. Podle procesu nebo portu ji hlídá agent přímo na stroji.',
    en: 'This service cannot be checked from the hosting. The agent watches its process or port on the machine itself.',
  },
  'discovery.agent_took_over': {
    cs: '{name}: z hostingu se na službu nejde připojit, takže ji hlídá agent přímo na stroji.',
    en: '{name}: the hosting cannot connect to the service, so the agent watches it on the machine itself.',
  },
  'discovery.process_hint': {
    cs: 'Proces, který bude agent na stroji hlídat',
    en: 'Process the agent will watch on the machine',
  },
  'discovery.group_count': {
    cs: '{count} {count:zatím nesledovaná služba|zatím nesledované služby|zatím nesledovaných služeb}',
    en: '{count} {count:service|services} not yet monitored',
  },
  'discovery.load_failed': {
    cs: 'Objevené služby se nepodařilo načíst.',
    en: 'Could not load the discovered services.',
  },
  'header.mark_all_read': { cs: 'Označit vše jako přečtené', en: 'Mark all as read' },
  'header.mark_read_failed': {
    cs: 'Označení jako přečtené se nepodařilo uložit.',
    en: 'Marking as read could not be saved.',
  },
  'settings.logo_upload_btn': {
    cs: '📤 Nahrát logo (PNG/JPG/WebP, max 2 MB)',
    en: '📤 Upload logo (PNG/JPG/WebP, max 2 MB)',
  },
  'settings.logo_uploading': { cs: 'Nahrávám…', en: 'Uploading…' },
  'settings.logo_upload_failed': { cs: 'Nahrání loga selhalo.', en: 'Logo upload failed.' },
  'settings.logo_preview_alt': { cs: 'Náhled loga', en: 'Logo preview' },
  'settings.logo_upload_hint': {
    cs: 'Nahrané logo se uloží do /status/uploads/ a adresa se vyplní automaticky. SVG nejde nahrát (může nést skripty) — na SVG vložte URL ručně, např. /status/assets/bk-logo.svg.',
    en: 'The uploaded logo is stored in /status/uploads/ and the URL fills in automatically. SVG cannot be uploaded (it can carry scripts) — paste an SVG URL manually instead, e.g. /status/assets/bk-logo.svg.',
  },
  'sidebar.custom_links': { cs: 'Vlastní odkazy', en: 'Custom links' },
  'asset.temperature': { cs: 'Teplota', en: 'Temperature' },
  // The CPU tile shows the all-core average; on a router one core forwards
  // the packets and the average hides it (gap item, WAN 3.6).
  'asset.cpu_core_hint': { cs: 'nejvytíženější jádro {core}: {pct} %', en: 'busiest core {core}: {pct} %' },
  'asset.cpu_core_hint_anon': { cs: 'nejvytíženější jádro: {pct} %', en: 'busiest core: {pct} %' },
  'asset.ra_restart_wan': { cs: 'Restart WAN', en: 'Restart WAN' },
  'asset.ra_restart_wireguard': { cs: 'Restart WireGuard', en: 'Restart WireGuard' },
  'asset.ra_reboot_router': { cs: 'Restartovat router', en: 'Reboot router' },
  'asset.ra_renew_dhcp': { cs: 'Obnovit DHCP', en: 'Renew DHCP' },
  'asset.ra_restart_service': { cs: 'Restartovat službu…', en: 'Restart service…' },
  'asset.ra_reconnect_pppoe': { cs: 'Reconnect PPPoE', en: 'Reconnect PPPoE' },
  'asset.ra_service_prompt': {
    cs: 'Název služby k restartu (např. kresd, nginx):',
    en: 'Service name to restart (e.g. kresd, nginx):',
  },
  'asset.ra_service_invalid': {
    cs: 'Neplatný název služby (povolené znaky: písmena, číslice, _.@-).',
    en: 'Invalid service name (allowed: letters, digits, _.@-).',
  },
  'asset.ra_reboot_confirm': {
    cs: 'Opravdu restartovat celý router? Bude chvíli nedostupný.',
    en: 'Really reboot the whole router? It will be unavailable for a while.',
  },
  'asset.ra_queued': {
    cs: 'Akce zařazena do fronty — agent ji provede při příštím reportu (do ~1 min). Výsledek uvidíte v systémové časové ose.',
    en: 'Action queued — the agent runs it on its next report (within ~1 min). The result shows up in the system timeline.',
  },
  'asset.ra_failed': { cs: 'Akci se nepodařilo zařadit.', en: 'Failed to queue the action.' },
  'asset.ra_working': { cs: 'Zařazuji…', en: 'Queueing…' },
  'chart_card.delta_title': {
    cs: 'Změna průměru proti stejně dlouhému předchozímu období',
    en: 'Change of the average against the previous period of the same length',
  },
  'footer.api_unreachable': { cs: 'Nedostupné', en: 'Unreachable' },
  'heatmap.caption': {
    cs: 'Denní dostupnost monitorů za posledních {days} dní',
    en: 'Daily monitor availability over the last {days} days',
  },

  // Timeline
  'timeline.no_events': { cs: 'Žádné události.', en: 'No events.' },
  'timeline.method_label': { cs: 'Metoda / test:', en: 'Method / Test:' },
  'timeline.node_label': { cs: 'Uzel:', en: 'Node:' },

  // Chart Card
  'chart_card.days_to_full': { cs: 'Plno za {days} {days:den|dny|dní}', en: 'Full in {days} {days:day|days}' },
  'chart_card.no_data': { cs: 'Pro tuto metriku nejsou data', en: 'No data for this metric' },

  // Audit Log

  'infra.service_profiles_title': {
    cs: 'Oblasti tipů a zjištění:',
    en: 'Areas of Tips and Findings (Service Profiles):',
  },
  'infra.service_profiles_desc': {
    cs: 'Řídí, pro které oblasti se počítají tipy a zjištění. Rozložení stránek v /app nemění. Když nezaškrtnete nic, platí doporučené položky.',
    en: 'Sets which areas the tips and findings cover. It does not change the layout of /app. With nothing ticked, the recommended items apply.',
  },
  'infra.cert_check_label': { cs: 'Ověřovat certifikát', en: 'Check the certificate' },
  'infra.cert_check_hint': {
    cs: 'Upozorní na certifikát, přes který prohlížeč nepustí. Vypněte u webu, který má vlastní certifikát schválně, třeba v domácí síti. Konec platnosti se hlídá dál.',
    en: 'Tells about a certificate a browser would not let anyone past. Switch it off for a website that has its own certificate on purpose, for example in a home network. The end of its validity is watched either way.',
  },
  'infra.body_keyword_placeholder': { cs: 'Např. Kontakt', en: 'e.g. Contact' },
  'infra.last_report': { cs: 'Poslední report:', en: 'Last report:' },
  'infra.agent_connected_badge': { cs: 'Agent připojen ✅', en: 'Agent Connected ✅' },
  'infra.monitored_processes_placeholder': { cs: 'Např. ts3server, nginx, mysql', en: 'e.g. ts3server, nginx, mysql' },
  'infra.maintenance_desc_placeholder': { cs: 'Např. Aktualizace kernelu...', en: 'e.g. Kernel update...' },
  'infra.password_saved_placeholder': {
    cs: '•••••••• (uloženo, necháte-li prázdné, zůstane beze změny)',
    en: '•••••••• (saved, leave blank to keep unchanged)',
  },
  'infra.password_goes': { cs: 'Odebere se uložením.', en: 'Saving removes it.' },
  'infra.password_keep': { cs: 'Ponechat uložené heslo', en: 'Keep the saved password' },
  'infra.password_remove': { cs: 'Odebrat uložené heslo', en: 'Remove the saved password' },
  'agent_install.download': { cs: 'Stáhněte agenta', en: 'Download the agent' },
  'agent_install.config': {
    cs: 'Vytvořte konfiguraci s adresou serveru a klíčem',
    en: 'Create the config with the server address and key',
  },
  'agent_install.config_next_to_script': {
    cs: 'Soubor musí ležet ve stejné složce jako skript.',
    en: 'The file must sit in the same folder as the script.',
  },
  'agent_install.test': {
    cs: 'Spusťte agenta ručně a zkontrolujte výpis',
    en: 'Run the agent by hand and check its output',
  },
  'agent_install.openwrt_fetch': {
    cs: 'Když wget neumí HTTPS, použijte uclient-fetch se stejnými parametry.',
    en: 'If wget cannot do HTTPS, use uclient-fetch with the same arguments.',
  },
  'agent_install.first_run': {
    cs: 'První běh ještě nezná vytížení CPU, to agent změří až při dalším spuštění.',
    en: 'The first run does not know the CPU load yet, the agent measures it on the next run.',
  },
  'agent_install.cron_minute': {
    cs: 'Zařaďte agenta do cronu, jednou za minutu',
    en: 'Add the agent to cron, once a minute',
  },
  'agent_install.cron_check': {
    cs: 'Ověřte, že je agent naplánovaný a odesílá',
    en: 'Check that the agent is scheduled and reporting',
  },
  'agent_install.cron_check_note': {
    cs: 'První řádek musí vypsat plánovací záznam. Do minuty pak monitor v aplikaci přestane hlásit, že agent mlčí.',
    en: 'The first line must print the schedule entry. Within a minute the monitor in the app stops reporting a silent agent.',
  },
  'agent_install.wifi6e': {
    cs: 'Volitelně: podpora Wi-Fi 6E u klientů',
    en: 'Optional: Wi-Fi 6E support of the clients',
  },
  'agent_install.wifi6e_note': {
    cs: 'Bez tohoto balíčku agent nezjistí, kteří klienti umí 6 GHz.',
    en: 'Without this package the agent cannot tell which clients support 6 GHz.',
  },
  'agent_install.cron_five': {
    cs: 'Zařaďte agenta do cronu, jednou za pět minut',
    en: 'Add the agent to cron, every five minutes',
  },
  'agent_install.task': {
    cs: 'Naplánujte spouštění každých pět minut (PowerShell jako správce)',
    en: 'Schedule a run every five minutes (PowerShell as administrator)',
  },
  'agent_install.docker_env': {
    cs: 'Doplňte adresu serveru a klíč do docker-compose.agent.yml',
    en: 'Fill the server address and key into docker-compose.agent.yml',
  },
  'agent_install.docker_run': { cs: 'Spusťte kontejner', en: 'Start the container' },
  'agent_install.docker_logs': { cs: 'Zkontrolujte výpis kontejneru', en: 'Check the container output' },
  'agent_install.load_error': {
    cs: 'Údaje pro instalaci se nepodařilo načíst.',
    en: 'The install details could not be loaded.',
  },
  'agent_install.loading': { cs: 'Načítám klíč a adresy pro instalaci…', en: 'Loading the key and install addresses…' },
  'agent_install.platform_shell': { cs: 'Linux, Bash', en: 'Linux, Bash' },
  'agent_install.platform_python': { cs: 'Linux, Python 3', en: 'Linux, Python 3' },
  'agent_install.platform': { cs: 'Systém', en: 'System' },
  'agent_install.key_hint': {
    cs: 'Klíč agenta najdete v nastavení monitoru, záložka Rozšíření a agent. V příkazech jím nahraďte {placeholder}.',
    en: 'The agent key is in the monitor settings, Advanced & Agent tab. Replace {placeholder} with it in the commands.',
  },
  'infra.archived_load_error': {
    cs: 'Seznam archivovaných monitorů se nepodařilo načíst.',
    en: 'The archived monitors could not be loaded.',
  },
  'infra.restore_failed': { cs: 'Obnovení z archivu se nepodařilo.', en: 'Restoring from the archive failed.' },
  'infra.install_after_save': {
    cs: 'Klíč agenta vznikne při uložení monitoru. Po uložení se tu zobrazí celý postup instalace i s klíčem.',
    en: 'The agent key is created when the monitor is saved. After saving, the full install steps with the key appear here.',
  },
  'infra.vps_install_title': { cs: 'Instalace agenta na server', en: 'Installing the agent on the server' },
  'infra.archive_hint': {
    cs: 'Monitor zůstane i s historií, ale zmizí ze seznamů a přehledů, přestane se kontrolovat, nepošle žádné upozornění a jeho agent se odmítne. Obnovit ho jde kdykoli.',
    en: 'The monitor keeps its history but leaves every list and overview, stops being checked, sends no alerts and its agent is refused. It can be restored at any time.',
  },
  'infra.archive_confirm': {
    cs: 'Archivovat tento monitor? Zůstane i s historií, ale zmizí ze seznamů, přestane se kontrolovat a nebude posílat upozornění. Otevřené incidenty se uzavřou. Obnovit ho jde kdykoli.',
    en: 'Archive this monitor? It keeps its history but leaves every list, stops being checked and sends no alerts. Open incidents are closed. It can be restored at any time.',
  },
  'infra.archive_failed': { cs: 'Archivace se nepodařila.', en: 'Archiving failed.' },
  'infra.archive_btn': { cs: 'Archivovat', en: 'Archive' },
  'infra.archived_title': { cs: 'Archivované monitory ({count})', en: 'Archived monitors ({count})' },
  'infra.archived_hint': {
    cs: 'Archivované monitory se nekontrolují, neposílají upozornění a nejsou v žádném přehledu. Jejich historie zůstává k nahlédnutí.',
    en: 'Archived monitors are not checked, send no alerts and appear in no overview. Their history stays readable.',
  },
  'infra.archived_at': { cs: 'archivováno {when}', en: 'archived {when}' },
  'infra.archived_history': { cs: 'Historie', en: 'History' },
  'infra.archived_restore': { cs: 'Obnovit', en: 'Restore' },
  'asset.ra_setup_title': {
    cs: 'Vzdálené akce jsou pro tento router vypnuté. Zapnete je v nastavení monitoru, záložka Rozšíření a agent.',
    en: 'Remote Actions are off for this router. Switch them on in the monitor settings, Advanced & Agent tab.',
  },
  'asset.ra_setup': { cs: 'Nastavit vzdálené akce', en: 'Set up Remote Actions' },
  'asset.tl_monitor_archived': { cs: 'Monitor archivován', en: 'Monitor archived' },
  'asset.tl_monitor_restored': { cs: 'Monitor obnoven z archivu', en: 'Monitor restored from the archive' },
  'asset.archived_title_when': { cs: 'Archivováno {when}.', en: 'Archived {when}.' },
  'asset.archived_title': { cs: 'Archivovaný monitor.', en: 'Archived monitor.' },
  'asset.archived_desc': {
    cs: 'Nekontroluje se, neposílá upozornění a hlášení jeho agenta se odmítají. Historie zůstává k nahlédnutí.',
    en: 'It is not checked, sends no alerts and its agent reports are refused. Its history stays readable.',
  },
  'asset.archived_restoring': { cs: 'Obnovuji…', en: 'Restoring…' },
  'asset.archived_restore': { cs: 'Obnovit z archivu', en: 'Restore from the archive' },
  'asset.actions_menu': { cs: 'Akce zařízení', en: 'Device actions' },
  'asset.check_log_open': { cs: 'Otevřít protokol kontrol →', en: 'Open the check log →' },
  'asset.device_uptime': { cs: 'Uptime zařízení', en: 'Device uptime' },
  'asset.flat_title': { cs: 'Beze změny v tomto období', en: 'Unchanged in this period' },
  'asset.flat_value': { cs: '{value}, beze změny', en: '{value}, unchanged' },
  'asset.online_for': { cs: 'Online nepřetržitě', en: 'Online without a break' },
  'asset.router_storage_desc': {
    cs: 'Disky, oddíly a jejich zdraví podle dat od agenta.',
    en: 'Disks, partitions and their health as the agent reports them.',
  },
  'asset.state_lasts': { cs: '{state} trvá', en: '{state} for' },
  'asset.summary_failed': { cs: 'Souhrn stavu se nepodařilo načíst.', en: 'The status summary could not be loaded.' },
  'asset.summary_loading': { cs: 'Načítám souhrn stavu…', en: 'Loading the status summary…' },
  'asset.tab_storage': { cs: 'Úložiště', en: 'Storage' },
  'uaudit.monitor_restored': { cs: 'Monitor obnoven z archivu', en: 'Monitor restored' },
  'uaudit.agent_key_viewed': { cs: 'Zobrazen klíč agenta', en: 'Agent key viewed' },
  'uaudit.metrics_token_generated': { cs: 'Nový token pro Prometheus', en: 'New Prometheus token' },
  'uaudit.incident_created': { cs: 'Incident založen', en: 'Incident created' },
  'uaudit.announcement_created': { cs: 'Oznámení zveřejněno', en: 'Announcement published' },
  'uaudit.announcement_updated': { cs: 'Oznámení upraveno', en: 'Announcement updated' },
  'uaudit.announcement_ended': { cs: 'Oznámení ukončeno', en: 'Announcement ended' },
  'uaudit.heartbeat_token_regenerated': { cs: 'Nový token heartbeatu', en: 'New heartbeat token' },
  'uaudit.annotation_deleted': { cs: 'Poznámka v grafu smazána', en: 'Chart note deleted' },
  'uaudit.asset_deleted': { cs: 'Zařízení smazáno', en: 'Device deleted' },
  'uaudit.asset_renamed': { cs: 'Zařízení přejmenováno', en: 'Device renamed' },
  'uaudit.bulk_maintenance': { cs: 'Hromadná údržba', en: 'Bulk maintenance' },
  'uaudit.config_exported': { cs: 'Konfigurace exportována', en: 'Configuration exported' },
  'uaudit.digest_sent': { cs: 'Digest odeslán', en: 'Digest sent' },
  'uaudit.incident_ack': { cs: 'Incident převzat', en: 'Incident acknowledged' },
  'uaudit.incident_deleted': { cs: 'Incident smazán', en: 'Incident deleted' },
  'uaudit.incident_note': { cs: 'Zpráva k incidentu', en: 'Incident message' },
  'uaudit.incident_postmortem': { cs: 'Postmortem incidentu', en: 'Incident postmortem' },
  'uaudit.incident_resolve': { cs: 'Incident uzavřen', en: 'Incident resolved' },
  'uaudit.incident_updated': { cs: 'Incident upraven', en: 'Incident updated' },
  'uaudit.location_redetected': { cs: 'Lokace znovu zjištěna', en: 'Location detected again' },
  'uaudit.maintenance_off': { cs: 'Údržba vypnuta', en: 'Maintenance off' },
  'uaudit.maintenance_on': { cs: 'Údržba zapnuta', en: 'Maintenance on' },
  'uaudit.monitor_history_cleared': { cs: 'Historie monitoru vymazána', en: 'Monitor history cleared' },
  'uaudit.monitor_maintenance_toggled': { cs: 'Přepnuta údržba monitoru', en: 'Monitor maintenance toggled' },
  'uaudit.monitor_notif_toggled': { cs: 'Přepnuty notifikace monitoru', en: 'Monitor notifications toggled' },
  'uaudit.oauth_linked': { cs: 'OAuth propojen', en: 'OAuth linked' },
  'uaudit.password_set_via_link': { cs: 'Heslo nastaveno přes odkaz', en: 'Password set via link' },
  'uaudit.preset_created': { cs: 'Preset vytvořen', en: 'Preset created' },
  'uaudit.preset_deleted': { cs: 'Preset smazán', en: 'Preset deleted' },
  'uaudit.preset_updated': { cs: 'Preset upraven', en: 'Preset updated' },
  'uaudit.public_subscriber_deleted': { cs: 'Veřejný odběratel smazán', en: 'Public subscriber deleted' },
  'uaudit.remote_action_triggered': { cs: 'Vzdálená akce zařazena', en: 'Remote action queued' },
  'uaudit.router_rec_mute': { cs: 'Doporučení ztlumeno', en: 'Recommendation muted' },
  'uaudit.router_rec_unmute': { cs: 'Ztlumení doporučení zrušeno', en: 'Recommendation unmuted' },
  'uaudit.setting_changed': { cs: 'Změněno nastavení', en: 'Setting changed' },
  'uaudit.status_page_created': { cs: 'Stavová stránka vytvořena', en: 'Status page created' },
  'uaudit.status_page_deleted': { cs: 'Stavová stránka smazána', en: 'Status page deleted' },
  'uaudit.status_page_updated': { cs: 'Stavová stránka upravena', en: 'Status page updated' },
  'uaudit.subscriptions_updated': { cs: 'Odběry upraveny', en: 'Subscriptions updated' },
  'uaudit.test_email_sent': { cs: 'Testovací e-mail odeslán', en: 'Test e-mail sent' },
  'uaudit.test_notification': { cs: 'Testovací notifikace', en: 'Test notification' },
  'uaudit.totp_disabled': { cs: '2FA vypnuto', en: '2FA disabled' },
  'uaudit.totp_enabled': { cs: '2FA zapnuto', en: '2FA enabled' },
  'uaudit.wan_plan_saved': { cs: 'Uložen tarif WAN', en: 'WAN plan saved' },
  'uaudit.hosting_link_saved': { cs: 'Uloženo propojení s panelem hostingu', en: 'Hosting panel link saved' },
  'uaudit.hosting_link_deleted': { cs: 'Odebráno propojení s panelem hostingu', en: 'Hosting panel link removed' },
  'uaudit.hosting_auto_started': {
    cs: 'Automatický příkaz k zapnutí serveru',
    en: 'Automatic command to switch the server on',
  },
  'uaudit.hosting_auto_start_on': {
    cs: 'Povoleno automatické zapínání serveru',
    en: 'Automatic start of the server allowed',
  },
  'uaudit.hosting_auto_start_off': {
    cs: 'Zakázáno automatické zapínání serveru',
    en: 'Automatic start of the server forbidden',
  },
  'uaudit.hosting_start_allowed': {
    cs: 'Uživateli povoleno zapnutí serveru',
    en: 'A user allowed to switch the server on',
  },
  'uaudit.hosting_start_forbidden': {
    cs: 'Uživateli zakázáno zapnutí serveru',
    en: 'A user forbidden to switch the server on',
  },
  'uaudit.domain_saved': { cs: 'Uložen konec registrace domény', en: 'End of a domain registration saved' },
  'uaudit.wan_restart_automatic': { cs: 'Automatický restart WAN', en: 'Automatic WAN restart' },
  'uaudit.wan_restart_on': { cs: 'Povolen automatický restart WAN', en: 'Automatic WAN restart allowed' },
  'uaudit.wan_restart_off': { cs: 'Zakázán automatický restart WAN', en: 'Automatic WAN restart disallowed' },
  'uaudit.service_restart_requested': { cs: 'Pokyn k restartu služby', en: 'Service restart requested' },
  'uaudit.service_restart_automatic': { cs: 'Automatický restart služby', en: 'Automatic service restart' },
  'uaudit.service_restart_on': { cs: 'Povolen automatický restart služby', en: 'Automatic service restart allowed' },
  'uaudit.service_restart_off': {
    cs: 'Zakázán automatický restart služby',
    en: 'Automatic service restart disallowed',
  },
  'uaudit.wizard_completed': { cs: 'Průvodce dokončen', en: 'Setup wizard completed' },
  'uaudit.wizard_step_completed': { cs: 'Krok průvodce dokončen', en: 'Setup wizard step completed' },
  'uaudit.email_changed': { cs: 'E-mail změněn', en: 'E-mail changed' },
  'infra.delete_monitor_btn': { cs: 'Smazat monitor', en: 'Delete Monitor' },
  'infra.delete_confirm': {
    cs: 'Opravdu smazat tento monitor včetně celé jeho historie měření? Akce je nevratná.',
    en: 'Really delete this monitor including its entire measurement history? This cannot be undone.',
  },
  'infra.delete_failed': { cs: 'Smazání monitoru selhalo.', en: 'Failed to delete the monitor.' },
  'infra.empty_hint': {
    cs: 'Přidejte web, herní server nebo zařízení s agentem - kontrola se spustí při dalším běhu cronu.',
    en: 'Add a website, a game server or a device with an agent - the check runs on the next cron run.',
  },
  'infra.empty_title': { cs: 'Zatím tu není žádný monitor', en: 'No monitors yet' },
  'infra.empty_viewer': {
    cs: 'Které monitory uvidíte, nastaví správce.',
    en: 'An administrator sets which monitors you can see.',
  },
  'infra.filter_empty': { cs: 'Filtru neodpovídá žádný monitor.', en: 'No monitor matches the filter.' },
  'infra.in_state': { cs: 've stavu {time}', en: 'in this state for {time}' },
  'infra.more_services': { cs: 'a další ({n})', en: 'and more ({n})' },
  'infra.server_label': { cs: 'Na kterém serveru běží', en: 'Which server it runs on' },
  'infra.server_none': { cs: 'Na žádném z nich', en: 'None of these' },
  'infra.server_hint': {
    cs: 'Monitor se zařadí pod něj a uvidíte u něj i výpadek toho serveru.',
    en: 'The monitor is listed under it, and an outage of that server is shown with it too.',
  },
  'infra.server_agent_hint': {
    cs: 'Službu hlídá agent na tom serveru.',
    en: 'The agent on that server looks after the service.',
  },
  'server.on_server': { cs: 'Na serveru', en: 'On server' },
  'server.on_router': { cs: 'Na routeru', en: 'On router' },
  'server.at_server': { cs: 'na serveru {name}', en: 'on server {name}' },
  'server.at_router': { cs: 'na routeru {name}', en: 'on router {name}' },
  'server.services_server': { cs: 'Služby na tomto serveru', en: 'Services on this server' },
  'server.services_router': { cs: 'Služby na tomto routeru', en: 'Services on this router' },
  'server.heard': { cs: 'ozval se {time}', en: 'last heard {time}' },
  'server.agent_silent': {
    cs: 'něco na něm odpovídá, ale jeho agent mlčí',
    en: 'something on it answers, but its agent is silent',
  },
  'server.quiet': { cs: 'neozval se už {time}', en: 'not heard for {time}' },
  'server.down': { cs: 'má výpadek už {time}', en: 'down for {time}' },
  'server.maintenance': { cs: 'má údržbu', en: 'under maintenance' },
  'server.paused': { cs: 'jeho sledování je pozastavené', en: 'its monitoring is paused' },
  'server.new': { cs: 'zatím se neohlásil', en: 'has not reported yet' },
  'dashboard.monitors_load_error': {
    cs: 'Seznam monitorů se nepodařilo načíst.',
    en: 'Failed to load the monitor list.',
  },
  'dashboard.uptime_load_error': { cs: 'Chyba při načítání denní dostupnosti.', en: 'Error loading daily uptime.' },
  'dashboard.col_in_state': { cs: 'Ve stavu', en: 'In state' },
  'dashboard.first_run_title': { cs: 'Zatím nic nesledujete', en: 'Nothing is monitored yet' },
  'dashboard.first_run_hint': {
    cs: 'Přidejte web, server nebo herní službu, nebo připojte router. Přehled se naplní po první kontrole.',
    en: 'Add a website, a server or a game service, or connect a router. The overview fills in after the first check.',
  },
  'dashboard.first_run_add': { cs: 'Přidat první monitor', en: 'Add your first monitor' },
  'dashboard.first_run_router': { cs: 'Připojit router', en: 'Connect a router' },
  'dashboard.history_all_clean': {
    cs: 'Všech {n}: {days} dní bez výpadku',
    en: 'All {n}: {days} days without an outage',
  },
  'dashboard.history_more_one': {
    cs: '{n} další: {days} dní bez výpadku',
    en: '{n} more: {days} days without an outage',
  },
  'dashboard.history_more_few': {
    cs: '{n} další: {days} dní bez výpadku',
    en: '{n} more: {days} days without an outage',
  },
  'dashboard.history_more_other': {
    cs: '{n} dalších: {days} dní bez výpadku',
    en: '{n} more: {days} days without an outage',
  },
  'dashboard.history_more_problems': { cs: 'Další se zhoršenými dny: {n}', en: 'More with bad days: {n}' },
  'incidents.save_btn': { cs: 'Uložit incident', en: 'Save Incident' },
  'checklog.subtitle': {
    cs: 'Výsledky jednotlivých kontrol, nejnovější první. Otevírá se na změnách - výpadcích, zhoršeních a obnoveních. Běžné úspěšné kontroly jsou pod „Vše“.',
    en: 'The result of each check, newest first. It opens on the changes - outages, degradations and recoveries. Routine passing checks are under "All".',
  },
  'checklog.all_monitors': { cs: 'Všechny monitory', en: 'All monitors' },
  'checklog.loading': { cs: 'Načítám protokol kontrol…', en: 'Loading the check log…' },
  'checklog.load_failed': {
    cs: 'Protokol kontrol se nepodařilo načíst ({error}). Co kontroly zjistily, teď nevíme.',
    en: 'The check log could not be loaded ({error}). What the checks found is unknown right now.',
  },
  'checklog.window': {
    cs: 'Nejnovější kontroly a starší selhání, celkem {n}. Dostupnost za delší období je v SLA výkazu.',
    en: 'The newest checks and older failures, {n} in all. Availability over longer periods is in the SLA report.',
  },
  'checklog.to_sla': { cs: 'SLA výkaz', en: 'SLA report' },
  'checklog.down': { cs: 'Výpadek', en: 'Down' },
  'checklog.recovered': { cs: 'Obnoveno', en: 'Recovered' },
  'checklog.ok': { cs: 'Kontrola v pořádku', en: 'Check passed' },
  'checklog.duration': { cs: ' (trvání {d})', en: ' (lasted {d})' },
  'websites.save_btn': { cs: 'Uložit a spustit monitoring', en: 'Save & Start Monitoring' },
  'websites.guest_notice': {
    cs: 'Přehled stavu webů je veřejně přístupný. Pro přidávání nových domén se prosím přihlaste.',
    en: 'The website status overview is public. Sign in to add new domains.',
  },
  'websites.http_code': { cs: 'HTTP kód', en: 'HTTP code' },
  'websites.http_code_at': { cs: 'Zaznamenáno {time}', en: 'Recorded {time}' },
  'websites.http_code_none': {
    cs: 'Poslední kontrola žádný kód nezaznamenala',
    en: 'The latest check recorded no code',
  },
  'websites.overview_failed': {
    cs: 'SLA a HTTP kódy se nepodařilo načíst ({error}). Stav webů níže je aktuální.',
    en: 'Could not load SLA and HTTP codes ({error}). The site status below is current.',
  },
  'websites.page_subtitle': {
    cs: 'Dostupnost, HTTP odpověď, SSL certifikát a SLA každého sledovaného webu a HTTP/HTTPS API.',
    en: 'Availability, HTTP answer, SSL certificate and SLA of every monitored website and HTTP/HTTPS API.',
  },
  'websites.ssl_expiring_soon': {
    cs: '{count} {count:certifikát|certifikáty|certifikátů} vyprší do {days} {days:dne|dnů|dnů}',
    en: '{count} {count:certificate expires|certificates expire} within {days} {days:day|days}',
  },

  // Footer
  'footer.docs': { cs: 'Dokumentace', en: 'Documentation' },
  'footer.support': { cs: 'Podpora a kontakt', en: 'Support & Contact' },
  'footer.docs_title': { cs: 'Dokumentace a nápověda', en: 'Documentation & Help' },
  'footer.docs_subtitle': {
    cs: 'Příručka k monitorování, API a instalačním agentům.',
    en: 'A guide to monitoring, the API, and installation agents.',
  },
  'footer.docs_section1_title': { cs: '1. Monitoring HTTP a SSL webů', en: '1. HTTP & SSL Website Monitoring' },
  'footer.docs_section1_desc': {
    cs: 'Systém pravidelně v 60s intervalu testuje dostupnost vašich webů, vyhodnocuje latenci odpovědi, HTTP stavové kódy a platnost SSL/TLS certifikátů.',
    en: 'The system tests your website availability every 60 seconds, evaluating response latency, HTTP status codes, and SSL/TLS certificate validity.',
  },
  'footer.docs_section2_title': { cs: '2. Instalace systémového agenta', en: '2. System Agent Installation' },
  'footer.docs_section2_desc_prefix': {
    cs: 'Pro měření CPU, RAM a zaplnění diskových oddílů na Linux/OpenWrt serverech použijte jednorázový instalační skript v sekci',
    en: 'To measure CPU, RAM, and disk partition usage on Linux/OpenWrt servers, use the one-line installation script in the',
  },
  'footer.docs_admins': { cs: 'jen pro správce', en: 'administrators only' },
  'footer.docs_section3_title': {
    cs: '3. Veřejné API a exportér pro Prometheus',
    en: '3. Public API & Prometheus Exporter',
  },
  'footer.close_docs': { cs: 'Zavřít dokumentaci', en: 'Close Documentation' },
  'footer.support_subtitle': {
    cs: 'Podpora pro monitorovací systém Blood Kings.',
    en: 'Support for the Blood Kings monitoring system.',
  },
  'footer.email_support': { cs: 'E-mailová podpora', en: 'Email Support' },
  'footer.discord_community': { cs: 'Komunita a bot na Discordu', en: 'Discord Community & Bot' },
  'footer.join_discord': { cs: 'Připojit se k Discordu', en: 'Join Discord' },

  // User Menu / App Shell
  'user_menu.login_title': { cs: 'Přihlásit se / nastavit', en: 'Log In / Setup' },
  'user_menu.logged_out': { cs: 'Nepřihlášen', en: 'Not Logged In' },
  'user_menu.please_login': { cs: 'Přihlaste se', en: 'Please Log In' },
  'user_menu.logout': { cs: 'Odhlásit se', en: 'Sign out' },
  'user_menu.logging_out': { cs: 'Odhlašuji…', en: 'Signing out…' },
  'user_menu.logout_error': { cs: 'Odhlášení se nepodařilo, zkuste to znovu.', en: 'Sign-out failed. Try again.' },
  'app_shell.close_nav': { cs: 'Zavřít navigaci', en: 'Close Navigation' },

  // Header
  'header.switch_light': { cs: 'Přepnout na světlý motiv', en: 'Switch to light theme' },
  'header.switch_dark': { cs: 'Přepnout na tmavý motiv', en: 'Switch to dark theme' },
  'header.notifications_aria': { cs: 'Upozornění', en: 'Notifications' },
  'header.all_ok': { cs: 'Vše OK', en: 'All OK' },
  'header.alerts_loading': { cs: 'Načítám upozornění...', en: 'Loading alerts...' },
  'header.alerts_failed': {
    cs: 'Upozornění se nepodařilo načíst. Stav uzlů teď není známý.',
    en: 'Could not load the alerts. The state of the nodes is unknown right now.',
  },
  'header.all_nodes_ok': {
    cs: 'Všechny monitorované uzly fungují bez závad.',
    en: 'All monitored nodes are running without issues.',
  },

  // Odchozi zpravy (outgoing message log)
  'outgoing.title': { cs: 'Odchozí zprávy', en: 'Outgoing messages' },
  'outgoing.subtitle': {
    cs: 'Co monitoring odeslal, kterým kanálem a jestli to odešlo. Obsah zpráv se neukládá.',
    en: 'What the monitoring sent, through which channel, and whether it went. Message bodies are not stored.',
  },
  'outgoing.loading': { cs: 'Načítám odchozí zprávy…', en: 'Loading outgoing messages…' },
  'outgoing.admin_only_title': { cs: 'Jen pro administrátora', en: 'Administrators only' },
  'outgoing.admin_only_desc': {
    cs: 'Protokol odchozích zpráv obsahuje adresy příjemců, proto je přístupný pouze účtům s rolí administrátor.',
    en: 'The outgoing message log names recipients, so it is available only to accounts with the administrator role.',
  },
  'outgoing.banner_title': {
    cs: 'Za posledních 24 hodin se nepodařilo odeslat {n} {n:zprávu|zprávy|zpráv}.',
    en: '{n} {n:message|messages} could not be delivered in the last 24 hours.',
  },
  'outgoing.banner_title_atleast': {
    cs: 'Za posledních 24 hodin se nepodařilo odeslat nejméně {n} {n:zprávu|zprávy|zpráv}.',
    en: 'At least {n} {n:message|messages} could not be delivered in the last 24 hours.',
  },
  'outgoing.banner_desc': {
    cs: 'Zpráva nedošla ke svému příjemci. Výpadek, o kterém takhle nepřišla výstraha, jste se nemuseli dozvědět vůbec.',
    en: 'A message never reached its recipient. An outage whose alert went this way may never have been noticed.',
  },
  'outgoing.held_title': {
    cs: 'Upozornění čekající na konec tichých hodin: {n}',
    en: 'Alerts waiting for the quiet hours to end: {n}',
  },
  'outgoing.held_until': { cs: 'do {time}', en: 'until {time}' },
  'outgoing.held_next': { cs: 'do příštího běhu kontrol', en: 'until the next round of checks' },
  'outgoing.stat_24h_sent': { cs: 'Odesláno za 24 h', en: 'Sent in 24 h' },
  'outgoing.stat_24h_unknown': { cs: 'Nepotvrzeno za 24 h', en: 'Unconfirmed in 24 h' },
  'outgoing.stat_24h_failed': { cs: 'Neodesláno za 24 h', en: 'Failed in 24 h' },
  'outgoing.stat_7d_failed': { cs: 'Neodesláno za 7 dní', en: 'Failed in 7 days' },
  'outgoing.filter_kind': { cs: 'Druh zprávy', en: 'Message kind' },
  'outgoing.filter_channel': { cs: 'Kanál', en: 'Channel' },
  'outgoing.filter_failed_only': { cs: 'Jen neodeslané a nepotvrzené', en: 'Failed or unconfirmed only' },
  'outgoing.filter_recipient': { cs: 'Příjemce', en: 'Recipient' },
  'outgoing.filter_recipient_ph': { cs: 'část adresy', en: 'part of the address' },
  'outgoing.filter_apply': { cs: 'Hledat', en: 'Search' },
  'outgoing.load_failed': {
    cs: 'Protokol odchozích zpráv se nepodařilo načíst: {err}',
    en: 'The outgoing message log could not be loaded: {err}',
  },
  'outgoing.empty': { cs: 'Zatím neodešla žádná zpráva.', en: 'Nothing has been sent yet.' },
  'outgoing.empty_hint': {
    cs: 'Záznam vzniká při každém pokusu o odeslání, včetně neúspěšných.',
    en: 'A row is written for every attempt, the failed ones included.',
  },
  'outgoing.empty_filtered': { cs: 'Tomuto filtru neodpovídá žádná zpráva.', en: 'No message matches this filter.' },
  'outgoing.col_time': { cs: 'ČAS', en: 'TIME' },
  'outgoing.col_kind': { cs: 'DRUH', en: 'KIND' },
  'outgoing.col_channel': { cs: 'KANÁL', en: 'CHANNEL' },
  'outgoing.col_recipient': { cs: 'PŘÍJEMCE', en: 'RECIPIENT' },
  'outgoing.col_subject': { cs: 'PŘEDMĚT', en: 'SUBJECT' },
  'outgoing.col_result': { cs: 'VÝSLEDEK', en: 'RESULT' },
  'outgoing.result_sent': { cs: 'Odesláno', en: 'Sent' },
  'outgoing.result_skipped': { cs: 'Neodesláno, nebylo co hlásit', en: 'Not sent, nothing to report' },
  'outgoing.channel_none': { cs: 'žádný kanál', en: 'no channel' },
  'outgoing.result_failed': { cs: 'Neodesláno', en: 'Not sent' },
  'outgoing.result_unknown': { cs: 'Nepotvrzeno', en: 'Unconfirmed' },
  'outgoing.no_reason_unknown': { cs: 'nikdo převzetí nepotvrdil', en: 'nobody confirmed it' },
  'outgoing.no_error_text': { cs: 'kanál zprávu nepřijal', en: 'the channel did not accept the message' },
  'outgoing.detail': { cs: 'Detail', en: 'Detail' },
  'outgoing.detail_method': { cs: 'ZPŮSOB ODESLÁNÍ', en: 'DELIVERY METHOD' },
  'outgoing.detail_reason': { cs: 'DŮVOD', en: 'REASON' },
  'outgoing.detail_reply': { cs: 'ODPOVĚĎ POSKYTOVATELE', en: 'PROVIDER REPLY' },
  'outgoing.detail_sent_means': {
    cs: 'Odesláno = poskytovatel převzetí potvrdil. Doručení do telefonu či schránky nepotvrzuje.',
    en: 'Sent = the provider confirmed it took the message. It does not confirm delivery to the phone or mailbox.',
  },
  'outgoing.detail_legacy': {
    cs: 'Záznam je starší než ukládání odpovědi poskytovatele: výsledek je odvozený z toho, zda kanál zprávu odmítl, a ze způsobu odeslání. Slova poskytovatele se u něj neuložila.',
    en: 'This row predates recording the provider’s reply: its result is derived from whether the channel refused the message and from how it was sent. The provider’s words were not kept.',
  },
  'outgoing.detail_monitor': { cs: 'MONITOR', en: 'MONITOR' },
  'outgoing.detail_monitors': { cs: 'MONITORY', en: 'MONITORS' },
  'outgoing.detail_status': { cs: 'STAV MONITORU', en: 'MONITOR STATE' },
  'outgoing.detail_no_body': {
    cs: 'Obsah zprávy se neukládá, protokol drží jen předmět a výsledek.',
    en: 'Message bodies are not stored, the log keeps the subject and the result only.',
  },
  'outgoing.loaded_count': {
    cs: '{n:Načtena|Načteny|Načteno} {n} {n:zpráva|zprávy|zpráv}.',
    en: '{n} {n:message|messages} loaded.',
  },
  'outgoing.load_more': { cs: 'Načíst starší', en: 'Load older' },
  'outgoing.more_failed': {
    cs: 'Starší zprávy se nepodařilo načíst: {err}',
    en: 'Older messages could not be loaded: {err}',
  },

  'outgoing.kind_alert': { cs: 'Změna stavu', en: 'Status change' },
  'outgoing.kind_alert_bad': { cs: 'Výstraha výpadku', en: 'Outage alert' },
  'outgoing.kind_alert_good': { cs: 'Obnovení', en: 'Recovery' },
  'outgoing.kind_alert_quiet': { cs: 'Po tichých hodinách', en: 'After quiet hours' },
  'outgoing.kind_daily_reminder': { cs: 'Denní připomínka', en: 'Daily reminder' },
  'outgoing.kind_digest': { cs: 'Souhrnný report', en: 'Digest report' },
  'outgoing.kind_digest_preview': { cs: 'Zkušební souhrn', en: 'Digest preview' },
  'outgoing.kind_invitation': { cs: 'Pozvánka', en: 'Invitation' },
  'outgoing.kind_password_reset': { cs: 'Nastavení hesla', en: 'Password set-up' },
  'outgoing.kind_subscriber_confirm': { cs: 'Potvrzení odběru', en: 'Subscription confirmation' },
  'outgoing.kind_subscriber_broadcast': { cs: 'Zpráva odběratelům', en: 'Subscriber broadcast' },
  'outgoing.kind_admin_notice': { cs: 'Upozornění administrátorům', en: 'Administrator notice' },
  'outgoing.kind_escalation': { cs: 'Eskalace nepřevzatého incidentu', en: 'Unacknowledged incident escalation' },
  'outgoing.kind_test': { cs: 'Testovací zpráva', en: 'Test message' },
  'outgoing.channel_escalation_webhook': { cs: 'Eskalační webhook', en: 'Escalation webhook' },
  'outgoing.method_smtp': { cs: 'ověřené SMTP', en: 'authenticated SMTP' },
  'outgoing.method_fallback': { cs: 'místní doručovatel', en: 'local mailer' },

  // Denni pripominka rozbitych veci + odkaz na protokol odchozich zprav
  'settings.reminder_title': { cs: 'Denní připomínka rozbitých věcí', en: 'Daily reminder of what is broken' },
  'settings.reminder_enabled_label': { cs: 'Posílat denní připomínku', en: 'Send a daily reminder' },
  'settings.reminder_enabled_hint': {
    cs: 'Výstraha odejde jen při změně stavu, takže dlouhý výpadek zůstane po první zprávě potichu. Připomínka se ozve každý den, dokud je něco rozbité — a jen tehdy. Když je všechno v pořádku, neodešle se nic.',
    en: 'An alert is sent only when a state changes, so a long outage goes quiet after the first message. The reminder speaks up every day while something is broken — and only then. When everything is fine, nothing is sent.',
  },
  'settings.reminder_hour_label': { cs: 'Hodina odeslání (0–23)', en: 'Hour of the day (0–23)' },
  'settings.reminder_hour_hint': {
    cs: 'Čas serveru. Připomínka odejde při prvním běhu cronu od této hodiny, nejvýš jednou denně. Výchozí 8:00.',
    en: 'Server time. The reminder goes out on the first cron run at or after this hour, at most once a day. Default 8:00.',
  },
  'settings.reminder_log_hint': {
    cs: 'Každé odeslání i rozhodnutí neposílat nic je vidět v protokolu odchozích zpráv.',
    en: 'Every send, and every decision not to send, is visible in the outgoing message log.',
  },
  'settings.outgoing_link_title': { cs: 'Protokol odchozích zpráv', en: 'Outgoing message log' },
  'settings.outgoing_link_desc': {
    cs: 'Kdy co odešlo, komu a jestli to kanál přijal — včetně neúspěchů. Odpoví na otázku „odešel ten e-mail?“.',
    en: 'When what was sent, to whom, and whether the channel accepted it — failures included. It answers "did that e-mail go out?".',
  },
  'settings.outgoing_link_btn': { cs: 'Otevřít protokol', en: 'Open the log' },
  'settings.channels_title': { cs: 'Kanály upozornění', en: 'Alert channels' },
  'settings.channels_desc': {
    cs: 'Kam odcházejí výstrahy. Kliknutím na kanál otevřete jeho nastavení.',
    en: 'Where alerts go. Click a channel to open its settings.',
  },
  'settings.channel_set': { cs: 'Nastaveno', en: 'Set up' },
  'settings.channel_unset': { cs: 'Nenastaveno', en: 'Not set up' },
  'settings.channel_default_mail': { cs: 'Výchozí PHP mail()', en: 'Default PHP mail()' },
  'settings.channel_test': { cs: 'Test', en: 'Test' },
  'settings.channel_test_ok': { cs: 'Test odeslán, kanál ho přijal.', en: 'Test sent, the channel accepted it.' },
  'settings.channel_test_failed': { cs: 'Test selhal.', en: 'Test failed.' },
  'settings.alert_rules_title': { cs: 'Kdy upozornit', en: 'When to alert' },
  'settings.agents_title': { cs: 'Agenti', en: 'Agents' },
  'settings.agent_token_hint': {
    cs: 'Prázdné = agenti se registrují cron klíčem.',
    en: 'Empty = agents register with the cron key.',
  },
  'settings.hint_more': { cs: 'Víc o tomto nastavení', en: 'More about this setting' },

  // 404 Not Found
  'not_found.badge': { cs: 'CHYBA 404 — STRÁNKA NENALEZENA', en: 'ERROR 404 — PAGE NOT FOUND' },
  'not_found.title': { cs: 'Požadovaná stránka neexistuje', en: 'The requested page does not exist' },
  'not_found.desc': {
    cs: 'Adresa, kterou jste zadali, pravděpodobně nebyla nalezena, byla přejmenována nebo přesunuta.',
    en: 'The address you entered was likely not found, was renamed, or has been moved.',
  },
  'not_found.go_back': { cs: 'Zpět na předchozí stránku', en: 'Back to Previous Page' },
  'not_found.go_dashboard': { cs: 'Hlavní přehled', en: 'Main Dashboard' },
  'not_found.doc_title': { cs: 'Stránka nenalezena · Blood Kings', en: 'Page not found · Blood Kings' },
  // Shared building blocks of UX wave 2 (app-core): day strip, findings,
  // metric groups, chart menu, fleet verdict, status vocabulary.
  'chart.band_from': { cs: '{label} od {value}', en: '{label} from {value}' },
  'chart.menu': { cs: 'Akce grafu', en: 'Chart actions' },
  'chart.no_data_since': { cs: 'bez dat od {time}', en: 'no data since {time}' },
  'day.coverage': { cs: 'měřeno {measured} z {expected}', en: 'measured {measured} of {expected}' },
  'day.degraded_min': { cs: 'zhoršeno {time}', en: 'degraded {time}' },
  'day.down_min': { cs: 'výpadek {time}', en: 'down {time}' },
  'day.maintenance_min': { cs: 'údržba {time}', en: 'maintenance {time}' },
  'day.partial': { cs: 'Měřeno jen zčásti', en: 'Partly measured' },
  'day.uptime': { cs: 'Dostupnost {pct}', en: 'Availability {pct}' },
  'day.warning': { cs: 'Zhoršená odezva', en: 'Degraded' },
  'findings.all_link': { cs: 'Všechna upozornění ({n}) →', en: 'All alerts ({n}) →' },
  'findings.error': {
    cs: 'Zjištění se nepodařilo načíst. Nevíme, jestli je vše v pořádku.',
    en: 'Findings could not be loaded. We cannot tell whether everything is fine.',
  },
  'findings.incomplete': {
    cs: 'Seznam není úplný: {sources} se nepodařilo načíst.',
    en: 'The list is incomplete: {sources} could not be loaded.',
  },
  'findings.loading': { cs: 'Načítám zjištění…', en: 'Loading findings…' },
  'findings.none': { cs: 'Nic k řešení - žádné zjištění.', en: 'Nothing to act on - no findings.' },
  'findings.others_clean': { cs: 'Ostatní zařízení bez nálezů ({n})', en: 'Other devices without findings ({n})' },
  'findings.source_attention': { cs: 'stav zařízení', en: 'device states' },
  'findings.source_insight': { cs: 'trendy a odchylky', en: 'trends and anomalies' },
  'findings.source_router': { cs: 'doporučení pro routery', en: 'router recommendations' },
  'findings.source_tip': { cs: 'tipy ze znalostní báze', en: 'knowledge-base tips' },
  'iftraffic.rejected': {
    cs: 'Vyřazené dny: {n}. Hlásily víc bajtů, než linka za 24 h přenese – chyba počítadla, ne provoz.',
    en: 'Days left out: {n}. They reported more bytes than the link can carry in 24 h – a counter artefact, not traffic.',
  },
  'metric_group.agent': { cs: 'Agent', en: 'Agent' },
  'metric_group.dns': { cs: 'DNS', en: 'DNS' },
  'metric_group.firewall_vpn': { cs: 'Firewall a VPN', en: 'Firewall and VPN' },
  'metric_group.lte': { cs: 'LTE', en: 'LTE' },
  'metric_group.memory_disk': { cs: 'Paměť a disk', en: 'Memory and disk' },
  'metric_group.system': { cs: 'Systém', en: 'System' },
  'metric_group.unchanged_few': { cs: '{n} metriky se nezměnily', en: '{n} metrics did not change' },
  'metric_group.unchanged_one': { cs: '{n} metrika se nezměnila', en: '{n} metric did not change' },
  'metric_group.unchanged_other': { cs: '{n} metrik se nezměnilo', en: '{n} metrics did not change' },
  'metric_group.wan': { cs: 'WAN', en: 'WAN' },
  'metric_group.wifi': { cs: 'Wi-Fi', en: 'Wi-Fi' },
  'net.wifi_gens_title': { cs: 'Klienti podle generace', en: 'Clients by generation' },
  'net.wifi_signal_range': {
    cs: 'Signál klientů od nejslabšího po typický',
    en: 'Client signal from the weakest to the typical',
  },
  'net.wifi_weak_tick': { cs: '−75 dBm: slabý klient', en: '−75 dBm: weak client' },
  'reports.budget_of': { cs: 'z {budget}', en: 'of {budget}' },
  'reports.col_budget': { cs: 'Výpadek z rozpočtu', en: 'Downtime of allowance' },
  'reports.col_sla': { cs: 'SLA (cíl {goal})', en: 'SLA (goal {goal})' },
  'reports.strip_label': { cs: 'Dostupnost {name} po dnech', en: 'Daily availability of {name}' },
  'reports.strips_failed': {
    cs: 'Denní pásy se nepodařilo načíst. Procenta a výpadky v tabulce platí, chybí jen rozpad po dnech.',
    en: 'The daily strips could not be loaded. The percentages and downtime in the table stand, only the day-by-day view is missing.',
  },
  'reports.table_label': { cs: 'Plnění SLA po monitorech', en: 'SLA by monitor' },
  'settings.prom_fresh': {
    cs: 'Nový token platí hned. Celou adresu vidíte jen teď - uložte ji do konfigurace scraperu.',
    en: 'The new token works right away. The full address is shown only now - put it into your scraper configuration.',
  },
  'settings.prom_replace': { cs: 'Vygenerovat nový token', en: 'Generate a new token' },
  'settings.prom_replace_confirm': { cs: 'Vygenerovat nový', en: 'Generate new' },
  'settings.prom_replace_warn': {
    cs: 'Starý token přestane platit hned a scraper, který ho používá, dostane 403, dokud mu nedáte nový.',
    en: 'The old token stops working at once, and a scraper using it gets 403 until you give it the new one.',
  },
  'sparkline.too_few': { cs: 'Málo dat na průběh', en: 'Too little data for a trend' },
  'speed.show_all': { cs: 'Zobrazit vše ({n})', en: 'Show all ({n})' },
  'speed.show_less': { cs: 'Zobrazit méně', en: 'Show less' },
  'stat.delta_pp': { cs: 'p. b.', en: 'pp' },
  'status.bar_empty': { cs: 'Žádný monitor', en: 'No monitors' },
  'status.key_down': { cs: 'Výpadek', en: 'Down' },
  'status.key_unknown_new': { cs: 'Čeká na data', en: 'Waiting for data' },
  'status.key_unknown_stale': { cs: 'Agent mlčí', en: 'Agent is silent' },
  'timeline.changes': { cs: 'Změny', en: 'Changes' },
  'timeline.no_changes': {
    cs: 'Žádné změny - jen běžné kontroly. Najdete je pod „Vše“.',
    en: 'No changes - only routine checks. They are under "All".',
  },
  'timeline.run_count': { cs: '{n}× za sebou', en: '{n}× in a row' },
  'wan.plan_edit': { cs: 'Upravit tarif', en: 'Edit plan' },
  'wan.plan_enter': { cs: 'Zadat tarif', en: 'Enter plan' },
  'wan.samples_one': { cs: '{n} měření', en: '{n} test' },
  'wan.samples_other': { cs: '{n} měření', en: '{n} tests' },
  'wan.unmeasured_few': { cs: '{n} ukazatele zatím neměřeny', en: '{n} indicators not measured yet' },
  'wan.unmeasured_one': { cs: '{n} ukazatel zatím neměřen', en: '{n} indicator not measured yet' },
  'wan.unmeasured_other': { cs: '{n} ukazatelů zatím neměřeno', en: '{n} indicators not measured yet' },
  'wan.week_avg': { cs: 'Týden: průměr {avg} · {samples}', en: 'Week: average {avg} · {samples}' },
  'wan.week_avg_plan': {
    cs: 'Týden: průměr {avg} = {pct} % tarifu · {samples}',
    en: 'Week: average {avg} = {pct} % of the plan · {samples}',
  },
  'day.keys_hint': { cs: 'šipkami vlevo a vpravo po dnech', en: 'left and right arrow keys move by day' },
  // NetPulse shell and component kit (components/layout, components/ui, health-ring)
  'kit.view_all': { cs: 'Zobrazit vše', en: 'View all' },
  'health.score': { cs: 'Skóre zdraví', en: 'Health score' },
  'health.aria': { cs: '{name}: {score} ze 100, {grade}', en: '{name}: {score} out of 100, {grade}' },
  'health.aria_none': { cs: '{name}: nedostatek dat', en: '{name}: not enough data' },
  'health.grade_good': { cs: 'Dobré', en: 'Good' },
  'health.grade_fair': { cs: 'Ucházející', en: 'Fair' },
  'health.grade_poor': { cs: 'Slabé', en: 'Poor' },
  'health.no_data': { cs: 'Nedostatek dat', en: 'Not enough data' },
  'health.breakdown_label': { cs: 'Složky skóre', en: 'Score components' },
  'health.unmeasured': {
    cs: 'Neměřeno, do skóre nepočítáno: {list}',
    en: 'Not measured, left out of the score: {list}',
  },
  'health.row_title': {
    cs: 'Váha {weight} ze 100 · ubírá {deduction} b.',
    en: 'Weight {weight} of 100 · takes off {deduction} pts',
  },
  'health.row_title_plain': { cs: 'Váha {weight} ze 100', en: 'Weight {weight} of 100' },
  'health.c_availability': { cs: 'Dostupnost', en: 'Availability' },
  'health.c_alerts': { cs: 'Upozornění', en: 'Alerts' },
  'health.c_freshness': { cs: 'Čerstvost dat', en: 'Data freshness' },
  'health.c_cpu_ram': { cs: 'CPU a RAM', en: 'CPU and RAM' },
  'health.c_disk': { cs: 'Disky', en: 'Disks' },
  'health.c_temperature': { cs: 'Teploty', en: 'Temperatures' },
  'shell.server_status': { cs: 'Server monitoringu', en: 'Monitoring server' },
  'shell.api_ok': { cs: 'Odpovídá', en: 'Responding' },
  'nav.more': { cs: 'Více', en: 'More' },
  'nav.tabbar_aria': { cs: 'Hlavní sekce', en: 'Main sections' },
  'sidebar.main_group': { cs: 'Monitoring', en: 'Monitoring' },
  'sidebar.admin_group': { cs: 'Správa', en: 'Administration' },
  'sidebar.language': { cs: 'Jazyk', en: 'Language' },
  'header.back': { cs: 'Zpět', en: 'Back' },
  'header.refresh': { cs: 'Obnovit data', en: 'Refresh data' },
  'header.refreshing': { cs: 'Obnovuji…', en: 'Refreshing…' },
  'header.bell_count': { cs: 'Upozornění k řešení: {count}', en: 'Alerts to act on: {count}' },
  'header.count_unknown': {
    cs: 'Počet upozornění se nepodařilo zjistit',
    en: 'The number of alerts could not be loaded',
  },
  'header.read_failed': {
    cs: 'Nepodařilo se zjistit, které výpadky už jsou přečtené.',
    en: 'Could not tell which outages you have already read.',
  },
  'header.findings_incomplete': {
    cs: 'Některý zdroj upozornění neodpověděl - počty mohou být vyšší.',
    en: 'A source of alerts did not answer - the counts may be higher.',
  },
  'header.view_all_alerts': { cs: 'Všechna upozornění', en: 'All alerts' },
  'page.asset_detail': { cs: 'Detail zařízení', en: 'Device detail' },
  'page.metric_detail': { cs: 'Detail metriky', en: 'Metric detail' },
  'page.check_log': { cs: 'Protokol kontrol', en: 'Check log' },

  // PAGES-A redesign (NetPulse overview, device detail, metric detail)
  'health.deductions_title': { cs: 'Co ubírá body', en: 'What costs points' },
  'health.deduction_sr': { cs: 'ubírá {points} b.', en: 'costs {points} pts' },
  // The hero's sentence (lib/fleet-verdict): the monitors' problem states only.
  'dashboard.verdict_down_one': { cs: '{n} výpadek', en: '{n} outage' },
  'dashboard.verdict_down_few': { cs: '{n} výpadky', en: '{n} outages' },
  'dashboard.verdict_down_other': { cs: '{n} výpadků', en: '{n} outages' },
  'dashboard.verdict_stale_one': { cs: '{n} agent mlčí', en: '{n} silent agent' },
  'dashboard.verdict_stale_few': { cs: '{n} agenti mlčí', en: '{n} silent agents' },
  'dashboard.verdict_stale_other': { cs: '{n} agentů mlčí', en: '{n} silent agents' },
  'dashboard.verdict_warning_one': { cs: '{n} varování', en: '{n} warning' },
  'dashboard.verdict_warning_other': { cs: '{n} varování', en: '{n} warnings' },
  'dashboard.verdict_maintenance': { cs: '{n} v údržbě', en: '{n} in maintenance' },
  'dashboard.verdict_clear': { cs: 'Žádný výpadek ani varování', en: 'No outages or warnings' },
  'dashboard.verdict_no_outage': { cs: 'Žádný výpadek', en: 'No outages' },
  'overview.view': { cs: 'Zobrazení', en: 'View' },
  'overview.view_summary': { cs: 'Souhrn', en: 'Summary' },
  'overview.view_metrics': { cs: 'Metriky', en: 'Metrics' },
  'overview.panels': { cs: 'Vlastní panely', en: 'My panels' },
  'overview.panels_loading': { cs: 'Načítám panely…', en: 'Loading the panels…' },
  'overview.add': { cs: 'Přidat monitor', en: 'Add monitor' },
  'overview.online': { cs: 'Služby online', en: 'Services online' },
  'overview.uptime': { cs: 'Dostupnost · 30 dní', en: 'Availability · 30 days' },
  'overview.uptime_hint': { cs: 'Průměr všech služeb', en: 'Mean of all services' },
  'overview.response_hint': { cs: 'Za poslední hodinu', en: 'Over the last hour' },
  'overview.response_trace': { cs: ', křivka za 30 dní', en: ', the trace over 30 days' },
  'overview.response_none': { cs: 'Za poslední hodinu nic nezměřeno', en: 'Nothing measured in the last hour' },
  'overview.worst': { cs: 'Nejzávažnější problém', en: 'The worst problem' },
  'overview.since_time': { cs: 'Od {time}', en: 'Since {time}' },
  'overview.more_findings': { cs: 'a další ({n})', en: 'and {n} more' },
  'overview.show_all': { cs: 'Zobrazit všechny ({n})', en: 'Show all ({n})' },
  'overview.investigate': { cs: 'Prozkoumat', en: 'Look into it' },
  'overview.services': { cs: 'Sledované služby', en: 'Watched services' },
  'overview.search': { cs: 'Hledat službu…', en: 'Search services…' },
  'overview.all_states': { cs: 'Všechny stavy', en: 'All states' },
  'overview.attention': { cs: 'K řešení', en: 'To look at' },
  'overview.sort': { cs: 'Řazení', en: 'Sort' },
  'overview.sort_state': { cs: 'Dle stavu', en: 'By state' },
  'overview.sort_name': { cs: 'Dle názvu', en: 'By name' },
  'overview.sort_uptime': { cs: 'Dle dostupnosti', en: 'By availability' },
  'overview.sort_response': { cs: 'Dle odezvy', en: 'By latency' },
  'overview.no_match': { cs: 'Žádná služba neodpovídá filtru.', en: 'No service matches the filter.' },
  'overview.show_everything': { cs: 'Zobrazit všechny služby', en: 'Show all services' },
  'overview.history_failed': {
    cs: 'Historii se nepodařilo načíst. Stav a odezva v seznamu platí.',
    en: 'The history could not be loaded. The states and the latency in the list are valid.',
  },
  'overview.history_old': {
    cs: 'Historii se nepodařilo obnovit, posledních 30 dní nemusí být aktuální.',
    en: 'The history could not be refreshed, the last 30 days may be out of date.',
  },
  'overview.no_history': { cs: 'Zatím bez historie', en: 'No history yet' },
  'overview.since': { cs: 'od {date}', en: 'since {date}' },
  'overview.col_service': { cs: 'Služba', en: 'Service' },
  'overview.detail': { cs: 'Detail', en: 'Details' },
  'dashboard.network_health': { cs: 'Zdraví sítě', en: 'Network health' },
  'dashboard.health_loading': { cs: 'Počítám skóre zdraví…', en: 'Computing the health score…' },
  'dashboard.health_failed': { cs: 'Skóre zdraví se nepodařilo načíst.', en: 'The health score could not be loaded.' },
  'dashboard.health_refresh_failed': {
    cs: 'Obnovení skóre selhalo, ukazuje se poslední známé.',
    en: 'Refreshing the score failed, the last known one is shown.',
  },
  'dashboard.health_scored': { cs: 'Hodnoceno {scored} z {total} zařízení', en: '{scored} of {total} devices scored' },
  'dashboard.traffic_title': { cs: 'Síťový provoz na WAN', en: 'WAN traffic' },
  'dashboard.traffic_failed': { cs: 'Průběh se nepodařilo načíst.', en: 'The trace could not be loaded.' },
  'dashboard.no_fresh_sample': { cs: 'bez čerstvého měření', en: 'no fresh sample' },
  'dashboard.sample_at': { cs: 'naměřeno v {time}', en: 'measured at {time}' },
  'dashboard.devices_title': { cs: 'Routery a servery', en: 'Routers and servers' },
  'dashboard.device_clients': { cs: 'Wi-Fi klienti', en: 'Wi-Fi clients' },
  'dashboard.device_temp': { cs: 'Teplota', en: 'Temp.' },
  'asset.breadcrumb': { cs: 'Umístění', en: 'Location' },
  'asset.archived_pill': { cs: 'Archivováno', en: 'Archived' },
  'asset.maintenance_scheduled': { cs: 'Údržba od {from}', en: 'Maintenance from {from}' },
  'asset.maintenance_until': { cs: 'Údržba do {to}', en: 'Maintenance until {to}' },
  'asset.maintenance_scheduled_bare': { cs: 'Naplánovaná údržba', en: 'Scheduled maintenance' },
  'asset.score_summary': { cs: 'Co ubírá body: {count} · {worst}', en: 'Points off: {count} · {worst}' },
  'asset.score_summary_none': { cs: 'Nic body neubírá.', en: 'Nothing takes points off.' },
  'asset.health_failed': {
    cs: 'Skóre zdraví se nepodařilo zjistit.',
    en: 'The health score could not be determined.',
  },
  'asset.info_title': { cs: 'Parametry', en: 'Parameters' },
  'asset.perf_title': { cs: 'Výkon', en: 'Performance' },
  'asset.latency_aria': { cs: '{name}: {value} ms', en: '{name}: {value} ms' },
  'asset.latency_aria_none': { cs: '{name}: neměřeno', en: '{name}: not measured' },
  'asset.latency_limit': { cs: 'limit {limit} ms', en: 'limit {limit} ms' },
  'asset.latency_last': { cs: 'poslední měření', en: 'last measurement' },
  'asset.jitter': { cs: 'Jitter', en: 'Jitter' },
  'asset.jitter_title': {
    cs: 'Průměrná změna mezi dvěma po sobě jdoucími měřeními (přes výpadek se nepočítá)',
    en: 'The average change between two consecutive measurements (not across a gap)',
  },
  'asset.wan_title': { cs: 'WAN', en: 'WAN' },
  'asset.wan_no_internet_short': { cs: 'Bez internetu', en: 'No internet' },
  'asset.wifi_title': { cs: 'Wi-Fi rádia', en: 'Wi-Fi radios' },
  'asset.wifi_channel': { cs: 'kanál {n}', en: 'channel {n}' },
  'asset.wifi_busy': { cs: 'Obsazení kanálu', en: 'Channel busy' },
  'asset.clients_title': { cs: 'Klienti', en: 'Clients' },
  'asset.clients_wifi': { cs: 'Wi-Fi celkem', en: 'Wi-Fi total' },
  'asset.clients_dhcp': { cs: 'DHCP výpůjčky', en: 'DHCP leases' },
  'asset.clients_privacy': {
    cs: 'Jen počty: agent neposílá jména ani adresy zařízení.',
    en: 'Counts only: the agent sends no device names or addresses.',
  },
  'asset.disk_used': { cs: 'Zaplnění', en: 'Used' },
  'asset.smart_word': { cs: 'SMART', en: 'SMART' },
  'asset.smart_ok_word': { cs: 'v pořádku', en: 'OK' },
  'asset.smart_failing_word': { cs: 'selhává', en: 'failing' },
  'asset.smart_check_word': { cs: 'ke kontrole', en: 'check' },
  'metric.stats_title': { cs: 'Za zvolené období', en: 'Over the selected period' },
  'metric.chart_title': { cs: 'Průběh', en: 'Trend' },
  // NetPulse redesign, pages-B (infrastructure, alerts, incidents, reports, websites, settings, admin pages, setup)
  'infra.filter_type': { cs: 'Typ zařízení', en: 'Device type' },
  'infra.summary_monitors': { cs: 'Monitorů', en: 'Monitors' },
  'infra.health_failed': {
    cs: 'Skóre zdraví se nepodařilo načíst - karty jsou bez něj.',
    en: 'The health scores could not be loaded - the cards show none.',
  },
  'infra.limit_tick': { cs: 'limit {value} %', en: 'limit {value} %' },
  'insights.src_all': { cs: 'Všechny zdroje', en: 'All sources' },
  'insights.src_certificate': { cs: 'Certifikáty', en: 'Certificates' },
  'insights.src_domain': { cs: 'Domény', en: 'Domains' },
  'insights.src_check': { cs: 'Kontroly', en: 'Checks' },
  'insights.src_router': { cs: 'Routery', en: 'Routers' },
  'insights.src_metric': { cs: 'Metriky', en: 'Metrics' },
  'insights.src_tip': { cs: 'Tipy', en: 'Tips' },
  'insights.src_insight': { cs: 'Trendy', en: 'Trends' },
  'insights.src_agent': { cs: 'Agenti', en: 'Agents' },
  'insights.src_update': { cs: 'Aktualizace', en: 'Updates' },
  'insights.tile_devices': { cs: 'zařízení: {n}', en: 'devices: {n}' },
  'insights.tile_none': { cs: 'nic takového teď není', en: 'none right now' },
  'insights.tile_incomplete': { cs: 'seznam není úplný', en: 'the list is incomplete' },
  'insights.filter_severity': { cs: 'Závažnost', en: 'Severity' },
  'insights.filter_source': { cs: 'Zdroj', en: 'Source' },
  'insights.shown_count': { cs: 'upozornění: {n}', en: 'alerts: {n}' },
  'insights.filter_empty': { cs: 'Filtru neodpovídá žádné upozornění.', en: 'No alert matches the filter.' },
  'incidents.tile_ongoing': { cs: 'Probíhá', en: 'Ongoing' },
  'incidents.tile_ongoing_hint': { cs: 'výpadky a otevřené incidenty', en: 'outages and open incidents' },
  'incidents.tile_unacked': { cs: 'Nepřevzato', en: 'Not acknowledged' },
  'incidents.tile_unacked_hint': { cs: 'nikdo se jich zatím neujal', en: 'nobody has taken them yet' },
  'incidents.tile_resolved_hint': { cs: 'uzavřené v historii', en: 'closed, in the history' },
  'settings.tabs_label': { cs: 'Části nastavení', en: 'Settings sections' },
  'users.totp_sr': { cs: 'Dvoufázové ověření zapnuto', en: 'Two-factor authentication on' },
  'outgoing.log_title': { cs: 'Protokol', en: 'Log' },
  'update.title': { cs: 'Verze monitoringu', en: 'Version of the monitoring' },
  'update.out': { cs: 'Vyšla verze {version}', en: 'Version {version} is out' },
  'update.running': { cs: 'Na serveru běží {version}.', en: 'The server runs {version}.' },
  'update.none': { cs: 'Novější vydání není.', en: 'There is no newer release.' },
  'update.notes': { cs: 'Co je v ní nového', en: 'What is new in it' },
  'update.zip': { cs: 'Stáhnout ZIP', en: 'Download the ZIP' },
  'update.steps': {
    cs: 'Zazálohujte databázi, stáhněte nový ZIP a složky `status/` a `app/` nahrajte přes ty staré. Vaše nastavení v `config.php` v ZIPu není, takže zůstane. Vlastní úpravy v souborech `.htaccess` a `.user.ini` se přepíšou, uložte si je. Databázi si server při dalším spuštění upraví sám.',
    en: 'Back up the database, download the new ZIP and upload the folders `status/` and `app/` over the old ones. Your settings in `config.php` are not in the ZIP, so they stay. Your own changes in `.htaccess` and `.user.ini` are overwritten, so save them first. The server updates the database by itself the next time it runs.',
  },
  'update.answered': { cs: 'GitHub naposledy odpověděl {when}.', en: 'GitHub last answered on {when}.' },
  'update.waiting': {
    cs: 'Na nová vydání se server zeptá při příštím běhu cronu.',
    en: 'The server asks about new releases the next time cron runs.',
  },
  'update.refused': {
    cs: 'Poslední dotaz ({when}) GitHub odmítl, nejspíš jich z adresy hostingu dostal moc. Server to po šesti hodinách zkusí znovu.',
    en: 'GitHub refused the last question ({when}), it probably got too many from the address of the hosting. The server tries again after six hours.',
  },
  'update.no_package': {
    cs: 'U nejnovějšího vydání zatím nebyl ZIP ({when}). Server se po šesti hodinách zeptá znovu.',
    en: 'The newest release had no ZIP yet ({when}). The server asks again after six hours.',
  },
  'update.no_answer': {
    cs: 'Na poslední dotaz ({when}) GitHub neodpověděl. Server to po šesti hodinách zkusí znovu.',
    en: 'GitHub did not answer the last question ({when}). The server tries again after six hours.',
  },
  'update.off': { cs: 'Na nová vydání se server neptá.', en: 'The server does not ask about new releases.' },
  'update.source': {
    cs: 'Na serveru běží kopie nahraná ze zdrojového kódu, na nová vydání se neptá.',
    en: 'The server runs a copy uploaded from the source code, which does not ask about new releases.',
  },
  'update.failed': {
    cs: 'Verzi serveru se nepodařilo načíst.',
    en: 'The version of the server could not be loaded.',
  },
  'update.switch': {
    cs: 'Jednou denně se zeptat GitHubu, jestli nevyšla nová verze',
    en: 'Ask GitHub once a day whether a new version is out',
  },
  'update.switch_hint': {
    cs: 'GitHub se při tom dozví jen adresu serveru. Nová verze se pak ukáže správcům v aplikaci a přijde jim o ní jeden e-mail.',
    en: 'GitHub learns only the address of the server from it. The app then shows a new version to the administrators and sends them one e-mail about it.',
  },
  'sitehealth.probe_failed': { cs: 'Kontrola serveru se nepovedla', en: 'The server check failed' },
  'sitehealth.config_title': {
    cs: 'config.php vypisuje {bytes} B ({where}): opravte soubor',
    en: 'config.php prints {bytes} bytes ({where}): fix the file',
  },
  'sitehealth.hidden_title': { cs: 'Na serveru chybí skryté soubory', en: 'Hidden files are missing on the server' },
  'sitehealth.hidden_files': {
    cs: 'Ve složce status/ chybí: {files}. Chrání záznam chyb, přihlášení a nahrané obrázky. Nahrajte je z balíčku. Programy pro FTP soubory s tečkou na začátku často neukazují.',
    en: 'The folder status/ lacks: {files}. They protect the error log, the sign-in and uploaded pictures. Upload them from the package. FTP programs often do not show files that begin with a dot.',
  },
  'sitehealth.self_off_title': {
    cs: 'Kontrola vlastního API neběží',
    en: 'The check of the site’s own API is not running',
  },
  'sitehealth.self_off_body': {
    cs: 'V nastavení chybí adresa webu (site_url), takže cron neví, kde veřejné API číst. Když přestane odpovídat, nikdo se to nedozví. Bez ní také odběratelé veřejné stránky nedostanou žádné upozornění, protože odkazy v něm by vedly na localhost.',
    en: "The site URL (site_url) is not set, so the cron does not know where to read the public API. If it stops answering, nobody will hear about it. Without it the public page's subscribers get no notices either, because their links would lead to localhost.",
  },
  'sitehealth.self_failed_title': {
    cs: 'Samokontrola webu selhala',
    en: 'The site’s self-check failed',
  },
  'sitehealth.self_failed_since': {
    cs: 'Od {since}, {n}× za sebou. Naposledy v pořádku {ok}.',
    en: 'Since {since}, {n} in a row. Last fine {ok}.',
  },
  'sitehealth.self_told_sent': {
    cs: 'Upozornění odešlo a poskytovatel ho převzal',
    en: 'The notice went out and a provider accepted it',
  },
  'sitehealth.self_told_unknown': {
    cs: 'Upozornění odešlo, převzetí nikdo nepotvrdil',
    en: 'The notice went out, nobody confirmed taking it',
  },
  'sitehealth.self_told_failed': { cs: 'Upozornění žádný kanál nepřevzal', en: 'No channel took the notice' },
  'sitehealth.self_told_none': {
    cs: 'Upozornění nemělo komu odejít: žádný administrátor s e-mailem ani sdílený kanál',
    en: 'The notice had nobody to go to: no administrator with an e-mail and no shared channel',
  },
  'sitehealth.self_told_pending': {
    cs: 'Upozornění odejde po druhé neúspěšné kontrole za sebou.',
    en: 'A notice goes out after the second failed check in a row.',
  },
  'sitehealth.where_before': { cs: 'před <?php', en: 'before <?php' },
  'sitehealth.where_after': { cs: 'za ?>', en: 'after ?>' },
  'sitehealth.where_inside': { cs: 'z kódu souboru', en: 'from the code in the file' },
  'sitehealth.config_excerpt': { cs: 'Začíná takhle', en: 'It starts with' },
  'sitehealth.config_hint': {
    cs: 'Server tyhle bajty ze všech odpovědí vynechává, takže API i aplikace fungují. Soubor ale někdo upravil ručně: smažte vše před <?php, a je-li na konci ?>, i všechno za ním (nebo ?> smažte).',
    en: 'The server holds these bytes back from every response, so the API and the app work. The file was edited by hand, though: delete everything before <?php and, if it ends with ?>, everything after it (or delete the ?>).',
  },
  'notifhealth.title_failed': { cs: 'Upozornění někomu nedoráží', en: 'Alerts are not reaching someone' },
  'notifhealth.probe_failed': {
    cs: 'Stav doručování zpráv nelze zjistit',
    en: 'Cannot tell whether messages are being delivered',
  },
  'probe.failed_http': { cs: 'Kontrola skončila chybou HTTP {status}.', en: 'The check failed with HTTP {status}.' },
  'probe.failed_network': {
    cs: 'Kontrola se k serveru nedostala: síť nebo server neodpovídá.',
    en: 'The check did not reach the server: the network or the server is not answering.',
  },
  'probe.failed_not_json': {
    cs: 'Server neodpověděl platným JSONem. Podívejte se na surovou odpověď API (curl … | od -c).',
    en: 'The server did not answer with valid JSON. Look at the raw API response (curl … | od -c).',
  },
  'probe.failed_shape': {
    cs: 'Server odpověděl něčím jiným, než kontrola čeká.',
    en: 'The server answered something the check does not expect.',
  },
  'probe.failed_hint': {
    cs: 'Dokud kontrola neprojde, tahle stránka na problém neupozorní.',
    en: 'Until the check works, this page cannot warn you about the problem.',
  },
  'notifhealth.title_unknown': {
    cs: 'Doručení upozornění nikdo nepotvrdil',
    en: 'Nobody confirmed that the alerts arrived',
  },
  'notifhealth.since': { cs: 'od {since}, {n}× za sebou', en: 'since {since}, {n} in a row' },
  'notifhealth.last_reason': { cs: 'Poslední důvod', en: 'Last reason' },
  'notifhealth.last_sent': { cs: 'Naposledy potvrzeno', en: 'Last confirmed' },
  'notifhealth.never_sent': { cs: 'Za posledních 7 dní nic nepotvrzeno.', en: 'Nothing confirmed in the last 7 days.' },
  'notifhealth.legacy': {
    cs: '(podle starších záznamů bez odpovědi poskytovatele)',
    en: '(from older rows without the provider’s reply)',
  },
  'notifhealth.hint': {
    cs: 'Výpadek, o kterém tímhle kanálem nepřijde zpráva, se tihle příjemci nemusí vůbec dozvědět.',
    en: 'An outage announced only through this channel may never reach these recipients.',
  },
  'notifhealth.link': { cs: 'Otevřít odchozí zprávy', en: 'Open outgoing messages' },
  'notifhealth.truncated': {
    cs: 'Přečteno jen posledních 5000 zpráv.',
    en: 'Only the latest 5000 messages were read.',
  },
  'api_agents.status_unreported': { cs: 'Verze nehlášena: {n} z {total}', en: 'Version not reported: {n} of {total}' },
};

/**
 * The English half of the dictionary, when it has to be fetched.
 *
 * In the source - tests, the dev server - both languages sit in
 * `translations` above and there is nothing to fetch. The production build
 * (apps/monitor/scripts/i18n-split.ts) keeps only the Czech half in this
 * module, without what the code says itself, and moves the English one into
 * its own chunk, which this function then imports. The dictionary was the
 * largest piece of the first download, and a visitor reads one language
 * (PA-5, release owner's request).
 */
function loadEnglishHalf(): Promise<Record<string, string>> | null {
  // bk-i18n-split: the build puts the import of the English half here.
  return null;
}

let englishPending: Promise<void> | null = null;
let englishReady = false;

/**
 * What must arrive before `lang` can be shown: null when it can be shown
 * right away (Czech, or the source build), otherwise the load to wait for.
 * t() stays synchronous: nothing switches to English before this resolves.
 */
export function prepareLanguage(lang: Language): Promise<void> | null {
  if (lang !== 'en' || englishReady) return null;
  const load = loadEnglishHalf();
  if (!load) {
    englishReady = true;
    return null;
  }
  englishPending ??= load.then(
    (english) => {
      addEnglish(translations, english);
      englishReady = true;
    },
    (error: unknown) => {
      // A later switch may try again (a deploy removed the chunk, a flaky line).
      englishPending = null;
      throw error;
    }
  );
  return englishPending;
}

const LanguageContext = createContext<LanguageContextType>({
  lang: 'cs',
  setLang: () => {},
  t: (k) => k,
});

export function LanguageProvider({
  children,
  noEnglish = false,
  prepare = prepareLanguage,
}: {
  children: React.ReactNode;
  /** English was asked for and did not come before the first render (main.tsx): start in Czech. */
  noEnglish?: boolean;
  /** The tests hand in their own. */
  prepare?: typeof prepareLanguage;
}) {
  // ?lang= first, then the stored choice (site W1-8); storage may be blocked,
  // which readInitialLanguage survives instead of crashing the mount.
  const [lang, setLangState] = useState<Language>(() => (noEnglish ? 'cs' : readInitialLanguage()));
  // The last choice. English may arrive after somebody has gone back to Czech.
  const wanted = React.useRef(lang);
  const [englishFailed, setEnglishFailed] = useState(noEnglish);
  React.useEffect(() => {
    if (!englishFailed) return;
    const id = setTimeout(() => setEnglishFailed(false), 10_000);
    return () => clearTimeout(id);
  }, [englishFailed]);

  // <html lang> decides which phonemes and hyphenation a screen reader uses.
  // It was hardcoded to Czech in index.html, so an English session was still
  // announced with Czech pronunciation. The API requests read it for ?lang=
  // (http-source uiLang): a layout effect runs before the effects of the
  // children, so a hook that refetches on a language change asks in the new one.
  React.useLayoutEffect(() => {
    document.documentElement.lang = lang;
  }, [lang]);

  const setLang = (newLang: Language) => {
    wanted.current = newLang;
    setEnglishFailed(false);
    try {
      // Before the load: a deploy may have taken the file away, and then the
      // app loads anew and opens in the language stored here.
      localStorage.setItem('bk_lang', newLang);
    } catch {
      // The language fails to persist - the session continues in memory.
    }
    // English is switched to once its half of the dictionary is here; a
    // failed load leaves the page as it is rather than half translated.
    const pending = prepare(newLang);
    if (!pending) {
      setLangState(newLang);
      return;
    }
    const still = () => wanted.current === newLang;
    pending.then(
      () => {
        if (still()) setLangState(newLang);
      },
      () => {
        if (still() && !reloadIsComing()) setEnglishFailed(true);
      }
    );
  };

  // useCallback: t is passed into effect dependencies across the app -
  // an unmemoised version would run every such effect on every render.
  const t = React.useCallback(
    (key: string, params?: Record<string, string | number> | string, fallbackEn?: string): string => {
      let fallback: string | undefined;
      let vars: Record<string, string | number> | undefined;

      if (typeof params === 'string') {
        fallback = params;
      } else if (params) {
        vars = params;
        fallback = fallbackEn;
      }

      let text = translations[key]?.[lang];
      if (!text) {
        if (lang === 'en' && fallback) {
          text = fallback;
        } else {
          text = translations[key]?.cs ?? fallback ?? key;
        }
      }

      if (vars) {
        // The words first, while the names of the counts are still in the text.
        text = withCountedWords(lang, text, vars);
        // A function, not a string: in a replacement string "$&", "$$" and
        // "$1" are patterns, so a monitor named "A$&B" came out as "A{name}B".
        Object.entries(vars).forEach(([k, v]) => {
          // Czech writes 9,5 where English writes 9.5. A whole number stays as
          // it is, it may be a year or an id.
          const comma = lang === 'cs' && typeof v === 'number' && !Number.isInteger(v);
          const shown = comma ? String(v).replace('.', ',') : String(v);
          text = text.replace(new RegExp(`\\{${k}\\}`, 'g'), () => shown);
        });
      }

      return text;
    },
    [lang]
  );

  return (
    <LanguageContext.Provider value={{ lang, setLang, t }}>
      {children}
      {englishFailed && (
        // In English for the one who asked for it, and here, because the
        // English half of the dictionary is what did not come.
        <p
          role="alert"
          lang="en"
          className="bg-popover text-popover-foreground shadow-pop fixed inset-x-3 bottom-20 z-60 mx-auto max-w-md rounded-lg border border-border px-4 py-3 text-center text-sm text-balance print:hidden"
        >
          English did not load. Check the connection and try again.
        </p>
      )}
    </LanguageContext.Provider>
  );
}

export function useLanguage() {
  return useContext(LanguageContext);
}
