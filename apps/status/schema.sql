-- SQL Schema pro Blood Kings Status Monitoring
-- Vytvořte databázi a naimportujte tento soubor
--
-- No settings row is written here, schema_version included. Every default
-- lives in bk_settings_defaults() (db.php), which fresh and upgraded installs
-- share. The installer stores schema_version once the whole file is in; the
-- next request runs the migrations (migrations.php) over the fresh tables -
-- they add a few indexes this file lacks - and stores BK_SCHEMA_VERSION.

CREATE TABLE IF NOT EXISTS `users` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `username` VARCHAR(50) NOT NULL UNIQUE,
  `password_hash` VARCHAR(255) NOT NULL,
  `email` VARCHAR(100) NOT NULL,
  `phone` VARCHAR(20) DEFAULT NULL,
  `whatsapp_apikey` VARCHAR(100) DEFAULT NULL,
  `sms_notifications` TINYINT(1) DEFAULT 0,
  `whatsapp_notifications` TINYINT(1) DEFAULT 0,
  `email_lang` VARCHAR(5) DEFAULT NULL,
  `alerts_read_log_id` INT DEFAULT 0, -- do kterého monitor_logs.id má uživatel upozornění přečtená -- 'cs'/'en'; NULL = globální nastavení email_lang
  `role` VARCHAR(20) DEFAULT 'user',
  `oauth_provider` VARCHAR(50) DEFAULT NULL,
  `oauth_id` VARCHAR(100) DEFAULT NULL,
  `totp_secret` VARCHAR(32) DEFAULT NULL,
  `totp_enabled` TINYINT(1) DEFAULT 0,
  `totp_last_step` INT UNSIGNED DEFAULT NULL, -- the 30-second step of the last code that signed in, a code passes once
  `password_reset_token_hash` VARCHAR(64) DEFAULT NULL, -- sha256 raw tokenu, ne sam token (viz set_password v admin.php)
  `password_reset_expires` DATETIME DEFAULT NULL,
  `telegram_chat_id` BIGINT DEFAULT NULL, -- the account's own chat, linked in the profile (telegram.php)
  `telegram_name` VARCHAR(100) DEFAULT NULL, -- who it is with, as Telegram called them that day
  `telegram_linked_at` DATETIME DEFAULT NULL,
  `telegram_notifications` TINYINT(1) NOT NULL DEFAULT 1, -- the switch of a linked chat
  `telegram_link_hash` VARCHAR(64) DEFAULT NULL, -- sha256 of the code that waits for Start, never the code
  `telegram_link_expires` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_log` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `actor_user_id` INT DEFAULT NULL, -- NULL u neúspěšného loginu neznámým/neexistujícím uživatelem
  `actor_username` VARCHAR(50) DEFAULT NULL, -- kopie jména v čase akce, přežije i smazání uživatele
  `action` VARCHAR(50) NOT NULL,
  `target_type` VARCHAR(30) DEFAULT NULL,
  `target_id` INT DEFAULT NULL,
  `description` TEXT DEFAULT NULL,
  `ip_address` VARCHAR(45) DEFAULT NULL, -- skutečná IP návštěvníka (za Cloudflare z CF-Connecting-IP, viz bk_client_ip)
  `user_agent` VARCHAR(255) DEFAULT NULL, -- čím se přihlásil; u neúspěšných pokusů často jediné vodítko
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (`created_at`),
  INDEX (`actor_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `assets` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(150) NOT NULL, -- Fyzické/logické zařízení (server, router, host) - může sdružovat víc monitorů
  `icon` VARCHAR(30) DEFAULT NULL, -- Volitelná FontAwesome ikona, jinak se odvodí od typu prvního monitoru
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `monitors` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(100) NOT NULL,
  `type` VARCHAR(20) NOT NULL, -- 'web', 'port', 'minecraft', 'teamspeak', 'discord', 'vps'
  `target` VARCHAR(255) NOT NULL, -- URL, IP, hostname nebo discord guild_id
  `port` INT DEFAULT NULL,
  `category` VARCHAR(50) DEFAULT 'Ostatní', -- 'VPS', 'Weby', 'Herní servery', atd.
  `status` VARCHAR(20) DEFAULT 'unknown', -- 'up', 'down', 'unknown', 'maintenance'
  `last_checked` DATETIME DEFAULT NULL,
  `last_status_change` DATETIME DEFAULT NULL,
  `email_notifications` TINYINT(1) DEFAULT 1,
  `sms_notifications` TINYINT(1) DEFAULT 0,
  `agent_key` VARCHAR(64) DEFAULT NULL, -- Unikátní klíč pro VPS agenta
  `timeout` INT DEFAULT 5, -- v sekundách
  `last_details` TEXT DEFAULT NULL, -- Ukládá JSON s dodatečnými informacemi (hráči, RAM, CPU atd.)
  `notes` TEXT DEFAULT NULL,
  `maintenance` TINYINT(1) DEFAULT 0,
  `maintenance_description` TEXT DEFAULT NULL,
  `maintenance_start` DATETIME DEFAULT NULL,
  `maintenance_end` DATETIME DEFAULT NULL,
  `monitored_processes` TEXT DEFAULT NULL, -- Čárkou oddělený seznam hlídaných procesů (VPS agent)
  `cpanel_stats_url` VARCHAR(255) DEFAULT NULL,
  `cpu_threshold` INT DEFAULT 90, -- Práh varování v %
  `ram_threshold` INT DEFAULT 95,
  `hdd_threshold` INT DEFAULT 90,
  `preset_id` INT DEFAULT NULL, -- Profil metrik (metric_presets); NULL = monitor si drží vlastní nastavení
  -- Upozornění na trvale zhoršenou odezvu. NULL = vypnuto, aby se stávající
  -- monitory nezačaly hlásit samy od sebe.
  `latency_threshold_ms` INT DEFAULT NULL,
  `latency_threshold_mins` INT NOT NULL DEFAULT 5, -- Jak dlouho musí zhoršení trvat
  -- Heartbeat monitory (typ 'heartbeat'): úloha se hlásí sama na heartbeat.php.
  -- U ostatních typů zůstávají tyto sloupce NULL.
  `heartbeat_token` VARCHAR(64) DEFAULT NULL, -- Tajemství v URL, na kterou se úloha hlásí
  `heartbeat_interval` INT DEFAULT NULL, -- Jak často se má ozvat (sekundy)
  `heartbeat_grace` INT DEFAULT NULL, -- Tolerance navíc, než se mlčení označí za výpadek
  `last_heartbeat` DATETIME DEFAULT NULL, -- Kdy přišel poslední signál (NULL = nikdy)
  `heartbeat_last_result` VARCHAR(10) DEFAULT NULL, -- 'ok' nebo 'fail' - úloha může ohlásit i vlastní selhání
  `heartbeat_last_message` VARCHAR(255) DEFAULT NULL, -- Volitelný text od úlohy
  `body_keyword` VARCHAR(255) DEFAULT NULL, -- Volitelný řetězec, který musí obsahovat tělo odpovědi (check pipeline)
  `body_forbidden` VARCHAR(255) DEFAULT NULL, -- Volitelný řetězec, který tam být nesmí: s ním je web ve výpadku
  `config_snapshot` TEXT DEFAULT NULL, -- JSON s posledním stavem (scheme/dns_ok/cert_valid_to/agent_connected) pro detekci změn config
  `sq_username` VARCHAR(100) DEFAULT NULL, -- Volitelné TeamSpeak ServerQuery přihlášení (hlubší data - server groups, plný clientlist)
  `sq_password` VARCHAR(255) DEFAULT NULL,
  `ts3_filetransfer_port` INT DEFAULT NULL, -- Výchozí 30033, pokud nevyplněno
  `enabled_metrics` TEXT DEFAULT NULL, -- JSON pole klíčů zapnutých metrik (Service Profiles). NULL = použít recommended výchozí hodnoty profilu.
  `rcon_port` INT DEFAULT NULL, -- Minecraft RCON port (výchozí 25575) - volitelné, umožní TPS přes Paper/Spigot
  `rcon_password` VARCHAR(255) DEFAULT NULL,
  `discord_webhook_url` VARCHAR(255) DEFAULT NULL, -- Per-monitor Discord webhook (přepíše globální nastavení)
  `telegram_bot_token` VARCHAR(255) DEFAULT NULL, -- Per-monitor Telegram bot token
  `telegram_chat_id` VARCHAR(100) DEFAULT NULL, -- Per-monitor Telegram chat ID
  `slack_webhook_url` VARCHAR(255) DEFAULT NULL, -- Per-monitor Slack webhook
  `remote_actions_enabled` TINYINT(1) DEFAULT 0, -- Souhlas s Remote Actions pro tento konkrétní monitor - výchozí VYPNUTO
  `allowed_actions` VARCHAR(255) DEFAULT NULL, -- Čárkou oddělený seznam povolených akcí (podmnožina restart_wan,restart_wireguard,reboot_router,renew_dhcp,restart_service,reconnect_pppoe)
  `asset_id` INT DEFAULT NULL, -- Fyzické/logické zařízení, ke kterému monitor patří (viz `assets`) - NULL = zatím nepřiřazeno
  `archived_at` DATETIME DEFAULT NULL, -- set when archived: history kept, no checks, alerts, lists or agent reports
  -- Line plan entered by the owner (routers). NULL = not entered, so nothing is ever called "below the plan".
  `wan_plan_down_mbit` INT DEFAULT NULL, -- 1-100000
  `wan_plan_up_mbit` INT DEFAULT NULL, -- 1-100000
  `wan_plan_ok_pct` TINYINT UNSIGNED DEFAULT NULL, -- 30-100: share of the plan still counted as "as promised"; NULL = 85
  `wan_probe_enabled` TINYINT NOT NULL DEFAULT 0, -- consent to a speed test started by the agent; OFF by default, it moves gigabytes over the line
  -- On the public status page: 1/0 = the owner's choice, NULL = never chosen, which follows
  -- the type (vps, openwrt and agent_service stay off the public page, see bk_monitor_is_public).
  `is_public` TINYINT(1) DEFAULT NULL,
  -- The last error lines of the router's log may leave the router (masked, at most 5, kept in
  -- last_details only). 0 = the owner switched it off for this monitor; the agent is told so.
  `log_lines_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  -- The service the device's agent restarts when this monitor is down (service_restart.php).
  -- NULL = none, the default.
  `restart_service` VARCHAR(128) DEFAULT NULL,
  -- 1 = a router's WAN is restarted by itself when it is lost and the router runs on its backup.
  -- Only with restart_wan in allowed_actions (bk_wan_restart_due).
  `restart_wan` TINYINT(1) NOT NULL DEFAULT 0,
  -- 1 = tell about a certificate a browser would not take. 0 for a website that has its own on purpose.
  `cert_check` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (`agent_key`),
  -- Named as the migration names it, which then finds it there (1826).
  CONSTRAINT `fk_monitors_asset_id` FOREIGN KEY (`asset_id`) REFERENCES `assets`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `monitor_events` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `monitor_id` INT DEFAULT NULL,
  `monitor_name` VARCHAR(100) NOT NULL,
  `monitor_type` VARCHAR(20) DEFAULT NULL,
  `event_type` VARCHAR(50) NOT NULL, -- monitor_added, monitor_removed, scheme_upgraded, dns_lost, dns_recovered, cert_renewed, agent_connected, agent_disconnected
  `description` VARCHAR(255) DEFAULT NULL,
  `occurred_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE SET NULL,
  INDEX (`occurred_at`),
  INDEX (`monitor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `monitor_logs` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `monitor_id` INT NOT NULL,
  `status` VARCHAR(20) NOT NULL, -- 'up', 'down', 'maintenance'
  `response_time` INT DEFAULT NULL, -- v milisekundách
  `checked_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `error_message` TEXT DEFAULT NULL,
  `checked_from` VARCHAR(50) DEFAULT 'Main Server',
  `check_stages` TEXT DEFAULT NULL, -- JSON s rozpadem DNS/TCP/TLS/HTTP/body fází (jen u typu 'web'), viz check_http()
  -- Kdo řádek zapsal: 'cron', 'heartbeat', 'agent', 'probe' (node_api.php);
  -- NULL = starší řádek. Řádek sondy výpadek nepotvrdí, nerozdělí ani mu nedá důvod.
  `source` VARCHAR(16) DEFAULT NULL,
  FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE,
  -- Named as the migration names it, which then finds it there (1061).
  INDEX `idx_logs_checked_at` (`checked_at`),
  INDEX (`monitor_id`, `checked_at`),
  -- Covers the baseline of the response (AVG/STDDEV over 30 days, status='up'):
  -- the query needs nothing else and reads no row. An older database gets
  -- `source` into this index and the next one from cron (bk_logs_index_source).
  INDEX `idx_logs_cover_latency` (`monitor_id`, `status`, `checked_at`, `response_time`, `source`),
  -- Krycí index pro regions (dostupnost podle místa měření): agregace 30 dní
  -- bez něj skenovala tabulku 3,7 s, s ním čte jen index.
  INDEX `idx_logs_regions` (`checked_at`, `checked_from`, `status`, `response_time`, `monitor_id`, `source`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vps_metrics` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `monitor_id` INT NOT NULL,
  `cpu_usage` FLOAT DEFAULT NULL, -- v %; NULL = zdroj hodnotu nevrací (žádné vymyšlené nuly)
  `ram_usage` FLOAT DEFAULT NULL, -- v %
  `hdd_usage` FLOAT DEFAULT NULL, -- v %
  `net_usage` FLOAT DEFAULT NULL, -- v KB/s (RX+TX), NULL pokud agent síť nehlásí
  `load_avg_1` FLOAT DEFAULT NULL, -- Load average (1 min)
  `load_avg_5` FLOAT DEFAULT NULL, -- Load average (5 min)
  `load_avg_15` FLOAT DEFAULT NULL, -- Load average (15 min)
  `cpu_steal` FLOAT DEFAULT NULL, -- CPU steal time v % (virtualizace)
  `swap_usage` FLOAT DEFAULT NULL, -- Využití swapu v %
  `disk_io_read_kbps` FLOAT DEFAULT NULL,
  `disk_io_write_kbps` FLOAT DEFAULT NULL,
  `net_errors` INT DEFAULT NULL, -- Součet rx/tx chyb a zahozených paketů od posledního běhu
  `ts_clients_online` INT DEFAULT NULL, -- TeamSpeak - počet klientů (pro graf historie)
  `ts_clients_max` INT DEFAULT NULL,
  `ts_process_cpu` FLOAT DEFAULT NULL, -- CPU využité přímo procesem ts3server (ne celým hostem)
  `ts_process_ram` FLOAT DEFAULT NULL, -- RAM v MB využitá procesem ts3server
  `iowait_pct` FLOAT DEFAULT NULL, -- CPU čas čekání na I/O v %
  `inode_usage_pct` FLOAT DEFAULT NULL, -- Zaplnění inodů kořenového disku v %
  `zombie_count` INT DEFAULT NULL, -- Počet procesů ve stavu zombie (Z)
  `fork_rate` INT DEFAULT NULL, -- Nové procesy (fork) od posledního běhu agenta
  `temperature_c` FLOAT DEFAULT NULL, -- Teplota CPU/desky ve °C (NULL, pokud hostitel/VM nevystavuje thermal zóny)
  `wifi_clients_total` INT DEFAULT NULL, -- Celkový počet Wi-Fi klientů (OpenWrt)
  `wifi_clients_24g` INT DEFAULT NULL, -- Wi-Fi clients on 2.4 GHz radios (NULL = no such radio reported a count)
  `wifi_clients_5g` INT DEFAULT NULL, -- Wi-Fi clients on 5 GHz radios
  `wifi_clients_6g` INT DEFAULT NULL, -- Wi-Fi clients on 6 GHz radios
  `wifi_6e_capable_24g` INT DEFAULT NULL, -- clients on 2.4 GHz that list a 6 GHz operating class (Wi-Fi 6E)
  `wifi_6e_known_24g` INT DEFAULT NULL, -- clients on 2.4 GHz whose operating classes are known at all
  `wifi_6e_capable_5g` INT DEFAULT NULL, -- clients on 5 GHz that list a 6 GHz operating class
  `wifi_6e_known_5g` INT DEFAULT NULL, -- clients on 5 GHz whose operating classes are known at all
  -- Wi-Fi profile per band, from the AP-mode radios of wifi_radios[]. NULL = no
  -- AP radio of that band measured it (never 0).
  `wifi_noise_24g` FLOAT DEFAULT NULL, -- dBm, worst (highest) AP radio of the band
  `wifi_noise_5g` FLOAT DEFAULT NULL,
  `wifi_noise_6g` FLOAT DEFAULT NULL,
  `wifi_busy_24g` FLOAT DEFAULT NULL, -- %, busiest AP radio of the band
  `wifi_busy_5g` FLOAT DEFAULT NULL,
  `wifi_busy_6g` FLOAT DEFAULT NULL,
  `wifi_busy_other_24g` FLOAT DEFAULT NULL, -- %, airtime of that radio that was not this network
  `wifi_busy_other_5g` FLOAT DEFAULT NULL,
  `wifi_busy_other_6g` FLOAT DEFAULT NULL,
  `wifi_weak_clients` SMALLINT DEFAULT NULL, -- stations heard at -75 dBm or weaker
  `wifi_wpa2_clients` SMALLINT DEFAULT NULL, -- stations that negotiated a PSK (WPA2) AKM
  `wifi_6e_unserved` TINYINT DEFAULT NULL, -- 1 = two or more 6 GHz-capable clients here and no 6 GHz AP radio
  `wifi_5g_capable_24g` SMALLINT DEFAULT NULL, -- clients on 2.4 GHz that list a 5 GHz operating class
  `conntrack_pct` FLOAT DEFAULT NULL, -- Využití conntrack tabulky v % (OpenWrt/firewall)
  `net_ipv4_kbps` FLOAT DEFAULT NULL, -- Rychlost IPv4 provozu v KB/s
  `net_ipv6_kbps` FLOAT DEFAULT NULL, -- Rychlost IPv6 provozu v KB/s
  `net_lte_kbps` FLOAT DEFAULT NULL, -- Provoz přes LTE zálohu v KB/s (NULL = žádné LTE zařízení nebo první běh)
  `lte_rsrp` FLOAT DEFAULT NULL, -- Síla LTE signálu v dBm (NULL = modem hodnotu nehlásí)
  -- Hodnoty, které agenti posílali každou minutu, ale ukládal se jen
  -- poslední snímek v last_details - takže šlo vidět aktuální číslo,
  -- ale ne jestli je to špička nebo normál.
  `wan_latency_ms` FLOAT DEFAULT NULL,
  `dns_latency_ms` FLOAT DEFAULT NULL,
  `entropy_avail` INT DEFAULT NULL,
  `lte_rsrq` FLOAT DEFAULT NULL,
  `lte_rssi` FLOAT DEFAULT NULL,
  `lte_sinr` FLOAT DEFAULT NULL,
  `lte_uptime_secs` INT DEFAULT NULL,
  `ups_battery_pct` FLOAT DEFAULT NULL,
  `conntrack_count` INT DEFAULT NULL,
  `dhcp_leases_count` INT DEFAULT NULL,
  `dhcp_reservations_count` INT DEFAULT NULL,
  `tailscale_peers` INT DEFAULT NULL,
  `wireguard_peers` INT DEFAULT NULL,
  `openvpn_tunnels` INT DEFAULT NULL,
  `ram_used_mb` FLOAT DEFAULT NULL,
  `ram_free_mb` FLOAT DEFAULT NULL,
  `ram_available_mb` FLOAT DEFAULT NULL,
  `ram_total_mb` FLOAT DEFAULT NULL,
  `wan_link_mbit` FLOAT DEFAULT NULL,
  `wan_uptime_secs` INT DEFAULT NULL,
  `log_errors_24h` INT DEFAULT NULL,
  `log_warnings_24h` INT DEFAULT NULL,
  `btrfs_errors` INT DEFAULT NULL,
  `sqm_download_kbps` FLOAT DEFAULT NULL,
  `sqm_upload_kbps` FLOAT DEFAULT NULL,
  `fw_accepted` BIGINT DEFAULT NULL, -- kumulativní počítadlo; graf kreslí přírůstek, viz metric_series
  `fw_dropped` BIGINT DEFAULT NULL, -- kumulativní počítadlo; graf kreslí přírůstek, viz metric_series
  `fw_rejected` BIGINT DEFAULT NULL, -- kumulativní počítadlo; graf kreslí přírůstek, viz metric_series
  `dns_queries` BIGINT DEFAULT NULL, -- kumulativní počítadlo; graf kreslí přírůstek, viz metric_series
  `dns_cache_hits` BIGINT DEFAULT NULL, -- kumulativní počítadlo; graf kreslí přírůstek, viz metric_series
  `dns_cache_misses` BIGINT DEFAULT NULL, -- kumulativní počítadlo; graf kreslí přírůstek, viz metric_series
  `tcp_retrans` BIGINT DEFAULT NULL, -- kumulativní počítadlo; graf kreslí přírůstek, viz metric_series
  `oom_kills` BIGINT DEFAULT NULL, -- kumulativní počítadlo; graf kreslí přírůstek, viz metric_series
  `sqm_dropped` BIGINT DEFAULT NULL, -- kumulativní počítadlo; graf kreslí přírůstek, viz metric_series
  `wan_reconnect_count` BIGINT DEFAULT NULL, -- kumulativní počítadlo; graf kreslí přírůstek, viz metric_series
  -- WAN path (OpenWrt). The five counters below are STEPS: new events since the
  -- previous report, NULL across a reboot or a change of the WAN device. A day
  -- is their sum (avg_val x samples in metrics_daily), never an average.
  `cpu_core_max` FLOAT DEFAULT NULL, -- %, busiest CPU core over the minute
  `cpu_core_max_softirq` FLOAT DEFAULT NULL, -- %, irq+softirq share of that core
  `wan_rx_mbps` FLOAT DEFAULT NULL, -- Mbit/s, download on the WAN device
  `wan_tx_mbps` FLOAT DEFAULT NULL, -- Mbit/s, upload on the WAN device
  `wan_errors` INT DEFAULT NULL, -- step: rx+tx errors of the physical WAN port
  `wan_drops` INT DEFAULT NULL, -- step: rx+tx drops (includes unhandled protocols - evidence, no rule reads it)
  `wan_ring_drops` INT DEFAULT NULL, -- step: rx_discard+rx_overrun, written only when the hourly path check ran
  `wan_link_flaps` INT DEFAULT NULL, -- step of carrier_down_count: how often the WAN port lost its link
  `conntrack_drops` INT DEFAULT NULL, -- step of the conntrack `drop` counter only
  `agent_run_ms` INT DEFAULT NULL, -- wall time of the previous agent run
  `clock_skew_s` INT DEFAULT NULL, -- abs(receive time - agent_time); absolute so that a weekly mean cannot cancel out
  `agent_prev_cpu_ms` INT DEFAULT NULL, -- CPU time (user+sys, children included) of the previous agent run; NULL = not measured (agent <= 0.1.8, first run, killed run)
  -- The WAN port's own counters (agent 0.1.13): hourly STEPS of `ethtool -S`,
  -- written only when the hourly path check ran, like wan_ring_drops.
  `wan_rx_overrun` INT DEFAULT NULL, -- step of rx_overrun: frames lost because the receive FIFO was full
  `wan_rx_discard` INT DEFAULT NULL, -- step of rx_discard: address filtering OR a resource error
  `wan_crc_errors` INT DEFAULT NULL, -- step of bad_crc_event: damaged frames from the line or the module
  `wan_mac_rx_errors` INT DEFAULT NULL, -- step of mac_receive_error: receive errors the MAC saw on the line
  `wan_refill_errors` INT DEFAULT NULL, -- step of refill_errors: receive buffers the driver could not refill
  `wan_oversize` INT DEFAULT NULL, -- step of oversize_received: frames longer than the port takes (MTU mismatch)
  `speedtest_active` TINYINT DEFAULT NULL, -- 1 = a speed test ran or its result was waiting in that minute, 0 = none; NULL = not reported
  `checked_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE,
  INDEX (`checked_at`),
  INDEX (`monitor_id`, `checked_at`),
  -- Krycí index pro statistiku anomálií (AVG/STDDEV nad 30 dny). Bez něj
  -- je to full scan tabulky, která má přes 60 sloupců.
  INDEX `idx_vpsm_cover_cpuram` (`monitor_id`, `checked_at`, `cpu_usage`, `ram_usage`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_subscriptions` (
  `user_id` INT NOT NULL,
  `monitor_id` INT NOT NULL,
  `email_notifications` TINYINT(1) DEFAULT 1,
  `sms_notifications` TINYINT(1) DEFAULT 0,
  `whatsapp_notifications` TINYINT(1) DEFAULT 0,
  `telegram_notifications` TINYINT(1) DEFAULT NULL, -- NULL = stored while the account had no chat, on once it has one
  PRIMARY KEY (`user_id`, `monitor_id`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which users may see which monitors. A monitor can belong to several users;
-- an admin sees every monitor, a user only the assigned ones. Separate from
-- user_subscriptions: wanting alerts about a monitor is not access to it.
CREATE TABLE IF NOT EXISTS `monitor_users` (
  `monitor_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`monitor_id`, `user_id`),
  KEY `idx_monitor_users_user` (`user_id`),
  FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `settings` (
  `key_name` VARCHAR(50) PRIMARY KEY,
  `key_value` TEXT DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- No account is created here. The repository is public, so any password
-- written into this file is known to everyone, and an install that forgot to
-- change it was open to anyone who read it. A fresh database has an empty
-- users table: /app/setup (api.php?action=setup) then creates the first
-- administrator with a password the installer chooses, and that action is
-- refused as soon as any account exists.

CREATE TABLE IF NOT EXISTS `metric_annotations` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `monitor_id` INT NOT NULL,
  `metric_key` VARCHAR(30) NOT NULL,
  `timestamp` DATETIME NOT NULL,
  `note` TEXT NOT NULL,
  `created_by` INT DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE,
  INDEX (`monitor_id`, `metric_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `incidents` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `title` VARCHAR(255) NOT NULL,
  `impact` VARCHAR(20) DEFAULT 'minor', -- 'minor', 'major', 'critical'
  `status` VARCHAR(20) DEFAULT 'investigating', -- 'investigating', 'identified', 'monitoring', 'resolved'
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `resolved_at` DATETIME DEFAULT NULL,
  `monitor_id` INT DEFAULT NULL, -- Incident může být navázaný na konkrétní monitor (NULL = ruční / obecný)
  `acknowledged_by` VARCHAR(64) DEFAULT NULL, -- Kdo incident převzal (NULL = zatím nikdo)
  `acknowledged_at` DATETIME DEFAULT NULL,
  `postmortem` TEXT DEFAULT NULL, -- Rozbor po vyřešení
  `escalated_at` DATETIME DEFAULT NULL -- Kdy byl incident eskalován (NULL = nikdy; brání opakování při každém běhu cronu)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `incident_updates` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `incident_id` INT NOT NULL,
  `status` VARCHAR(20) NOT NULL,
  `message` TEXT NOT NULL,
  `message_en` TEXT DEFAULT NULL, -- the same in English, NULL = said in one language only
  `automatic` TINYINT(1) DEFAULT NULL, -- 1 = the app wrote it by itself, 0 = a person, NULL = from before this column
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`incident_id`) REFERENCES `incidents`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What an administrator tells everybody on the status page, until ends_at.
CREATE TABLE IF NOT EXISTS `announcements` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `message` TEXT NOT NULL,
  `message_en` TEXT DEFAULT NULL, -- the same in English, NULL = said in one language only
  `kind` VARCHAR(10) NOT NULL DEFAULT 'info', -- 'info', 'warning'
  `ends_at` DATETIME NOT NULL,
  `created_by` VARCHAR(64) DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_ends_at` (`ends_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `agent_actions` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `monitor_id` INT NOT NULL,
  `action_type` VARCHAR(50) NOT NULL,
  `service_name` VARCHAR(128) DEFAULT NULL, -- jen pro restart_service
  `automatic` TINYINT(1) NOT NULL DEFAULT 0, -- 1 = the monitoring itself (service_restart.php), 0 = an administrator
  `status` VARCHAR(20) NOT NULL DEFAULT 'pending', -- 'pending', 'sent', 'executed', 'failed'
  `result_message` TEXT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `sent_at` DATETIME DEFAULT NULL, -- when the agent got it, NULL for one it never came for
  `executed_at` DATETIME DEFAULT NULL,
  FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `monitor_interface_traffic` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `monitor_id` INT NOT NULL,
  `iface` VARCHAR(64) NOT NULL,
  `date` DATE NOT NULL,
  `rx_bytes_total` DOUBLE DEFAULT 0,
  `tx_bytes_total` DOUBLE DEFAULT 0,
  `rx_packets_total` BIGINT DEFAULT 0,
  `tx_packets_total` BIGINT DEFAULT 0,
  `last_rx_bytes` DOUBLE DEFAULT 0,
  `last_tx_bytes` DOUBLE DEFAULT 0,
  `last_rx_packets` BIGINT DEFAULT 0,
  `last_tx_packets` BIGINT DEFAULT 0,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE,
  UNIQUE INDEX `idx_monitor_iface_date` (`monitor_id`, `iface`, `date`),
  INDEX `idx_date` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Denní agregace dostupnosti.
-- Syrové logy se po 30 dnech mažou, takže roční SLA se počítá odsud - jinak
-- by „rok" vždycky znamenal posledních třicet dní. 2 190 řádků za rok proti
-- 2,95 milionu syrových kontrol.
CREATE TABLE IF NOT EXISTS `uptime_daily` (
  `monitor_id` INT NOT NULL,
  `day` DATE NOT NULL,
  `checks_total` INT NOT NULL DEFAULT 0,
  `checks_up` INT NOT NULL DEFAULT 0,
  `checks_down` INT NOT NULL DEFAULT 0,
  `checks_warning` INT NOT NULL DEFAULT 0,
  `avg_response_ms` FLOAT DEFAULT NULL, -- NULL = za ten den se odezva nezměřila
  -- Den v ČASE (W1-B1), ne v řádcích: sekundy podle stavu. silent = agent
  -- mlčel (počítá se jako výpadek), unmeasured = nikdo neměřil (mimo procento).
  -- NULL = den z doby před časovým souhrnem, zná jen počty kontrol.
  `secs_up` INT DEFAULT NULL,
  `secs_down` INT DEFAULT NULL,
  `secs_warning` INT DEFAULT NULL,
  `secs_silent` INT DEFAULT NULL,
  `secs_maintenance` INT DEFAULT NULL,
  `secs_unmeasured` INT DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`monitor_id`, `day`),
  KEY `idx_uptime_daily_day` (`day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Denní agregace metrik agentů.
-- Syrové vps_metrics se po 30 dnech mažou, takže bez tohohle by nešlo
-- odpovědět na "jak rostlo zaplnění disku za půl roku" - a odhad "disk bude
-- plný za X dní" by se navždy počítal nejvýš z třiceti dnů.
-- Odeslane notifikace: co, komu, kterym kanalem a jestli to proslo.
-- Bez tehle tabulky nesla po vypadku zodpovedet otazka "dorazil ten alert?"
-- a kanal, ktery tydny selhava, vypadal presne jako kanal, na kterem je klid.
CREATE TABLE IF NOT EXISTS `notification_log` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `monitor_id` INT DEFAULT NULL,
  `status` VARCHAR(32) NOT NULL,
  `channel` VARCHAR(24) NOT NULL,
  `recipient` VARCHAR(190) DEFAULT NULL,
  `ok` TINYINT(1) NOT NULL DEFAULT 0,
  `error_message` VARCHAR(255) DEFAULT NULL,
  -- Written inside send_email(), so this table is no longer alerts only.
  `kind` VARCHAR(32) NOT NULL DEFAULT 'other', -- alert, digest, invitation, password_reset, ... (bk_notification_kinds)
  `subject` VARCHAR(190) DEFAULT NULL, -- the only part of a message ever stored; the body never is
  `method` VARCHAR(16) DEFAULT NULL, -- 'smtp' = an authenticated server confirmed it, 'fallback' = only handed to the local mail(), NULL = nothing confirmed a route (a failed attempt)
  `delivery` VARCHAR(8) DEFAULT NULL, -- sent = the provider confirmed it took the message, failed, unknown = nobody confirmed, skipped; NULL = an older row, derived when read
  `provider_reply` VARCHAR(190) DEFAULT NULL, -- the provider's own words, without the message, phone numbers or keys
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_notif_monitor` (`monitor_id`, `id`),
  KEY `idx_notif_created` (`created_at`),
  KEY `idx_notif_kind` (`kind`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The monitors of a message about several of them. Its row in
-- notification_log has no monitor_id then.
CREATE TABLE IF NOT EXISTS `notification_log_monitors` (
  `log_id` INT NOT NULL,
  `monitor_id` INT NOT NULL,
  PRIMARY KEY (`log_id`, `monitor_id`),
  KEY `idx_notif_monitors_monitor` (`monitor_id`),
  CONSTRAINT `fk_notif_monitors_log` FOREIGN KEY (`log_id`) REFERENCES `notification_log`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_notif_monitors_monitor` FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Alerts that wait for the others of the same run, so that an outage of ten
-- sites is one message (bk_alert_flush), or for the end of the quiet hours. A
-- row is deleted once it was sent.
CREATE TABLE IF NOT EXISTS `alert_queue` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `monitor_id` INT NOT NULL,
  `status` VARCHAR(32) NOT NULL,
  `reason` TEXT NOT NULL,
  `occurred_at` DATETIME NOT NULL, -- when the state changed by the clock of PHP, the time a message prints
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP, -- how old a row is, by the clock of the database
  `claimed_at` TIMESTAMP NULL DEFAULT NULL, -- when a process took it to send it, by the same clock
  `batch` CHAR(16) DEFAULT NULL, -- which one
  `tries` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `held` TINYINT(1) NOT NULL DEFAULT 0, -- 1 = came in quiet hours and waits for their end
  CONSTRAINT `fk_alert_queue_monitor` FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `metrics_daily` (
  `monitor_id` INT NOT NULL,
  `day` DATE NOT NULL,
  `metric_key` VARCHAR(30) NOT NULL,
  `min_val` FLOAT DEFAULT NULL,
  `avg_val` FLOAT DEFAULT NULL,
  `max_val` FLOAT DEFAULT NULL,
  `samples` INT NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`monitor_id`, `day`, `metric_key`),
  KEY `idx_metrics_daily_day` (`day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kdo v danou chvíli žral CPU a paměť.
--
-- Agenti posílají top 5 procesů podle CPU a top 5 podle RAM v každém hlášení,
-- ale ukládal se jen poslední snímek do monitors.last_details - další hlášení
-- ho o minutu později přepsalo. Z grafu tedy šlo vidět, že v 19:40 vyskočilo
-- CPU na 90 %, ale ne čím. Tahle tabulka ten snímek uchová v čase.
--
-- Retence je dvoustupňová (viz cron.php): prvních 7 dní všechno, pak se nechají
-- jen vzorky nad prahem. `kept_reason` říká, který stupeň záznam přežil - bez
-- něj by prořezaná historie vypadala jako doba, kdy se nic nedělo.
CREATE TABLE IF NOT EXISTS `process_samples` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `monitor_id` INT NOT NULL,
  `sampled_at` DATETIME NOT NULL,
  -- 'cpu' = z žebříčku podle CPU, 'ram' = podle paměti. Jeden proces může být
  -- v obou; ukládá se dvakrát, protože každý žebříček nese jinou dimenzi.
  `kind` ENUM('cpu','ram') NOT NULL,
  `name` VARCHAR(64) NOT NULL,
  `pid` INT DEFAULT NULL,
  -- NULL = agent tu dimenzi u tohohle procesu nehlásil. Nikdy ne nula.
  -- Jednotky podle toho, co agent skutečně měří: CPU v procentech,
  -- paměť v MB (ps hlásí RSS, ne podíl). NULL = agent tu dimenzi
  -- u tohohle procesu nehlásil. Nikdy ne nula.
  `cpu_pct` FLOAT DEFAULT NULL,
  `ram_mb` FLOAT DEFAULT NULL,
  -- 'raw' = běžný vzorek, 'peak' = přežil prořezání, protože v tu chvíli
  -- byla špička. Po prořezání zbydou v okně jen 'peak' a UI to musí přiznat.
  `kept_reason` ENUM('raw','peak') NOT NULL DEFAULT 'raw',
  PRIMARY KEY (`id`),
  -- Krycí index pro jediný dotaz, který se nad tabulkou dělá: co běželo
  -- na tomhle monitoru v tomhle časovém okně.
  KEY `idx_procsamples_lookup` (`monitor_id`, `sampled_at`, `kind`, `cpu_pct`, `ram_mb`),
  KEY `idx_procsamples_prune` (`sampled_at`, `kept_reason`),
  CONSTRAINT `fk_procsamples_monitor` FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Výsledky měření rychlosti linky (librespeed-cli na routeru).
-- Router si je odkládá do /tmp, tedy do ramdisku - po restartu jsou pryč.
-- Trvalé úložiště je proto tady; unikátní klíč na (monitor, čas měření)
-- zajistí, že opakované odeslání téhož souboru nic nezduplikuje.
-- Retention: rows 400 days, `diagnostics` set to NULL after 90 days
-- (bk_prune_wan_data). At most one Turris result a day plus a weekly agent
-- test per router, so about 425 rows per router per year.
CREATE TABLE IF NOT EXISTS `speedtest_results` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `monitor_id` INT NOT NULL,
  `measured_at` DATETIME NOT NULL,
  `download_mbps` FLOAT DEFAULT NULL,
  `upload_mbps` FLOAT DEFAULT NULL,
  `ping_ms` FLOAT DEFAULT NULL,
  `jitter_ms` FLOAT DEFAULT NULL,
  `server_name` VARCHAR(120) DEFAULT NULL,
  `source` VARCHAR(30) DEFAULT NULL, -- who started the test: 'turris' (the scheduler of Turris OS) or 'agent'
  `iface` VARCHAR(32) DEFAULT NULL, -- device the test was bound to; NULL for a Turris-started test
  `tool` VARCHAR(24) DEFAULT NULL, -- client build, e.g. go-1.0.12 (never the librespeed `client` block)
  `link_mbit` INT DEFAULT NULL, -- WAN port link speed at the time of the test
  `bytes_received` BIGINT DEFAULT NULL, -- NULL = written by an agent before 0.1.7
  `bytes_sent` BIGINT DEFAULT NULL,
  `diagnostics` TEXT DEFAULT NULL, -- whitelisted JSON, at most 2048 B: what the CPU and the WAN port of the router did during the test
  `uplink` VARCHAR(8) DEFAULT NULL, -- which line carried the test as the AGENT measured it: 'wan', 'backup' (LTE) or 'mixed'; NULL = not measured (every row before agent 0.1.11). A guess from an outage is computed at read time and never stored here
  `uplink_source` VARCHAR(12) DEFAULT NULL, -- the evidence behind `uplink`: 'counters' (per-device byte counters during the test); NULL = the agent did not say
  `proto` VARCHAR(5) DEFAULT NULL, -- 'http' or 'https' as the test client used it; NULL = not reported
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE,
  UNIQUE KEY `uniq_speedtest_measurement` (`monitor_id`, `measured_at`),
  KEY `idx_speedtest_measured` (`measured_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical disks of a router: one row per drive, found again by disk_key.
-- The key is a hash of transport, port, sysfs model and size. A serial number
-- or a WWN never leaves the router, so neither can be the identity.
-- Retention: 730 days after last_seen (bk_prune_router_health); the daily rows
-- go with the disk through the foreign key.
CREATE TABLE IF NOT EXISTS `storage_disks` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `monitor_id` INT NOT NULL,
  `disk_key` CHAR(16) NOT NULL, -- sha1(transport|port|sysfs model|size_bytes)[0..16]
  `name` VARCHAR(16) NOT NULL, -- last kernel name (sda); it can change between boots, the key does not
  `transport` VARCHAR(8) NOT NULL, -- sata, usb, nvme, emmc, sd, virtio, other
  `port` VARCHAR(32) DEFAULT NULL,
  `model` VARCHAR(64) DEFAULT NULL, -- sysfs model, cut to 16 characters by the kernel
  `smart_model` VARCHAR(64) DEFAULT NULL, -- full model name from SMART
  `size_bytes` BIGINT UNSIGNED DEFAULT NULL,
  `rotational` TINYINT(1) DEFAULT NULL, -- SMART rotation_rpm > 0 wins over sysfs
  `first_seen` DATETIME NOT NULL,
  `last_seen` DATETIME NOT NULL,
  `replaced_at` DATETIME DEFAULT NULL, -- power-on hours fell by more than 48 h: another drive in the same slot
  `last_sample_at` DATETIME DEFAULT NULL, -- hourly throttle of the daily upsert
  `last_checked_at` INT UNSIGNED DEFAULT NULL, -- smart.checked_at already folded in (dedupes a replayed report)
  `last_power_on_hours` INT UNSIGNED DEFAULT NULL,
  `last_write_sectors` BIGINT UNSIGNED DEFAULT NULL,
  `last_uptime` INT UNSIGNED DEFAULT NULL,
  `alert_state` TEXT DEFAULT NULL, -- JSON latches and baselines of the disk alerts (small, outside the last_details cap)
  UNIQUE KEY `uniq_storage_disk` (`monitor_id`, `disk_key`),
  KEY `idx_storage_disks_seen` (`last_seen`),
  CONSTRAINT `fk_storage_disks_monitor` FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The day of a disk. last_details holds only the latest SMART reading and the
-- next report overwrites it, so without this table "did the bad blocks grow
-- since spring" has no answer. At most one upsert per disk per hour.
-- Retention: 730 days (bk_prune_router_health). 1,000 routers with two disks
-- are about 730,000 rows a year.
CREATE TABLE IF NOT EXISTS `storage_disk_daily` (
  `disk_id` INT NOT NULL,
  `day` DATE NOT NULL,
  `samples` SMALLINT UNSIGNED NOT NULL DEFAULT 0, -- SMART readings folded in
  `smart_passed` TINYINT(1) DEFAULT NULL, -- worst of the day (0 wins)
  `temp_min` SMALLINT DEFAULT NULL,
  `temp_max` SMALLINT DEFAULT NULL,
  `temp_sum` INT DEFAULT NULL,
  `temp_n` SMALLINT UNSIGNED DEFAULT NULL,
  `power_on_hours` INT UNSIGNED DEFAULT NULL,
  `power_cycles` INT UNSIGNED DEFAULT NULL,
  `unsafe_shutdowns` INT UNSIGNED DEFAULT NULL,
  `reallocated_sectors` BIGINT UNSIGNED DEFAULT NULL,
  `pending_sectors` BIGINT UNSIGNED DEFAULT NULL,
  `offline_uncorrectable` BIGINT UNSIGNED DEFAULT NULL,
  `reported_uncorrect` BIGINT UNSIGNED DEFAULT NULL,
  `crc_errors` BIGINT UNSIGNED DEFAULT NULL,
  `runtime_bad_blocks` BIGINT UNSIGNED DEFAULT NULL,
  `media_errors` BIGINT UNSIGNED DEFAULT NULL,
  `error_log_count` INT UNSIGNED DEFAULT NULL,
  `wear_pct` SMALLINT UNSIGNED DEFAULT NULL,
  `emmc_life` TINYINT UNSIGNED DEFAULT NULL, -- max(life_a, life_b)
  `written_bytes` BIGINT UNSIGNED DEFAULT NULL, -- SMART lifetime counter, latest of the day
  `host_written_bytes` BIGINT UNSIGNED DEFAULT NULL, -- kernel counter deltas summed (covers eMMC, which has no SMART)
  `host_written_partial` TINYINT(1) NOT NULL DEFAULT 0, -- a reboot or a 32-bit counter wrap lost part of the day
  PRIMARY KEY (`disk_id`, `day`),
  KEY `idx_sdd_day` (`day`),
  CONSTRAINT `fk_sdd_disk` FOREIGN KEY (`disk_id`) REFERENCES `storage_disks`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Memory of the router recommendation engine between two evaluations: the
-- hysteresis state of an item, the digest week it first went out in, and the
-- mutes. The items themselves are computed on read and never stored.
-- Retention: an unmuted row 90 days after last_seen (bk_prune_router_health).
-- A mute is a decision of the owner and goes only with the monitor.
CREATE TABLE IF NOT EXISTS `router_rec_state` (
  `monitor_id` INT NOT NULL,
  -- "<rule_id>" | "<rule_id>:<24g|5g|6g>" | "<rule_id>:r:<sha1(band|ssid)[0..12]>" | "<rule_id>:d:<disk_key>" | "<rule_id>:m:<sha1(mount)[0..12]>" | "<rule_id>:<dl|ul>"
  -- A per-radio key must NOT contain the interface name: on this hardware the
  -- same USB radio was phy3-ap0 one day and phy1-ap0 the next (REAL_FACTS,
  -- "Cron and unstable radio names"), so a mute keyed on the name would be
  -- silently lost at the next reboot and the item would come back. Band plus
  -- SSID survives a rename; the interface name stays a display label in
  -- `subject.radio`.
  `rec_key` VARCHAR(80) NOT NULL,
  `rule_id` VARCHAR(40) NOT NULL,
  `active` TINYINT(1) NOT NULL DEFAULT 0, -- held at the last saved evaluation (hysteresis memory)
  `severity` VARCHAR(10) DEFAULT NULL,
  `first_seen` DATETIME DEFAULT NULL,
  `last_seen` DATETIME DEFAULT NULL,
  `first_digest_week` CHAR(8) DEFAULT NULL, -- "2026-W39": week the item first went out; NULL again once it stops
  `raised_digest_week` CHAR(8) DEFAULT NULL, -- week its severity last rose
  `muted_at` DATETIME DEFAULT NULL,
  `muted_by` VARCHAR(50) DEFAULT NULL,
  `muted_severity` VARCHAR(10) DEFAULT NULL, -- a mute hides the item only up to this severity
  `mute_reason` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`monitor_id`, `rec_key`),
  KEY `idx_rec_state_seen` (`last_seen`),
  CONSTRAINT `fk_rec_state_monitor` FOREIGN KEY (`monitor_id`) REFERENCES `monitors`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The link from a device to the control panel of its hosting (SolusVM 1, see
-- hosting_panel.php). The key and the hash can also switch the server off, so
-- no answer of the API carries them, nor does the exported configuration.
CREATE TABLE IF NOT EXISTS `hosting_links` (
  `asset_id` INT NOT NULL PRIMARY KEY,
  `panel_origin` VARCHAR(255) NOT NULL, -- https://host[:port]
  `api_key` VARCHAR(255) NOT NULL,
  `api_hash` VARCHAR(255) NOT NULL,
  `state` VARCHAR(10) DEFAULT NULL, -- online, offline or disabled, NULL when the last question brought none or nobody has asked
  `error` VARCHAR(20) DEFAULT NULL, -- why it brought none (bk_solusvm_verdict)
  `detail` VARCHAR(255) DEFAULT NULL, -- in the words of the panel or of curl
  `checked_at` DATETIME DEFAULT NULL,
  `offline_since` DATETIME DEFAULT NULL, -- the first of the offline answers in a row (bk_hosting_ask)
  `auto_start` TINYINT(1) NOT NULL DEFAULT 0, -- cron may switch the server on (bk_hosting_run)
  `told` VARCHAR(100) NOT NULL DEFAULT '', -- what was asked and told in this outage (bk_hosting_run_device)
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_hosting_links_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every command to switch a linked server on, written down before it is sent.
-- The limits of the automatic start are counted here, which is why a new key
-- in hosting_links does not reset them.
CREATE TABLE IF NOT EXISTS `hosting_starts` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `asset_id` INT NOT NULL,
  `automatic` TINYINT(1) NOT NULL, -- 1 = cron, 0 = a person
  `user_id` INT DEFAULT NULL, -- the account that is no administrator and may do so (hosting_starters), 0 once it is deleted, else NULL
  `requested_at` DATETIME NOT NULL,
  `result` VARCHAR(20) DEFAULT NULL, -- accepted, or why not (bk_solusvm_verdict), NULL until the panel answers, for good when the run ended before that
  `detail` VARCHAR(255) DEFAULT NULL,
  `back_at` DATETIME DEFAULT NULL, -- when the server was heard again
  KEY `idx_hosting_starts_asset` (`asset_id`, `requested_at`),
  CONSTRAINT `fk_hosting_starts_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which users may switch a linked server on, as an administrator allowed it.
-- Only for as long as they see a monitor of the device: a right that ended is
-- deleted (bk_hosting_tidy_users), so it does not come back by itself.
CREATE TABLE IF NOT EXISTS `hosting_starters` (
  `asset_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`asset_id`, `user_id`),
  KEY `idx_hosting_starters_user` (`user_id`),
  CONSTRAINT `fk_hosting_starters_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_hosting_starters_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The registered names the monitored websites run on, see domains.php.
CREATE TABLE IF NOT EXISTS `domains` (
  `name` VARCHAR(190) NOT NULL PRIMARY KEY, -- "example.cz" of www.example.cz
  `ends_on` DATE DEFAULT NULL, -- the day its registration ends
  `answered_at` DATETIME DEFAULT NULL, -- when the registry last gave that day, NULL = an administrator typed it in
  `watched` TINYINT(1) NOT NULL DEFAULT 1, -- 0 = nobody is warned about it
  `asked_at` DATETIME DEFAULT NULL, -- when the registry was last asked
  `registry` VARCHAR(12) DEFAULT NULL, -- what came of it (bk_domain_verdict, bk_domains_ask)
  `seen_at` DATETIME DEFAULT NULL, -- when DNS last had it or the registry last gave its day, NULL = never
  `told` SMALLINT DEFAULT NULL, -- the last step told, in days (bk_domain_step)
  `tried_at` DATETIME DEFAULT NULL, -- when a message about the next one went out that nobody took yet
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Profily metrik (presety) - sdílené nastavení, které jde přiřadit víc monitorům.
-- Public e-mail subscriptions (double opt-in; token hashes only).
CREATE TABLE IF NOT EXISTS `public_subscribers` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `email` VARCHAR(190) NOT NULL,
  `lang` VARCHAR(5) NOT NULL DEFAULT 'cs',
  `confirm_token_hash` CHAR(64) DEFAULT NULL,
  `confirmed_at` DATETIME DEFAULT NULL,
  `unsubscribe_token` CHAR(48) NOT NULL,
  `created_ip` VARCHAR(45) DEFAULT NULL,
  `confirm_sent_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_pub_sub_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2FA recovery codes - one-time sign-in codes; only sha256 hashes are stored.
CREATE TABLE IF NOT EXISTS `totp_recovery_codes` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `code_hash` CHAR(64) NOT NULL,
  `used_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_trc_user` (`user_id`),
  CONSTRAINT `fk_trc_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `metric_presets` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(80) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `service_type` VARCHAR(32) DEFAULT NULL,
  `metrics` TEXT DEFAULT NULL, -- JSON pole klíčů metrik
  `cpu_threshold` INT DEFAULT NULL, -- NULL = preset práh neřeší a nechá hodnotu na monitoru
  `ram_threshold` INT DEFAULT NULL,
  `hdd_threshold` INT DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_preset_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Veřejné stavové stránky: vlastní výběr monitorů, slug a viditelnost.
CREATE TABLE IF NOT EXISTS `status_pages` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `title` VARCHAR(120) NOT NULL,
  `slug` VARCHAR(60) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `is_public` TINYINT(1) NOT NULL DEFAULT 1,
  `monitor_ids` TEXT DEFAULT NULL, -- JSON pole ID; prázdné = stránka ukazuje všechny monitory
  -- JSON s volbami zobrazení (showRegions, showEvents, showIncidents,
  -- showUptime, detailLevel). NULL = výchozí, tedy ukázat všechno - stránky
  -- založené před touto volbou se nesmí změnit.
  `display_options` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_status_page_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
