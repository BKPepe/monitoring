/**
 * The shape of data the charts expect.
 *
 * The single place defining the interface between the UI and `api.php`,
 * which `http-source.ts` calls. The types match what `apps/status/api.php`
 * really returns — see `docs/api.md`.
 */

/**
 * Metric keys from `bk_get_metric_registry()` in `functions.php`.
 * The registry is the source of truth; this enum must copy it exactly,
 * otherwise the API returns `{"error":"Unknown metric"}`.
 */
export type MetricKey =
  | 'response_time'
  | 'discord_presence'
  | 'mc_players'
  | 'lte_rsrp'
  | 'cpu'
  | 'ram'
  | 'hdd'
  | 'net'
  | 'net_lte'
  | 'load1'
  | 'load5'
  | 'load15'
  | 'cpu_steal'
  | 'swap'
  | 'disk_io_read'
  | 'disk_io_write'
  | 'net_errors'
  | 'iowait'
  | 'inode_usage'
  | 'ts_clients'
  | 'ts_process_cpu'
  | 'ts_process_ram'
  | 'net_ipv4'
  | 'net_ipv6'
  | 'temperature_c'
  // Agent 0.1.7, Wi-Fi per band (OpenWrt only). The band suffix is part of the
  // key because the registry has one column per band, not a band parameter.
  | 'wifi_noise_24g'
  | 'wifi_noise_5g'
  | 'wifi_noise_6g'
  | 'wifi_busy_24g'
  | 'wifi_busy_5g'
  | 'wifi_busy_6g'
  | 'wifi_busy_other_24g'
  | 'wifi_busy_other_5g'
  | 'wifi_busy_other_6g'
  | 'wifi_weak_clients'
  | 'wifi_wpa2_clients'
  | 'wifi_6e_unserved'
  | 'wifi_5g_capable_24g'
  // Agent 0.1.7, WAN path. wan_errors, wan_drops, wan_ring_drops,
  // conntrack_drops and wan_link_flaps are step metrics: the server sums them
  // per bucket ('step' => true), so a point is "new since then", not a mean.
  | 'cpu_core_max'
  | 'cpu_core_max_softirq'
  | 'wan_rx_mbps'
  | 'wan_tx_mbps'
  | 'wan_errors'
  | 'wan_drops'
  | 'wan_ring_drops'
  | 'conntrack_drops'
  | 'wan_link_flaps'
  | 'agent_run_ms'
  | 'clock_skew_s'
  // Agent 0.1.9: the CPU time of the agent's previous run, in ms.
  | 'agent_prev_cpu_ms'
  // Agent 0.1.13: the WAN port's own counters, hourly step metrics.
  | 'wan_rx_overrun'
  | 'wan_rx_discard'
  | 'wan_crc_errors'
  | 'wan_mac_rx_errors'
  | 'wan_refill_errors'
  | 'wan_oversize';

/** Colour tone of a series. Must match the `--chart-*` tokens. */
export type MetricTone = 'cpu' | 'memory' | 'network' | 'temperature' | 'disk' | 'latency';

export interface MetricPoint {
  /**
   * Unix timestamp in **milliseconds**.
   *
   * `api.php` returns seconds — `http-source.ts` converts to ms so every
   * component does not have to deal with it separately.
   */
  t: number;
  /** Value in the series' unit; `null` = a missing measurement, not zero. */
  v: number | null;
}

export interface MetricSeries {
  key: string;
  label: string;
  unit: string;
  tone: MetricTone;
  points: MetricPoint[];
  /** The series is a prediction, not a measurement — drawn dashed. */
  predicted?: boolean;
  /** Draw as steps: a metric with a handful of values jumps between them, it does not glide (W2-4). */
  step?: boolean;
  /**
   * Mean of the same metric over the window one period earlier, when the
   * server sent it - what the card's trend compares against (lib/trend.ts).
   * Absent = no comparison, and no trend is shown.
   */
  previousAvg?: number | null;
  /**
   * The same metric one period earlier, laid over this window. Drawn dotted
   * and dimmed: it is measured data, but not of the window on the axis, and
   * it must be told apart from the dashed forecast at a glance.
   */
  past?: boolean;
}

/** An event on the chart's timeline (outage, restart, config change). */
export interface ChartEvent {
  /**
   * How serious the event was. An outage or a crossed limit is drawn boldly;
   * everything else stays a quiet dotted line. Matching on the label text
   * would break the moment the interface is read in another language.
   */
  severity?: 'alert' | 'info';
  t: number;
  label: string;
}

/** Input for one chart — one or more series sharing axes. */
export interface ChartData {
  id: string;
  title: string;
  /** Upper Y-axis bound. `null` = derive from the data. */
  yMax: number | null;
  /**
   * Lower bound of the y axis. 0 for anything measured from zero (a share, a
   * rate, a count); null lets the chart derive the range from the data, which
   * is the only way to draw a metric in negative dBm - and the only way a
   * temperature between 45 and 52 degrees is more than a flat line at the
   * bottom of a 0-120 axis.
   */
  yMin?: number | null;
  series: MetricSeries[];
  events?: ChartEvent[];
  /**
   * User-written notes ("deploy happened here"). Drawn as vertical lines like
   * events, but in their own colour - a note is a human's claim, an event is
   * a measured fact, and the chart must not blur the two.
   */
  annotations?: ChartEvent[];
  /**
   * Threshold bands (warning, critical) as horizontal areas.
   *
   * A single line at the critical limit does not tell you whether 78 % is
   * still fine or already on the edge. A band shows it without reading numbers.
   */
  bands?: { from: number; to: number; tone: 'warning' | 'critical'; label: string }[];
  /**
   * Time ranges shaded across the chart (ms) - the router running on its LTE
   * backup. Bytes drawn inside such a band went over the backup, not the
   * primary line.
   */
  periods?: { from: number; to: number; label: string }[];
  /**
   * Spread behind each point of the FIRST series, drawn as a band around the
   * line. Used for daily rollups (90d/1y), where a point is a day's average
   * and the day's real minimum and maximum are otherwise invisible.
   */
  range?: { t: number; min: number | null; max: number | null; samples?: number }[];
  /**
   * Days remaining until full (100 %).
   *
   * Computed by `api.php` with linear regression over 7 days, for `hdd`, `ram`
   * and `inode_usage`. Not computed here.
   */
  daysToFull?: number;
  /**
   * Whether this metric earns a full chart card on the overview. The curated
   * set gets cards; everything else the device reports is listed compactly
   * beneath them, because it is measured every minute and used to be
   * unreachable - the batch response has always carried it.
   */
  featured?: boolean;
  /**
   * Draw the series stacked on top of each other. For two links carrying the
   * same kind of traffic that is the honest picture: the height is the total
   * and each band is one link's share. Stacked areas are also the one case
   * where two fills do not overlap into mud.
   */
  stacked?: boolean;
  /**
   * The period the chart stands for, in ms (lib/chart-window.ts). The time axis
   * is pinned to it, so silence at the end of the window stays visible instead
   * of the axis ending where the data ends. Absent = the axis fits the data.
   */
  window?: { from: number; to: number };
}

/** The periods `api.php` accepts in the `period` parameter. */
export type TimeRange = '15m' | '1h' | '6h' | '24h' | '7d' | '30d';

/**
 * Periods longer than the raw-data retention (30 days). They are read from the
 * `metrics_daily` rollup, so a point is a daily average rather than a single
 * measurement - the server admits this with `resolution: 'daily'`.
 */
export type LongTimeRange = '90d' | '1y';
export type MetricRange = TimeRange | LongTimeRange;

/** Response of `api.php?action=metric_series`. */
export interface MetricSeriesResponse {
  label: string;
  unit: string;
  /** [unix seconds, value] */
  points: [number, number][];
  /** `daily` = points are daily averages, not individual measurements. */
  resolution?: 'daily';
  /**
   * Per-day spread behind a daily average. The server has always sent it for
   * 90d/1y; drawing only the average hid that a day averaging 40 % peaked at
   * 100 %.
   */
  dailyRange?: { ts: number; min: number | null; max: number | null; samples: number }[];
  /** Days until the metric reaches 100 %; absent when there is no projection. */
  daysToFull?: number;
  /**
   * How many different values the series holds (W2-4): 3 or fewer and the
   * page says it in one sentence instead of nine panels. Absent on an older server.
   */
  distinctValues?: number;
  error?: string;
}

/** Context for the metric detail page (`api.php?action=metric_detail`). */
export interface MetricDetail {
  monitor: {
    id: number;
    name: string;
    type: string;
    /** What is being measured (host, URL, address). null = the monitor has none. */
    target: string | null;
    port: number | null;
    /** Where the last check was run from; null for values an agent reports about itself. */
    checkedFrom: string | null;
    assetId: number | null;
  };
  /**
   * `step` (X8): the stored value is already the increment since the previous
   * report, so a bucket is SUMMED, never averaged - true for the step
   * metrics `net_errors`, `wan_errors`, `wan_drops`, `wan_ring_drops`, `wan_link_flaps`,
   * `conntrack_drops` and the six hourly WAN port counters (`wan_rx_overrun`,
   * `wan_rx_discard`, `wan_crc_errors`, `wan_mac_rx_errors`,
   * `wan_refill_errors`, `wan_oversize`). Absent on an older server.
   */
  metric: { key: string; label: string; unit: string; counter: boolean; step?: boolean };
  /** `null` = no threshold is set; no band is drawn in the chart. */
  thresholds: { warning: number | null; critical: number | null };
  /** Which of the thresholds is derived rather than configured by an admin. */
  thresholdsDerived?: { warning: boolean; critical: boolean };
  /**
   * Only metrics this monitor actually reported in its latest measurement.
   * A counter's latest is its latest increment, null when that is unknown.
   */
  related: { key: string; label: string; unit: string; latest: number | null }[];
  /** As far back as asked. `label` is what was recorded with the event, and its type when nothing was. */
  events: { t: number; type: string; label: string }[];
  /**
   * When a router's primary line was down, in ms, sent with `net` and
   * `net_lte`. `to: null` = it lasts. Absent on an older server.
   */
  wanDown?: { from: number; to: number | null }[];
}

/**
 * Response of `api.php?action=metric_heatmap` - hour-by-day grid over the
 * raw-sample window (30 days at most; raw data is pruned after that).
 */
export interface MetricHeatmapResponse {
  label: string;
  unit: string;
  days: {
    /** `YYYY-MM-DD` in the server's timezone. */
    day: string;
    /** 24 cells; `null` = no sample that hour, never zero. */
    hours: (number | null)[];
    /** How many samples each cell's value stands on. */
    samples: number[];
  }[];
  /**
   * First day with a sample (`YYYY-MM-DD`), null = none in the window (W2-4).
   * The grid stays dense over `requestedDays`; the page drops the rows before
   * this day instead of drawing weeks of "no data" for a new metric.
   */
  firstSampleDay?: string | null;
  requestedDays?: number;
  error?: string;
}

/**
 * Response of `api.php?action=metric_correlations` - how the device's other
 * metrics moved together with this one over the selected period.
 */
export interface MetricCorrelationsResponse {
  label: string;
  /** Measurements of this metric the calculation had available. */
  samples: number;
  /** Set when the period is longer than the measurements are kept: only this many last days were compared. */
  cappedDays?: number | null;
  /** Minimum usable pairs below which no coefficient is reported. */
  minPairs: number;
  /** How many metrics were compared in total (the list itself is the top few). */
  total: number;
  correlations: {
    key: string;
    label: string;
    unit: string;
    /**
     * Pearson coefficient in [-1, 1], or `null` when it is undefined -
     * a series that never changed, or too few overlapping samples. Never 0
     * as a stand-in: that would assert the two are unrelated.
     */
    r: number | null;
    pairs: number;
    /** Why `r` is null: `constant` | `few_samples`. */
    reason: string | null;
    /** Family of related columns (load 1/5/15, the RAM columns...); null = a family of its own. */
    family?: string | null;
  }[];
  /** The subject's own family - never compared with itself (W2-4, charts-29). */
  family?: string | null;
  error?: string;
}

/**
 * Response of `api.php?action=link_traffic` - a router's traffic split by
 * link role (primary line vs. LTE backup) and the periods spent on the backup.
 */
export interface LinkTrafficResponse {
  /** `null` = the agent does not report the device for this role (before 0.1.3). */
  primary: LinkTrafficSide | null;
  backup: LinkTrafficSide | null;
  days: number;
  /**
   * Primary-link outages (wan_lost -> wan_restored). Whether traffic really
   * went over the backup during them is what `backup`'s byte counts say - a
   * router with no LTE has outages too. `from`/`to` are unix seconds;
   * `from: null` = began before the window, `to: null` = still down.
   */
  wan_down_periods: { from: number | null; to: number | null; seconds: number }[];
  wan_down_seconds: number;
  wan_down_now: boolean;
  /** Every interface the router reported traffic for, roles or not. */
  interfaces: string[];
  error?: string;
}

export interface LinkTrafficSide {
  iface: string;
  /** `null` = no traffic rows for this device yet. */
  today: { rx_bytes: number; tx_bytes: number } | null;
  '7d': { rx_bytes: number; tx_bytes: number } | null;
  '30d': { rx_bytes: number; tx_bytes: number } | null;
  total: { rx_bytes: number; tx_bytes: number } | null;
}

/** 'public' = the status page's whole fleet; 'app' = only the monitors the signed-in viewer may see. */
export type PublicStatusScope = 'app' | 'public';

/** Response of `api.php?action=public_status`. */
export interface PublicStatus {
  /** The server's one verdict (bk_overall_verdict); 'unknown' = collection stopped or nothing measured. */
  status: 'healthy' | 'degraded' | 'down' | 'maintenance' | 'unknown';
  /** null = no check in the last 30 days yet (fresh install / dead cron), not 100 %. */
  uptimePercent: number | null;
  totalMonitors: number;
  downMonitors: number;
  agentsOnline: number;
  agentsTotal: number;
  /** null = no latency measurement in the last hour yet. */
  avgLatencyMs: number | null;
  lastUpdated: string | null;
  nodes: { name: string; status: 'online' | 'warning' | 'offline'; latencyMs: number | null }[];
}

/*
 * Router health (agent 0.1.7). The objects below arrive inside the monitor
 * detail (`last_details`), sanitized by the server and otherwise unchanged,
 * hence snake_case. Everything is nullable: null = not measured, never zero.
 * A field may also be absent altogether when the router runs an older agent.
 */

export type WifiBand = '2.4GHz' | '5GHz' | '6GHz';

export type WifiEncryption = 'open' | 'owe' | 'wep' | 'wpa' | 'wpa_wpa2' | 'wpa2' | 'wpa2_wpa3' | 'wpa3';

export type WifiBusyState = 'measured' | 'warming_up' | 'unsupported' | 'not_installed';

/** 0 = older than Wi-Fi 4 (802.11a/b/g). */
export type WifiGeneration = 0 | 4 | 5 | 6 | 7;

/** Connected stations by Wi-Fi generation; the highest flag a station shows wins. */
export interface WifiClientGenerations {
  /** Over `ubus` hostapd cannot tell Wi-Fi 7 apart: `wifi7` is null and `wifi6` means "6 or newer". */
  source: 'hostapd_cli' | 'ubus';
  legacy: number | null;
  wifi4: number | null;
  wifi5: number | null;
  wifi6: number | null;
  wifi7: number | null;
}

/** One wireless netdev of `wifi_radios[]`. Aggregates only - no MAC, no BSSID. */
export interface WifiRadio {
  radio?: string | null;
  /** The router's own SSID; null on a disabled radio. */
  ssid?: string | null;
  mode?: 'ap' | 'client' | 'mesh' | 'other' | null;
  /** Derived from the frequency only; a disabled radio has no band. */
  band?: WifiBand | null;
  frequency_mhz?: number | null;
  channel?: number | null;
  /** `NOHT` or `(HT|VHT|HE|EHT)<width>[+80]`, e.g. `HE80`. */
  htmode?: string | null;
  /**
   * Derived by the server from `htmode` (0 = NOHT, 4 HT, 5 VHT, 6 HE, 7 EHT);
   * the app only formats it, so the two can never read an htmode differently.
   */
  generation?: WifiGeneration | null;
  width_mhz?: number | null;
  /** Best of `htmodes_supported`, clamped by the radio's own band; null without a band. */
  supported_generation?: WifiGeneration | null;
  supported_width_mhz?: number | null;
  /** What the card can do, cached daily on the router; null until the cache exists. */
  htmodes_supported?: string[] | null;
  phy_has_6ghz?: boolean | null;
  phy?: string | null;
  encryption?: WifiEncryption | null;
  encryption_enterprise?: boolean | null;
  tx_power?: number | null;
  noise?: number | null;
  clients?: number | null;
  signal_median?: number | null;
  signal_min?: number | null;
  snr_min?: number | null;
  /** Stations at -75 dBm or weaker; a measured 0 when nobody is connected. */
  clients_weak?: number | null;
  weakest_gen?: WifiGeneration | null;
  /** Mean rate of the last frames towards the clients - not a capability. */
  bitrate_tx_avg_mbps?: number | null;
  clients_gen?: WifiClientGenerations | null;
  clients_caps_known?: number | null;
  clients_6ghz_capable?: number | null;
  clients_opclass_known?: number | null;
  /** Only on 2.4 GHz radios. */
  clients_5ghz_capable?: number | null;
  clients_akm_known?: number | null;
  clients_wpa2?: number | null;
  clients_wpa3?: number | null;
  clients_8021x?: number | null;
  busy_pct?: number | null;
  busy_other_pct?: number | null;
  /** Why `busy_pct` is null when it is. */
  busy_state?: WifiBusyState | null;
}

export type DiskTransport = 'sata' | 'usb' | 'nvme' | 'emmc' | 'sd' | 'virtio' | 'other';

/**
 * How the last SMART refresh ended. With `standby`, `error` and `stuck` the
 * values are those of the PREVIOUS reading (`checked_at` says when); with every
 * other state except `ok` and `failing` all values are null.
 */
export type SmartState =
  | 'ok'
  | 'failing'
  | 'standby'
  | 'idle_skipped'
  | 'pending'
  | 'not_installed'
  | 'unsupported'
  | 'error'
  | 'stuck'
  | 'not_applicable';

export interface StorageDiskSmart {
  state: SmartState;
  /** Unix seconds of the reading the VALUES come from, not of the last attempt. */
  checked_at?: number | null;
  exit_bits?: number | null;
  passed?: boolean | null;
  /** false = the drive database does not know this model, so vendor attributes are unreadable. */
  in_drivedb?: boolean | null;
  protocol?: 'ATA' | 'NVMe' | 'SCSI' | null;
  /** Full model name; the sysfs `model` is cut to 16 characters. */
  model?: string | null;
  /** 0 = SSD. */
  rotation_rpm?: number | null;
  temperature_c?: number | null;
  power_on_hours?: number | null;
  power_cycles?: number | null;
  unsafe_shutdowns?: number | null;
  reallocated_sectors?: number | null;
  pending_sectors?: number | null;
  offline_uncorrectable?: number | null;
  reported_uncorrect?: number | null;
  crc_errors?: number | null;
  runtime_bad_blocks?: number | null;
  media_errors?: number | null;
  critical_warning?: number | null;
  available_spare_pct?: number | null;
  /** Percent of the rated life USED (0 = new). */
  wear_pct?: number | null;
  wear_source?: 'devstat' | 'attr231' | 'attr169' | 'attr202' | 'attr233' | 'attr177' | 'nvme' | null;
  /** Lifetime bytes written, as the disk reports them. */
  written_bytes?: number | null;
  written_source?: 'devstat' | 'nvme' | 'attr241' | null;
  error_log_count?: number | null;
  /** 0 = the disk has never run a self-test. */
  selftest_count?: number | null;
}

export interface StorageDiskPartition {
  name: string;
  size_bytes?: number | null;
  /** null = not mounted; then `fstype` and `used_pct` are null too. */
  mount?: string | null;
  fstype?: string | null;
  used_pct?: number | null;
}

/** JEDEC wear codes of an eMMC: `life_*` 1-11 (tenths of the rated life), `pre_eol` 1-3. */
export interface StorageDiskEmmc {
  life_a?: number | null;
  life_b?: number | null;
  pre_eol?: number | null;
}

/** One physical disk of `storage_disks[]`. No serial number or WWN ever leaves the router. */
export interface StorageDisk {
  /** Added by the server: stable id from port + model + size, the same key `storage_history` uses. */
  key?: string | null;
  name: string;
  transport?: DiskTransport | null;
  port?: string | null;
  model?: string | null;
  size_bytes?: number | null;
  rotational?: boolean | null;
  removable?: boolean | null;
  partitions?: StorageDiskPartition[] | null;
  /** null for everything that is not an eMMC. */
  emmc?: StorageDiskEmmc | null;
  smart?: StorageDiskSmart | null;
}

/** `agent_tools`: what the router has installed, so a missing reading can name its package. */
export interface AgentTools {
  smartctl?: boolean | null;
  smart_drivedb?: boolean | null;
  hostapd_cli?: boolean | null;
  iw?: boolean | null;
  librespeed_cli?: boolean | null;
  ethtool?: boolean | null;
  tc?: boolean | null;
  pkg_manager?: 'opkg' | 'apk' | null;
  smart_probe_age_s?: number | null;
  smart_probe_running_s?: number | null;
}

/** One enabled SQM queue on a device of the WAN chain. A rate of null = that direction is not shaped. */
export interface WanSqmQueue {
  iface?: string | null;
  download_kbps?: number | null;
  upload_kbps?: number | null;
  /** null without the `tc` package. */
  egress_dropped?: number | null;
  ingress_dropped?: number | null;
}

/** `wan_path`: how packets travel through the router, re-read hourly on the router. */
export interface WanPath {
  checked_at?: number | null;
  /** What the firewall config asks for ... */
  flow_offloading?: boolean | null;
  flow_offloading_hw?: boolean | null;
  /** ... and whether the loaded ruleset really has a flowtable. */
  flowtable_active?: boolean | null;
  /** The raw uci value; its meaning depends on the release, so nothing judges it. */
  packet_steering?: string | null;
  packet_steering_active?: boolean | null;
  wan_rps_mask?: string | null;
  wan_threaded_napi?: boolean | null;
  /** Cumulative; null without `ethtool`. */
  wan_rx_ring_drops?: number | null;
  /** `[]` = checked, no queue on the WAN device; null = could not check. */
  sqm?: WanSqmQueue[] | null;
  /** The fastest LAN port linked right now - a state, not a capability. */
  lan_port_max_mbit?: number | null;
  /** What the LAN ports can do at most; null until the router can tell. */
  lan_port_cap_mbit?: number | null;
  lan_conduits?: { dev?: string | null; mbit?: number | null }[] | null;
}

/**
 * One socket of the router's own switch (`lan_ports.ports[]`, agent 0.1.8).
 *
 * `link` false means no cable is plugged in or the other end is off; the
 * server then forces the three negotiated values to null, because a dead port
 * cannot have a rate. A port that is linked and has learnt nothing is a
 * different thing entirely and carries `clients: 0`.
 */
export interface LanPort {
  name: string;
  /** null = the router could not tell whether a cable is in. */
  link: boolean | null;
  /** What the two ends agreed on; null without a link or without a reading. */
  speed_mbit: number | null;
  duplex: 'full' | 'half' | null;
  /** What this socket itself can do - a capability, unchanged by today's link. */
  max_mbit: number | null;
  /** What the device at the other end offered. It is why a port runs at 100. */
  partner_max_mbit: number | null;
  /** Addresses learnt behind the port. 0 is a measurement, null is not. */
  clients: number | null;
}

/** The single line a DSA switch shares between all its ports and the CPU. */
export interface LanConduit {
  dev: string;
  link: boolean | null;
  speed_mbit: number | null;
  duplex: 'full' | 'half' | null;
}

/**
 * `lan_ports`: the household's own wiring, read every run on OpenWrt.
 *
 * null = the router reports no ports at all (no DSA switch, or the `bridge`
 * binary is missing); absent = the agent has not reported since the update.
 * The section is never carried over from an older report - a cable picture
 * kept from a report that did not carry it would be a lie a minute later.
 */
export interface LanPorts {
  bridge: string | null;
  ports: LanPort[];
  conduits: LanConduit[];
  /** The agent's own sum over the ports it kept; null when it could not count. */
  clients_total: number | null;
}

/*
 * Router recommendations (`api.php?action=router_recommendations`).
 * The texts are rendered by the server in the request language; the app has
 * no copy of the rule texts.
 */

export type RecommendationSeverity = 'critical' | 'warning' | 'info';

export type RecommendationArea = 'storage' | 'wifi' | 'wan' | 'security' | 'system' | 'packages';

export type RecommendationSubject =
  | { kind: 'router' }
  | { kind: 'wan'; direction: 'dl' | 'ul' }
  | { kind: 'band'; band: WifiBand }
  | { kind: 'radio'; radio: string; band: WifiBand | null; channel: number | null }
  | { kind: 'disk'; diskKey: string; name: string }
  | { kind: 'mount'; mount: string };

export interface RecommendationMute {
  at: string;
  by: string;
  reason: string | null;
  /** Severity at the time of muting; a later rise brings the item back. */
  severity: RecommendationSeverity;
}

export interface RouterRecommendation {
  /** `<rule id>` or `<rule id>:<subject>`; what the mute is stored under. */
  key: string;
  id: string;
  area: RecommendationArea;
  severity: RecommendationSeverity;
  /** The three texts are null on a muted item that no longer fires. */
  title: string | null;
  measured: string | null;
  action: string | null;
  subject: RecommendationSubject;
  params: Record<string, string | number | boolean | null>;
  /** An install or smartctl command named by the action, shown in a copyable block. */
  command: string | null;
  openSince: string | null;
  /** Shown on the live page only, never in the Monday e-mail. */
  pageOnly?: boolean;
  /** It was muted and came back because its severity rose. */
  wasMuted?: boolean;
  /** Only in `muted`: false = the rule does not fire now, the mute is kept. */
  active?: boolean;
  mute?: RecommendationMute | null;
}

export interface RouterRecommendationsResponse {
  monitorId: number;
  /** false = no recommendations can be computed; `reason` says why. */
  applicable: boolean;
  reason: 'agent_old' | 'silent' | 'not_router' | null;
  generatedAt: string;
  window: { from: string; to: string; previousFrom: string; previousTo: string; daysWithData: number } | null;
  canMute: boolean;
  missingPackages: string[];
  items: RouterRecommendation[];
  muted: RouterRecommendation[];
  error?: string;
}

/** Response of `POST api.php?action=router_recommendation_mute`. */
export interface RouterRecommendationMuteResponse {
  ok: boolean;
  key: string;
  muted: boolean;
  /** null after an unmute. */
  mute: RecommendationMute | null;
  error?: string;
}

/** One day of one disk in `storage_history`. A missing value is null, never 0. */
export interface StorageHistoryDay {
  day: string;
  samples: number;
  smartPassed: boolean | null;
  tempMin: number | null;
  tempAvg: number | null;
  tempMax: number | null;
  powerOnHours: number | null;
  powerCycles: number | null;
  unsafeShutdowns: number | null;
  reallocated: number | null;
  pending: number | null;
  offlineUncorrectable: number | null;
  reportedUncorrect: number | null;
  crcErrors: number | null;
  runtimeBadBlocks: number | null;
  mediaErrors: number | null;
  errorLogCount: number | null;
  wearPct: number | null;
  emmcLife: number | null;
  /** Lifetime counter of the disk itself. */
  writtenBytes: number | null;
  /** Bytes the router wrote that day, from the kernel's counters. */
  hostWrittenBytes: number | null;
  /** The day lost part of its counter to a router restart. */
  hostWrittenPartial: boolean;
}

export interface StorageHistoryDisk {
  /** Stable id derived from port + model + size - never from a serial number. */
  key: string;
  name: string;
  transport: DiskTransport | null;
  port: string | null;
  model: string | null;
  smartModel: string | null;
  sizeBytes: number | null;
  rotational: boolean | null;
  firstSeen: string | null;
  lastSeen: string | null;
  replacedAt: string | null;
  present: boolean;
  daily: StorageHistoryDay[];
}

/** Response of `api.php?action=storage_history`. */
export interface StorageHistoryResponse {
  monitorId: number;
  days: number;
  disks: StorageHistoryDisk[];
  error?: string;
}

/*
 * WAN bottleneck (`api.php?action=wan_bottleneck`). The classifier lives on
 * the server only; the app renders what it is told and never re-derives a
 * verdict, so the two cannot drift.
 */

export type WanVerdictClass = 'none' | 'link_limited' | 'cpu_limited' | 'line_limited' | 'inconclusive';

export type WanConfidence = 'high' | 'medium' | 'low';

/** One direction's verdict. An empty object = nothing to judge yet. */
export interface WanVerdict {
  class?: WanVerdictClass;
  /** `plan_reached`, `wan_port`, `packet_path`, `cpu_not_measured`, `no_plan_known`, ... */
  reason?: string;
  confidence?: WanConfidence | null;
  /** Ids of the tests the verdict stands on. */
  basis?: (string | number)[];
  /** The figures behind the sentence; a missing one was not measured. */
  numbers?: Record<string, number | string | boolean | null | string[]>;
}

export interface WanVerdictPair {
  dl: WanVerdict;
  ul: WanVerdict;
}

export interface WanBottleneckTest {
  measuredAt: string;
  /** Who started the test: Turris OS' own schedule or the agent. */
  startedBy: 'turris' | 'agent' | null;
  server: string | null;
  downloadMbps: number | null;
  uploadMbps: number | null;
  /** Port link rate at the time of the test. */
  linkMbit: number | null;
  verdict: WanVerdictPair;
  /** The agent's sanitized diagnostics, snake_case inside; `cpu_measured: false` for a Turris-started test. */
  diagnostics: Record<string, unknown> | null;
}

export interface WanPlan {
  downMbit: number | null;
  upMbit: number | null;
  /** Share of the plan that counts as delivered; null = the default of 85 %. */
  okPct: number | null;
}

export interface WanBottleneckResponse {
  monitorId: number;
  generatedAt: string;
  canEdit: boolean;
  plan: WanPlan;
  /** The router's own probe; not offered by this release, the keys are kept for the wire format. */
  probe: {
    enabledServer: boolean;
    state: Record<string, unknown> | null;
    waitSince: string | null;
    budgetSpent: boolean;
  };
  verdict: WanVerdictPair;
  tests: WanBottleneckTest[];
  wanPath: WanPath | null;
  linkDev: string | null;
  linkMbit: number | null;
  /** null = the agent did not say (older than 0.1.7). */
  tools: { librespeedCli: boolean | null; ethtool: boolean | null; tc: boolean | null };
  error?: string;
}

/** Body of `POST api.php?action=wan_settings_save`. Rates 1-100000, `plan_ok_pct` 30-100, null = not set. */
export interface WanSettingsSaveRequest {
  monitor_id: number;
  plan_down_mbit: number | null;
  plan_up_mbit: number | null;
  plan_ok_pct: number | null;
  /**
   * Consent to the router's own weekly probe. Part of the wire format, but
   * this release has no probe and no toggle, so the app never sends the key
   * and the server keeps what it has stored.
   */
  probe_enabled?: boolean;
}

export interface WanSettingsSaveResponse {
  ok: boolean;
  plan?: WanPlan;
  probe?: { enabledServer: boolean };
  error?: string;
}

/** A device's link to the control panel of its hosting. The key and the hash stay on the server. */
export interface HostingLink {
  /** Scheme, host and port of the panel. */
  panel: string;
  /** null = the last question brought none, or nobody has asked yet (`checkedAt` is null then). */
  state: 'online' | 'offline' | 'disabled' | null;
  /** Why it brought none. */
  error: 'unreachable' | 'certificate' | 'http' | 'not_solusvm' | 'refused' | 'unexpected' | null;
  /** In the words of the panel or of curl. */
  detail: string | null;
  checkedAt: string | null;
  /** Cron may switch the server on when it went off. */
  autoStart: boolean;
  /** The users who see the device. An administrator may switch it on anyway and is not among them. */
  people: HostingPerson[];
  /** The last three start commands of 30 days, the newest first. */
  starts: HostingStart[];
}

export interface HostingPerson {
  id: number;
  name: string;
  /** An administrator lets them switch the server on. */
  mayStart: boolean;
}

/** One command to switch the server on. */
export interface HostingStart {
  at: string;
  /** user = one of HostingLink.people. */
  by: 'cron' | 'admin' | 'user';
  /** The name of such a user, null once the account is gone and for the other two. */
  user: string | null;
  /** Why it did not go through, null when the panel took it. */
  error: HostingLink['error'];
  detail: string | null;
  /** When the server was heard again. It is watched for an hour. */
  backAt: string | null;
}

/** What each of the hosting actions answers: the link as it is now, null when there is none. */
export interface HostingLinkResponse {
  link: HostingLink | null;
}

/** The same server for a user who may switch it on (ApiMonitor.canStartServer). They learn less than an administrator. */
export interface ServerPower {
  /** What the panel has said since the server was last heard and since it took the last command, null when nothing. */
  state: HostingLink['state'];
  /** The panel was of no use. Only an administrator learns why. */
  error: 'unavailable' | null;
  checkedAt: string | null;
  /**
   * What a command would come to now. fine = the monitoring misses nothing on
   * the server, answers = something on it was heard just now, wait = one went
   * out a moment ago, gave_up = the users have used up their three for a day.
   */
  next: 'start' | 'wait' | 'gave_up' | 'answers' | 'fine' | 'maintenance';
  /** When wait or gave_up ends. */
  nextAt: string | null;
  starts: ServerPowerStart[];
}

export interface ServerPowerStart {
  at: string;
  /** user = another user. */
  by: 'you' | 'user' | 'admin' | 'cron';
  error: 'unavailable' | null;
  backAt: string | null;
}

export interface ServerPowerResponse {
  link: ServerPower;
}

/** What a server lets be restarted, read at one of its monitors. */
export interface ServiceRestarts {
  /** The monitor whose agent offers the services, null when none does. */
  agent: { monitorId: number; name: string; seenAt: string | null } | null;
  services: RestartableService[];
  /** The service that is restarted by itself when this monitor is down. */
  rule: string | null;
  /** The last three restarts of 30 days, the newest first. */
  restarts: ServiceRestart[];
}

export interface RestartableService {
  name: string;
  /** In systemd's words, two more for one that cannot be started. null = the agent cannot tell. */
  state:
    | 'active'
    | 'reloading'
    | 'exited'
    | 'inactive'
    | 'failed'
    | 'activating'
    | 'deactivating'
    | 'masked'
    | 'missing'
    | null;
}

export interface ServiceRestart {
  service: string;
  /** By the monitoring itself, not by an administrator. */
  automatic: boolean;
  at: string;
  /** silent = the agent never came for it, or never answered. */
  stage: 'waiting' | 'running' | 'done' | 'failed' | 'silent';
  /** The agent's own words. */
  message: string | null;
}

/** The registered name a monitored website runs on. */
export interface Domain {
  name: string;
  /** Its websites that this account sees. */
  monitorIds: number[];
  /**
   * off = nobody is warned about it, unknown = without the day. After that day:
   * ended = nobody has confirmed it, expired = the registry has, renewing = the
   * registry has extended it on its own. On any day: deleted = the registry is
   * deleting it or has it no more, gone = it has left DNS and no website runs.
   */
  state: 'off' | 'unknown' | 'ok' | 'ending' | 'ended' | 'expired' | 'renewing' | 'deleted' | 'gone';
  /** The day its registration ends, YYYY-MM-DD. */
  endsOn: string | null;
  /** Below zero once it is over. */
  daysLeft: number | null;
  watched: boolean;
  /**
   * Its registry does not publish the day and extends registrations by a year,
   * so a day typed in moves on its own while the domain is in DNS.
   */
  yearly: boolean;
  /** What came of the last question to its registry, or to DNS where that does not say the day. null = not asked yet. */
  registry: 'ok' | 'renewing' | 'deleted' | 'gone' | 'not_found' | 'no_date' | 'no_answer' | 'no_service' | null;
}

export interface DomainsResponse {
  /** The first warning comes this many days ahead, 0 = none does. */
  alertDays: number;
  domains: Domain[];
}

/** One row of `api.php?action=speedtest_history`. */
export interface SpeedtestMeasurement {
  measuredAt: string;
  /** null = the test failed, or the row was damaged by an agent bug before 0.1.7. */
  downloadMbps: number | null;
  uploadMbps: number | null;
  pingMs: number | null;
  jitterMs: number | null;
  server: string | null;
  startedBy: 'turris' | 'agent' | null;
  iface: string | null;
  tool: string | null;
  linkMbit: number | null;
  /**
   * The line that carried the test: measured by agent 0.1.11+ from byte
   * counters ('counters'), guessed by the server because it ran during a WAN
   * outage ('outage'), or unknown (both null). Optional: older servers omit it.
   */
  uplink?: 'wan' | 'backup' | 'mixed' | null;
  uplinkSource?: 'counters' | 'outage' | null;
  proto?: 'http' | 'https' | null;
}

/**
 * One row of the outgoing message log (`api.php?action=notification_log`).
 *
 * Written centrally in `send_email()` and in the channel senders, so the row
 * exists for every attempt - including the ones that failed, which are the
 * half worth reading. It never carries the message body; the recipient is
 * personal data and the endpoint is admin-only.
 */
/** Severity class of an alert row, derived from its status by the server (`bk_alert_color_class`). */
export type AlertTone = 'good' | 'warn' | 'bad';

/**
 * What is known about one delivery. `sent` = the provider confirmed it took the
 * message (not that it reached the phone or the mailbox), `failed` = refused
 * or unreachable, `unknown` = nobody confirmed anything, `skipped` = nothing
 * was due (the daily reminder's quiet day).
 */
export type Delivery = 'sent' | 'failed' | 'unknown' | 'skipped';

export interface OutgoingMessage {
  id: number;
  /** `null` for messages that are not about one monitor (invitation, digest). */
  monitorId: number | null;
  monitorName: string | null;
  /** One message about several monitors names them here, and its `monitorId` is `null`. */
  monitors?: { id: number; name: string }[];
  /** `alert`, `daily_reminder`, `digest`, `invitation`, ... - `other` when the sender named none. */
  kind: string;
  /**
   * For `kind: 'alert'` only: whether the status change was a recovery, a
   * warning or an outage. Every status change is stored as `alert`, so the
   * kind alone cannot tell them apart. Missing from an older server.
   */
  alertTone?: AlertTone | null;
  /** What the alert said about the monitor ('down', 'up'); empty for the other kinds. */
  status: string | null;
  channel: string;
  recipient: string | null;
  /** Whose chat in Telegram the recipient is, `null` when it is nobody's own. Missing from an older server. */
  account?: string | null;
  subject: string | null;
  /** E-mail only: `smtp` = a server acknowledged it, `fallback` = handed to the local mailer. */
  method: string | null;
  /** Not refused. It is NOT "sent": a hand-off nobody confirmed is ok too - see `delivery`. */
  ok: boolean;
  /** Missing from an older server; the page then reads `ok` as unknown or failed, never as sent. */
  delivery?: Delivery;
  /** False for a row written before the result was recorded: its `delivery` is derived, not reported. */
  deliveryRecorded?: boolean;
  /** The provider's own words (CallMeBot's reply, the SMTP queue id), without the message itself. */
  providerReply?: string | null;
  /** Why it failed, or why it is unconfirmed. */
  error: string | null;
  atIso: string;
}

/** The account's own chat in Telegram, as `my_profile` and the telegram_* actions describe it. */
export interface OwnTelegram {
  /** An administrator saved the token of a bot. */
  bot: boolean;
  /** Who the chat is with. `null` = none is linked. */
  name: string | null;
  linkedAt: string | null;
  /** The account's own switch. */
  notifications: boolean;
  /** Until when a code waits for Start. `null` = none does. */
  waitsUntil: string | null;
  /** The shared chat of the settings is the same one, so nothing comes twice. */
  shared: boolean;
  /** How the last message to it ended, `reason` in Telegram's own words. `null` = none was sent yet. */
  last: { result: 'sent' | 'unknown' | 'failed'; at: string; reason: string | null } | null;
}

/**
 * Why the bot cannot be used: there is none, Telegram does not know its token,
 * somebody else reads its messages, or Telegram gave no usable answer.
 */
export type TelegramProblem = 'no_bot' | 'token' | 'taken' | 'no_answer';

/** What each telegram_* action answers. `url` opens the bot with a new code. */
export interface TelegramAnswer {
  telegram: OwnTelegram;
  url: string | null;
  problem: TelegramProblem | null;
}

/** Counts over one time window, as the log's `summary` returns them. */
export interface OutgoingMessageWindow {
  /** Attempts; the reminder's quiet-day rows are not counted. */
  total: number;
  /** Confirmed by the provider. Missing from an older server. */
  sent?: number;
  /** Nobody confirmed them. Missing from an older server. */
  unknown?: number;
  failed: number;
  byChannel: { channel: string; total: number; sent?: number; unknown?: number; failed: number }[];
}

/**
 * One channel that has stopped reaching one recipient (`action=notification_health`).
 * The latest attempt of the last 7 days decides; a later confirmed send clears it.
 */
export interface NotificationProblem {
  channel: string;
  /** Masked: the last three digits of a number, or the first letter and domain of an address. `null` for a webhook. */
  recipient: string | null;
  /** The account the address belongs to, when one does. */
  username: string | null;
  /** `failed` = refused or unreachable; `unknown` = nobody confirmed (incl. a CallMeBot quota at 0). */
  state: 'failed' | 'unknown';
  /** The first attempt after the last confirmed one. */
  sinceIso: string;
  lastAtIso: string;
  /** Attempts since the last confirmed one. */
  count: number;
  lastReason: string | null;
  /** The last confirmed send in the window; `null` = none in 7 days. */
  lastSentAtIso: string | null;
  /** Derived from a row that predates recording the provider's reply. */
  legacy: boolean;
}

/** What `action=notification_health` returns. */
export interface NotificationHealth {
  problems: NotificationProblem[];
  windowDays: number;
  /** Only the newest 5000 attempts were read. */
  truncated: boolean;
}

/** What config.php printed while it loaded; the server holds these bytes back from every response. */
export interface ConfigOutput {
  bytes: number;
  /** `before_open_tag`, `after_close_tag` and/or `inside` (an echo or a displayed PHP notice). */
  where: string[];
  /** The first 16 bytes, control bytes escaped, anything token-like masked. */
  excerpt: string;
}

/** The cron's last check of the site's own public API and of config.php's output. */
export interface SelfCheck {
  /**
   * `ok`, `failed`, `recovering` (an announced failure passed once; the
   * recovery is announced after the second pass in a row, and /app shows
   * nothing meanwhile) or `unconfigured` (no site_url, so the check cannot run).
   */
  state: string;
  url: string | null;
  checkedAt: string | null;
  /** Failed checks in a row. */
  failures: number;
  since: string | null;
  reason: string | null;
  lastOkAt: string | null;
  alertAttemptAt: string | null;
  /** `sent`, `unknown`, `failed` or `no_channel`; `null` = no notice yet (it waits for a second failure). */
  alertResult: string | null;
}

/** What `action=site_health` returns. */
export interface SiteHealth {
  configOutput: ConfigOutput | null;
  /** `null` before the cron's first check (or from an older server). */
  selfCheck?: SelfCheck | null;
  /** The hidden files of the package that are not on the server. An older one does not say. */
  missingFiles?: string[];
}

/** What `action=update_status` returns. */
export interface UpdateStatus {
  /** The release on the server, `null` for a copy that was not installed from a released ZIP. */
  running: string | null;
  /** The version of such a copy, when it has one. */
  build: string | null;
  /** Whether the server asks GitHub for new releases. */
  watched: boolean;
  /** A release newer than the running one. */
  newer: string | null;
  askedAt: string | null;
  answeredAt: string | null;
  /** Why the last question failed: `refused`, `no_package` or `no_answer`. */
  problem: string | null;
}

/** A page of the log plus the values the filters offer. */
export interface OutgoingMessagePage {
  entries: OutgoingMessage[];
  /** Id to pass as `before_id` for the next page; `null` = this was the last one. */
  nextCursor: number | null;
  /** Kinds and channels that really occur in the log - the filters offer no empty option. */
  kinds: string[];
  channels: string[];
  /** Only when asked for with `summary=1`; `null` from a server that does not send it yet. */
  summary: { last24h: OutgoingMessageWindow; last7d: OutgoingMessageWindow } | null;
  /** Alerts the quiet hours hold back, sent with the summary. `untilIso` is `null` once those hours are over. */
  held?: { count: number; untilIso: string | null; monitors: { id: number; name: string }[] } | null;
}

/** The part of `api.php?action=websites_overview` outside the per-monitor SLA map. */
export interface WebsitesOverviewResponse {
  slaGoal?: number;
  /** The server's ssl_alert_days: cron alerts on a certificate this many days before it expires. */
  sslAlertDays?: number;
  monitors?: Record<string, unknown>;
}

/**
 * One finding of `action=findings` (C-12): the attention reasons, the
 * insights and the router recommendations in one feed, worst first.
 */
// 'tip': the knowledge-base tips (CR-9b), sent since the w2m server.
// 'update': what waits to be installed or for a restart, always information.
export type FindingSource =
  'status' | 'certificate' | 'domain' | 'check' | 'metric' | 'tip' | 'agent' | 'insight' | 'router' | 'update';

export interface Finding {
  /** `<source>:<monitorId>:<kind>`. */
  key: string;
  source: FindingSource;
  kind: string;
  severity: 'critical' | 'warning' | 'info';
  monitorId: number;
  monitorName: string;
  monitorType: string;
  /** The server's sentences, in the request's language. */
  title: string;
  detail: string | null;
  action: string | null;
  /** ISO; null when the source does not know since when. */
  since: string | null;
  /** A router recommendation carries its full item: command, mute state. */
  rec?: RouterRecommendation;
  muted?: boolean;
}

export interface FindingsDevice {
  monitorId: number;
  monitorName: string;
  monitorType: string;
  worst: Finding['severity'];
  critical: number;
  warning: number;
  info: number;
  total: number;
}

export interface FindingsResponse {
  findings: Finding[];
  total: number;
  offset: number;
  counts: { critical: number; warning: number; info: number };
  /** Every device with a finding, worst first, over the whole list (not just this page). */
  devices: FindingsDevice[];
  /** Devices looked at: the rest of them had nothing to report. */
  monitorsChecked: number;
  /** Router items the owner muted. */
  muted: Finding[];
  canMute: boolean;
  /** Non-empty = the list is incomplete: a source failed and must be named, not read as "nothing found". */
  sourceErrors: { source: 'attention' | 'router' | 'insight' | 'tip'; monitorId: number | null; error: string }[];
  insightsCachedAt: number | null;
  generatedAt: string;
  /** false = cron does not run: the findings are about the last known states. Absent on an older server. */
  collectionFresh?: boolean;
}
