/**
 * What a monitor TYPE can ever report, and how a human calls that type.
 *
 * The asset detail used to build the same page for everything: five hero
 * tiles, a chart frame and a process card, whatever the monitor was. On an
 * `agent_service` four of the five tiles said "—", the chart frame said the
 * database is empty and the process card said no agent is connected - while
 * the service runs UNDER an agent. Two thirds of the page claimed "nothing
 * here" about values that type never measures in the first place.
 *
 * The rule the page follows: a tile or card is rendered when the type CAN
 * report the value (then an honest "—" until it arrives) or when a value is
 * actually there; a value the type can never produce gets no tile at all.
 * Never a zero - the honest-data rule holds either way.
 *
 * Prior art: `bk_get_type_card_profile()` (apps/status/functions.php) gave the
 * legacy PHP page a per-type card list. It falls back to the `vps` profile for
 * an unknown type, which would HIDE tiles of a type this table does not know
 * yet; here an unknown type is permissive instead - it keeps everything.
 *
 * Evidence for the "never" answers, from the server:
 * - `agent_service`: `bk_apply_agent_service_result()` writes `response_time`
 *   NULL on every log row, and no `vps_metrics` row is ever keyed to it.
 * - `heartbeat`: cron.php writes NULL on purpose ("Heartbeats measure no
 *   response time - at best one could measure signal delay").
 * - `openwrt`: nothing pings it, but its agent measures the line itself
 *   (`wan_latency_ms`), so it CAN report a latency.
 * - `vps`: nothing pings it and no server agent measures one, so
 *   `response_time` is NULL on every log row.
 */
type TranslateFn = (key: string, params?: Record<string, string | number> | string, fallback?: string) => string;

/** Where this monitor's process ranking is collected. */
export type ProcessSource = 'own' | 'parent' | 'none';

/** How the RAM number of this type is expressed. */
export type RamUnit = 'percent' | 'mb';

export interface MonitorTypeProfile {
  /** The type measures a response time of its own. */
  latency: boolean;
  /** Share of a machine's CPU (or of a host's CPU, for one process). */
  cpu: boolean;
  /** false = the type has no memory reading at all. */
  ram: false | RamUnit;
  /** Filesystem usage of the machine. */
  disk: boolean;
  /** A board or SoC temperature sensor. */
  temperature: boolean;
  /** Whose process ranking answers "what is busy here". */
  processes: ProcessSource;
  /** The type stores a metric history, so an empty chart frame means "no data yet". */
  timeSeries: boolean;
  /** The card of its own that its device's page has. Null: only what an agent reports. */
  card: 'web' | 'teamspeak' | 'minecraft' | 'discord' | 'heartbeat' | null;
}

/** Everything on: what an unknown type may report is not this table's to decide. */
const UNKNOWN: MonitorTypeProfile = {
  latency: true,
  cpu: true,
  ram: 'percent',
  disk: true,
  temperature: true,
  processes: 'own',
  timeSeries: true,
  card: null,
};

/** A check made over the network from the hosting: latency and nothing else. */
const PROBE: MonitorTypeProfile = {
  latency: true,
  cpu: false,
  ram: false,
  disk: false,
  temperature: false,
  processes: 'none',
  timeSeries: true,
  card: null,
};

/** A website: its check has stages, and it may have a certificate. */
const WEBSITE: MonitorTypeProfile = { ...PROBE, card: 'web' };

/** A whole machine an agent reports about. */
const MACHINE: MonitorTypeProfile = {
  latency: true,
  cpu: true,
  ram: 'percent',
  disk: true,
  temperature: true,
  processes: 'own',
  timeSeries: true,
  card: null,
};

const PROFILES: Record<string, MonitorTypeProfile> = {
  web: WEBSITE,
  http: WEBSITE,
  https: WEBSITE,
  port: PROBE,
  dns: PROBE,
  teamspeak: { ...PROBE, card: 'teamspeak' },
  minecraft: { ...PROBE, card: 'minecraft' },
  discord: { ...PROBE, card: 'discord' },
  vps: { ...MACHINE, latency: false },
  openwrt: MACHINE,
  // One process watched by the agent of its server. Its CPU and memory are the
  // process's own (megabytes, not a share of the machine) and come from the
  // parent's rankings; it has no disk, no sensor and no latency of its own.
  agent_service: {
    latency: false,
    cpu: true,
    ram: 'mb',
    disk: false,
    temperature: false,
    processes: 'parent',
    timeSeries: false,
    card: null,
  },
  // A job that reports itself. There is a signal and a deadline, no numbers.
  heartbeat: {
    latency: false,
    cpu: false,
    ram: false,
    disk: false,
    temperature: false,
    processes: 'none',
    timeSeries: false,
    card: 'heartbeat',
  },
};

/** The stored type, lower-cased and trimmed; '' for a monitor without one. */
export function normalizeMonitorType(type: string | null | undefined): string {
  return (type ?? '').trim().toLowerCase();
}

/**
 * Whether an agent reports into this monitor. A server and a router are made
 * for one, but it may report into any other type too: a TeamSpeak monitor with
 * the agent on its machine. The server asks the same way (bk_monitor_has_agent).
 */
export function hasAgent(m: { type?: string | null; agentLastSeen?: number | null }): boolean {
  const kind = normalizeMonitorType(m.type);
  return kind === 'vps' || kind === 'openwrt' || m.agentLastSeen != null;
}

/**
 * Whether the figures the agent left in `details` are only the last known ones.
 * The server takes CPU, RAM and the disk out when they are old and sends the
 * rest of the report as it is. One that does not send `reportOld` yet says at
 * least that the agent went silent.
 */
export function reportIsOld(m: { reportOld?: boolean | null; agentSilent?: boolean | null }): boolean {
  return (m.reportOld ?? m.agentSilent) === true;
}

/**
 * Measurement vantage points (the Cloudflare edge nodes, probes), not things
 * anyone monitors. Told apart by type, like api.php does (`type NOT IN
 * ('node', 'probe')`): the dashboard used to drop anything whose NAME
 * contained "as13335" or "as8075", which also hid a real monitor named so.
 */
export function isProbeMonitor(type: string | null | undefined): boolean {
  const kind = normalizeMonitorType(type);
  return kind === 'node' || kind === 'probe';
}

/**
 * Types the public status page leaves out until the owner turns them on
 * (W1-G3, owner decision 5.3): servers, the home router and the services an
 * agent watches on them. The same list as BK_PRIVATE_BY_DEFAULT_TYPES in
 * apps/status/functions.php, which decides; this only shows a new monitor's
 * switch the way the server will treat it.
 */
const PRIVATE_BY_DEFAULT_TYPES = ['vps', 'openwrt', 'agent_service'];

/** Whether a monitor of this type is on the public page when nobody chose. */
export function isPublicByDefault(type: string | null | undefined): boolean {
  return !PRIVATE_BY_DEFAULT_TYPES.includes(normalizeMonitorType(type));
}

/**
 * Whether the TeamSpeak tiles belong on this monitor: a teamspeak check, or
 * an agent that actually found a TeamSpeak server on its host. It used to be
 * decided by the monitor NAME as well ("donald", the owner's TS host), which
 * gave any renamed or unrelated monitor that happened to match the TS layout.
 * The agents always send the list, so only a non-empty one counts.
 */
export function isTeamSpeakMonitor(m: {
  type: string | null | undefined;
  details?: Record<string, unknown> | null;
}): boolean {
  if (normalizeMonitorType(m.type).includes('teamspeak')) return true;
  const servers = m.details?.teamspeak_servers;
  return Array.isArray(servers) && servers.length > 0;
}

/** What this type can ever report. An unknown type keeps every tile. */
export function monitorTypeProfile(type: string | null | undefined): MonitorTypeProfile {
  return PROFILES[normalizeMonitorType(type)] ?? UNKNOWN;
}

/**
 * A target split at the port it names: "host:port", or "[v6]:port". Null for
 * one without a port, a bare IPv6 address and a URL.
 */
export function splitTarget(target: string): { host: string; port: string } | null {
  const match = /^(\[[^\]]+\]|[^:/]+):(\d+)$/.exec(target.trim());
  return match && { host: match[1], port: match[2] };
}

interface Addressed {
  type?: string | null;
  target?: string | null;
  port?: number | null;
}

/**
 * The address of a monitor as people read it, with the port its check goes to.
 * The same as bk_monitor_address() in apps/status/functions.php: only three
 * types have the port of the check in its own column, and one in the target
 * goes before it. TeamSpeak's column holds the ServerQuery port.
 */
export function monitorAddress(m: Addressed): string {
  const target = m.target ?? '';
  const type = normalizeMonitorType(m.type);
  if (!m.port || !['port', 'minecraft', 'agent_service'].includes(type)) return target;
  if (type === 'agent_service') return target === '' ? `port ${m.port}` : `${target}:${m.port}`;
  const bare = target
    .trim()
    .replace(/^[a-z][a-z0-9+.-]*:\/\//i, '')
    .replace(/[/?#].*$/, '');
  if (splitTarget(bare)) return target;
  return `${bare.includes(':') && !bare.startsWith('[') ? `[${bare}]` : bare}:${m.port}`;
}

/** What is checked and where, the type alone for one without an address. */
export function typeAndAddress(m: Addressed): string {
  return [m.type, monitorAddress(m)].filter(Boolean).join(' · ');
}

/** The category somebody chose, '' for none. A row made without one has the default of its column. */
export function ownCategory(category: string | null | undefined): string {
  const own = (category ?? '').trim();
  return own === 'Ostatní' ? '' : own;
}

/**
 * The name a human uses for a monitor type.
 *
 * The badge on the asset detail printed the raw enum - "Typ: AGENT_SERVICE" -
 * and the parameter list repeated it. The labels follow the admin's own type
 * picker (apps/status/admin.php "Typ monitoringu") so both pages call the same
 * thing by the same name. An unknown type keeps its stored value: inventing a
 * nicer word for something this build does not know would be a claim.
 */
export function monitorTypeLabel(type: string | null | undefined, t: TranslateFn): string {
  switch (normalizeMonitorType(type)) {
    case 'web':
    case 'http':
    case 'https':
      return t('montype.web', 'Web (HTTP/S)');
    case 'port':
      return t('montype.port', 'TCP port');
    case 'dns':
      return t('montype.dns', 'DNS dotaz');
    case 'vps':
      return t('montype.vps', 'Server s agentem');
    case 'openwrt':
      return t('montype.openwrt', 'OpenWrt router');
    case 'agent_service':
      return t('montype.agent_service', 'Služba pod agentem');
    case 'teamspeak':
      return t('montype.teamspeak', 'TeamSpeak server');
    case 'minecraft':
      return t('montype.minecraft', 'Minecraft server');
    case 'discord':
      return t('montype.discord', 'Discord server');
    case 'heartbeat':
      return t('montype.heartbeat', 'Heartbeat (úloha se hlásí)');
    default:
      return (type ?? '').trim() || t('common.unknown', 'Neznámo');
  }
}
