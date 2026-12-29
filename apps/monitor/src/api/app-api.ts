import type { AnnouncementKind } from '@/lib/announcements';
import { parseFleetHealth, type FleetHealth } from '@/lib/health';
import { STATUS_API } from './http-source';
import { requestSessionRecheck } from './session-recheck';
import { uiText, unreadableText } from './ui-text';
import type {
  DomainsResponse,
  FindingsResponse,
  HostingLinkResponse,
  ServerPowerResponse,
  ServiceRestarts,
  OutgoingMessagePage,
  RouterRecommendationMuteResponse,
  RouterRecommendationsResponse,
  StorageHistoryResponse,
  TelegramAnswer,
  WanBottleneckResponse,
  WanSettingsSaveRequest,
  WanSettingsSaveResponse,
  WebsitesOverviewResponse,
} from './types';

/**
 * Client of the authenticated API (`apps/status/api.php`).
 *
 * Deliberately separate from `http-source.ts`: this is data behind a login,
 * while `api.php` also answers anonymous callers. Mixing them would invite
 * exposing protected content through a public endpoint.
 */

export interface SessionInfo {
  authenticated: boolean;
  user: { id: number; username: string; email: string; role: string; totpEnabled?: boolean | null } | null;
  csrfToken: string | null;
  loginUrl: string;
  /** The OAuth providers this server has a client ID for (bk_oauth_providers() keys). */
  oauthProviders?: string[];
  /** The operator filled in the privacy page (/privacy). Absent on an older server. */
  privacy?: boolean;
}

/**
 * The server a service runs on (monitor_server.php). `state` is the machine's
 * and not that of its monitor, which is also down when a process it watches is
 * missing.
 */
export interface MonitorServer {
  id: number;
  name: string;
  type: string;
  /** agent_silent = something on it answers, only its agent does not. quiet = not heard from for a while. */
  state: 'up' | 'agent_silent' | 'quiet' | 'down' | 'maintenance' | 'paused' | 'new';
  /** Since when it has been down, null otherwise. */
  since: string | null;
  /** When it was last heard, null = never. */
  heardAt: string | null;
}

export interface ApiMonitor {
  id: number;
  name: string;
  type: string;
  target: string;
  port?: number | null;
  /** 'unknown' = an agent-side check whose agent stopped reporting (cron writes it). */
  status: 'up' | 'down' | 'warning' | 'maintenance' | 'paused' | 'unknown';
  /**
   * The shared status vocabulary (C-11, lib/status.ts): 'unknown' split into
   * 'unknown_new' (never reported) and 'unknown_stale' (an agent gone quiet).
   * Absent on an older server - monitorStatusKey() derives it then.
   */
  statusKey?: string;
  category: string | null;
  assetId: number | null;
  assetName: string | null;
  /** When the monitor was archived (ISO). Missing or null = a live monitor. */
  archivedAt?: string | null;
  lastCheck: string | null;
  lastStatusChange: string | null;
  responseMs: number | null;
  cpu: number | null;
  ram: number | null;
  hdd: number | null;
  /** Seconds the monitor has been UP; null when it is not up or never checked. */
  uptimeSeconds: number | null;
  /** Seconds since the last status change, whatever the status; null before the first check. */
  sinceStatusChangeSeconds?: number | null;
  agentLastSeen: number | null;
  /** true = the agent has reported before and is now silent past agent_offline_timeout; null = never reported. */
  agentSilent?: boolean | null;
  /** true = the last report is too old to speak of the machine as it is; null = never reported. Absent on an older server. */
  reportOld?: boolean | null;
  /** The one of its device the agent reports into, so others can be put under it. Absent on an older server. */
  isServer?: boolean;
  /**
   * The server it runs on. Null when it runs on none or the user may not see
   * that one. Absent on an older server, like the two fields below.
   */
  server?: MonitorServer | null;
  /** This outage is its server's: the monitor's own checks did not find it. */
  downWithServer?: boolean;
  /**
   * What an outage is about, from what is known of the server: it is down too
   * (`out`), it runs and the service does not (`runs`), the agent sees the
   * service run there and only the way from outside is closed (`closed`), the
   * hosting never gets to the monitor's address (`reach`), only something else
   * on it answers (`likely`, or `agent` when its agent is silent), or nobody
   * knows yet (`unheard`). Of a server itself: it misses a process (`process`), only
   * its agent went silent (`agent`), or nothing is heard from it (`silent`).
   * The sentence for it comes with action=monitor_insights, in the language of
   * the page.
   */
  advice?: 'out' | 'reach' | 'runs' | 'closed' | 'likely' | 'process' | 'agent' | 'silent' | 'unheard' | null;
  /** The signed-in user may switch the rented server it runs on on (getServerPower). Left out when not. */
  canStartServer?: boolean;
  hostname: string | null;
  os: string | null;
  details?: Record<string, any>;
  /** Outages of data COLLECTION (not the service itself) - see bk_get_collection_issues()
   *  in PHP. Project rule: the frontend MUST show them visibly; silently
   *  dropping/hiding missing data is forbidden. The server sends them ONLY
   *  to the administrator - operational diagnostics, not public service status. */
  collectionIssues?: { type: string; message: string; hint?: string | null; since: string | null }[];
  /**
   * The limits that actually decide: the preset when one is assigned, then the
   * monitor's own value, then null for "nobody set one". The three raw fields
   * below are what the edit form writes back and carry a server-side default,
   * so they cannot answer whether anything was configured. Missing in the
   * public view, and for a user on an older server.
   */
  effectiveThresholds?: { cpu: number | null; ram: number | null; hdd: number | null };
  // Configuration fields - present only in the logged-in administrator's response
  // (see api.php action=monitors, the $is_admin block). Passwords never travel back,
  // only a flag that they are set.
  timeout?: number;
  emailNotifications?: boolean;
  smsNotifications?: boolean;
  notes?: string | null;
  maintenance?: boolean;
  maintenanceDescription?: string | null;
  maintenanceStart?: string | null;
  maintenanceEnd?: string | null;
  monitoredProcesses?: string | null;
  presetId?: number | null;
  latencyThresholdMs?: number | null;
  latencyThresholdMins?: number;
  /** A heartbeat's interval and grace in seconds; null = not set. Admin view only, absent on an older server. */
  heartbeatIntervalSecs?: number | null;
  heartbeatGraceSecs?: number | null;
  /** Per-monitor notification channels, null = use the global one. */
  discordWebhookUrl?: string | null;
  slackWebhookUrl?: string | null;
  telegramBotToken?: string | null;
  telegramChatId?: string | null;
  cpuThreshold?: number;
  ramThreshold?: number;
  hddThreshold?: number;
  bodyKeyword?: string | null;
  /** The text a website's page must not hold. Missing when the server could not read it. */
  bodyForbidden?: string | null;
  cpanelStatsUrl?: string | null;
  sqUsername?: string | null;
  sqPasswordSet?: boolean;
  ts3FiletransferPort?: number | null;
  rconPort?: number | null;
  rconPasswordSet?: boolean;
  enabledMetrics?: string[];
  /** A newer agent version available on the server (admin-only; absent = current/unknown). */
  agentUpdateAvailable?: string;
  /** The agent tried to install that version and could not. Why is in the findings (`agent_update`). */
  agentUpdateFailed?: boolean;
  /** The agent script version deployed on the server (admin-only). */
  agentLatestVersion?: string;
  /** The hosting cannot reach the target (a private network or a machine's bare name) and another monitor of the device has an agent - admin-only. */
  unreachableTarget?: boolean;
  remoteActionsEnabled?: boolean;
  /** The router's masked log lines are collected and stored (W1-C3); admin view only, absent on an older server. */
  logLinesEnabled?: boolean;
  /** A router's WAN is restarted by itself when it is lost (service_restart.php). */
  restartWan?: boolean;
  /** A website's certificate that does not pass is told about (bk_cert_state). */
  certCheck?: boolean;
  /**
   * On the public status page (W1-G3): the owner's choice, or the type's
   * default when nobody chose. Admin view only, absent on an older server.
   */
  isPublic?: boolean;
  allowedActions?: string[];
}

export interface ApiAsset {
  id: number;
  monitorId: number;
  name: string;
  kind: string;
  icon: string | null;
  status: ApiMonitor['status'];
  monitorCount: number;
  hostname: string | null;
  hasAgent: boolean;
}

export interface ApiUser {
  id: number;
  username: string;
  email: string;
  phone: string | null;
  role: string;
  totpEnabled: boolean;
  oauthProvider: string | null;
  createdAt: string | null;
  isSelf: boolean;
  /** Monitors this account may see. An admin sees every monitor regardless. */
  monitorIds: number[];
}

export class ApiError extends Error {
  constructor(
    message: string,
    readonly status: number,
    /** The fields a 400 named as wrong, for a form that marks them. */
    readonly invalidKeys: string[] = []
  ) {
    super(message);
  }
}

/** The CSRF token lives in memory — it does not belong in localStorage. */
let csrfToken: string | null = null;

/** For the fetch wrapper in main.tsx — since 08/2026 the server enforces CSRF on writes. */
export function getCsrfToken(): string | null {
  return csrfToken;
}

export function setCsrfToken(token: string | null): void {
  csrfToken = token;
}

async function request<T>(action: string, init?: RequestInit): Promise<T> {
  const url = `${STATUS_API}/api.php?action=${action}`;

  const res = await fetch(url, {
    credentials: 'include',
    ...init,
  });

  // A body that is not JSON was {} - on a 200 (a hosting's page in place of
  // api.php) that read as an empty list, "0 monitors", or a save that worked.
  const data = await res.json().catch(() => undefined);
  if (data === undefined && res.ok) {
    throw new ApiError(unreadableText(res.status), res.status);
  }

  if (!res.ok) {
    throw new ApiError(
      (data as { error?: string; message?: string } | undefined)?.message ??
        (data as { error?: string } | undefined)?.error ??
        `HTTP ${res.status}`,
      res.status,
      (data as { invalidKeys?: string[] } | undefined)?.invalidKeys
    );
  }

  return data as T;
}

/**
 * The JSON object of an api.php answer read by a component's own fetch().
 *
 * It replaces `res.json().catch(() => ({}))`. With that fallback a hosting's
 * own page in place of api.php (maintenance, a web server error, a login
 * wall) arrived as `{}` with HTTP 200, so it had no `error` and the page
 * reported a save, a delete or an unsubscribe that never happened. Now a 200
 * without a JSON object throws. A failed status still gives `{}`, so the
 * caller's own `!res.ok` branch names the status as before.
 */
export async function apiBody(res: Response): Promise<any> {
  const data: unknown = await res.json().catch(() => undefined);
  if (data !== null && typeof data === 'object') return data;
  if (!res.ok) return {};
  throw new ApiError(unreadableText(res.status), res.status);
}

/**
 * The answer to a component's own fetch(), or an error with the server's reason.
 *
 * A server that failed sends a code in `error` and a sentence for people in
 * `message`, a refusal has its sentence in `error`. A form that read `error`
 * alone said "upload_logo_failed" in place of what is wrong with the folder.
 */
export async function apiAnswer(res: Response): Promise<any> {
  const data = await apiBody(res);
  if (!res.ok || data.error) {
    throw new ApiError(data.message || data.error || `HTTP ${res.status}`, res.status, data.invalidKeys);
  }
  return data;
}

// async, so that a missing token is a rejected promise too: thrown at once, it
// went past every caller's catch() and the button did nothing.
async function mutate<T>(action: string, body: unknown): Promise<T> {
  if (!csrfToken) {
    // Without a token the server would return 403 — better to fail intelligibly here.
    throw new ApiError(
      uiText('Chybí CSRF token — načtěte stránku znovu.', 'The CSRF token is missing - reload the page.'),
      403
    );
  }

  return request<T>(action, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
    body: JSON.stringify(body),
  });
}

/** action=monitors, shared by getMonitors and getMonitorList. */
function fetchMonitorList(): Promise<{
  monitors: ApiMonitor[];
  sslAlertDays: number | null;
  collectionStopped: boolean;
}> {
  type Answer = { monitors: ApiMonitor[]; sslAlertDays?: number; collectionFresh?: boolean };
  return request<Answer>('monitors').then((r) => {
    // The public view strips every target to null; a signed-in view never
    // does. A whole list without one means the server no longer sees this
    // session, so the app asks who is signed in instead of showing the
    // anonymous answer under a user's name (W1-A7).
    if (Array.isArray(r.monitors) && r.monitors.length > 0 && r.monitors.every((m) => m.target === null)) {
      requestSessionRecheck();
    }
    const days = r.sslAlertDays;
    return {
      monitors: r.monitors,
      sslAlertDays: typeof days === 'number' && Number.isFinite(days) && days > 0 ? days : null,
      // Only when the server says so: one that does not send it proves nothing.
      collectionStopped: r.collectionFresh === false,
    };
  });
}

export const appApi = {
  /** Only a positive API acknowledgement completes a public subscription step. */
  async publicSubscription(
    action: 'public_subscribe' | 'public_subscribe_confirm' | 'public_unsubscribe',
    body: { email: string; lang: string } | { token: string }
  ): Promise<void> {
    const data = await request<{ success?: unknown; error?: unknown } | null>(action, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    });
    if (data?.success !== true || data.error) {
      throw new Error(
        uiText(
          'Server operaci nepotvrdil. Zkuste to znovu.',
          'The server did not confirm the action. Please try again.'
        )
      );
    }
  },

  /**
   * Sends a real test message through one notification channel and returns
   * the server's verdict. The settings page used to flash "Test OK" without
   * calling anything.
   */
  async testNotification(
    channel: 'email' | 'discord' | 'telegram' | 'slack'
  ): Promise<{ ok: boolean; message: string }> {
    return mutate<{ ok: boolean; message: string }>('test_notification', { channel });
  },

  /**
   * Puts a monitor into maintenance, and the services that go down with it. A
   * service that has a window of its own keeps it: those are the answer.
   */
  async startMaintenance(
    monitorId: number,
    description: string,
    endsAt: Date | null,
    services: number[]
  ): Promise<number[]> {
    const { kept } = await mutate<{ kept?: number[] }>('toggle_maintenance', {
      monitor_ids: [monitorId],
      services,
      maintenance: true,
      description,
      // A moment with its zone: the server may stand in another one.
      maintenance_end: endsAt?.toISOString() ?? '',
    });
    return kept ?? [];
  },

  /** Ends the maintenance of these monitors, and with it their windows. */
  endMaintenance: (monitorIds: number[]) =>
    mutate<{ success: true }>('toggle_maintenance', { monitor_ids: monitorIds, maintenance: false }),

  /**
   * Wipes a monitor's measured history. Irreversible, so the server asks for
   * the monitor's own name back - a stray click must not delete months of
   * measurements.
   */
  async clearMonitorHistory(monitorId: number, confirmName: string): Promise<void> {
    await mutate<{ success: boolean }>('clear_monitor_history', {
      monitor_id: monitorId,
      confirm_name: confirmName,
    });
  },

  /** Asks the geolocation API again where this server is. */
  async redetectLocation(): Promise<string> {
    const res = await mutate<{ location: string }>('redetect_location', {});
    return res.location;
  },

  async getSession(): Promise<SessionInfo> {
    const session = await request<SessionInfo>('session');
    csrfToken = session.csrfToken;
    return session;
  },

  /** Ends the session on the server. Throws when the server did not confirm it. */
  async logout(): Promise<void> {
    const res = await request<{ success?: boolean }>('logout', { method: 'POST' });
    // A 200 that is not the API's answer (a proxy or hosting challenge page)
    // does not prove the session ended.
    if (res?.success !== true) {
      throw new ApiError(uiText('Odhlášení server nepotvrdil.', 'The server did not confirm the sign-out.'), 0);
    }
    csrfToken = null;
  },

  getMonitors: () => fetchMonitorList().then((r) => r.monitors),

  /**
   * The list with the settings that judge it. `sslAlertDays` is the server's
   * ssl_alert_days (app view only; null from an older server or the public
   * view), so the dashboard warns on the same certificates as the bell (CR-5).
   * `collectionStopped`: cron does not run, so every state is the last known one.
   */
  getMonitorList: () => fetchMonitorList(),

  /** Archived monitors: read-only history, left out of every live list. */
  getArchivedMonitors: () => request<{ monitors: ApiMonitor[] }>('monitors&archived=1').then((r) => r.monitors),

  archiveMonitor: (id: number) => mutate<{ success: true; incidentsClosed: number }>('archive_monitor', { id }),

  unarchiveMonitor: (id: number) => mutate<{ success: true }>('unarchive_monitor', { id }),

  deleteMonitor: (id: number) => mutate<{ success: true }>('delete_monitor', { id }),

  /** Tells everybody on the status page, until `endsAt` (ISO 8601 with its zone). With an id it changes a running one. */
  saveAnnouncement: (announcement: {
    id?: number;
    message: string;
    messageEn: string;
    kind: AnnouncementKind;
    endsAt: string;
  }) => mutate<{ success: true; id: number }>('announcement_save', announcement),

  endAnnouncement: (id: number) => mutate<{ success: true }>('announcement_end', { id }),

  /** The agent key and this server's addresses for installing one monitor's agent (admin only). */
  getAgentInstallInfo: (monitorId: number) => request<AgentInstallInfo>(`agent_install_info&monitor_id=${monitorId}`),

  getUsers: () => request<{ users: ApiUser[] }>('users').then((r) => r.users),

  saveUser: (user: {
    id?: number;
    username: string;
    email: string;
    phone?: string;
    role: string;
    password?: string;
    /** Omit to keep the current assignment; an empty list removes every monitor. */
    monitorIds?: number[];
  }) => mutate<{ success: true; id: number; invited?: boolean }>('save_user', user),

  deleteUser: (id: number) => mutate<{ success: true }>('delete_user', { id }),

  /** Chart notes. An anonymous caller gets an empty list from the server, not an error. */
  getAnnotations: (monitorId: number, metric: string, hours: number) =>
    request<{ annotations: ChartAnnotation[] }>(
      'annotations' + `&monitor_id=${monitorId}&metric=${encodeURIComponent(metric)}&hours=${hours}`
    ).then((r) => r.annotations),

  saveAnnotation: (note: { monitor_id: number; metric_key: string; timestamp: string; note: string }) =>
    mutate<{ success: true; id: number }>('save_annotation', note),

  deleteAnnotation: (id: number) => mutate<{ success: true }>('delete_annotation', { id }),

  /**
   * The router's recommendations, in the viewer's language: the texts are the
   * server's, the same ones the Monday e-mail carries. A failed request
   * rejects - the card must say "could not load", never "nothing to do".
   */
  getRouterRecommendations: (monitorId: number, lang: string) =>
    request<RouterRecommendationsResponse>(
      'router_recommendations' + `&monitor_id=${monitorId}&lang=${encodeURIComponent(lang)}`
    ),

  /**
   * The one findings feed (C-12), worst first, in the viewer's language.
   * A failed request rejects - "could not load" must never read as
   * "nothing found"; a failed source inside a 200 is in `sourceErrors`.
   */
  getFindings: (lang: string, opts: { monitorId?: number; limit?: number } = {}) => {
    const query =
      `&limit=${opts.limit ?? 50}&lang=${encodeURIComponent(lang)}` +
      (opts.monitorId ? `&monitor_id=${opts.monitorId}` : '');
    // The action on the request line, so run_api_action_lint sees who calls it.
    return request<FindingsResponse>('findings' + query);
  },

  /**
   * The health scores of the network and of every monitor the viewer may
   * see, in the viewer's language (the server words the deductions). One
   * parser for the dashboard and the device list; an answer that is not the
   * documented shape rejects like a failed request.
   */
  getHealth: (lang: string): Promise<FleetHealth> =>
    request<unknown>('health' + `&lang=${encodeURIComponent(lang)}`).then(parseFleetHealth),

  /** The websites' SLA map and the server's certificate alert limit (`sslAlertDays`). */
  getWebsitesOverview: () => request<WebsitesOverviewResponse>('websites_overview'),

  /** Mute or unmute one recommendation of one router (admin only). An empty reason is stored as none. */
  muteRouterRecommendation: (monitorId: number, key: string, muted: boolean, reason = '') =>
    mutate<RouterRecommendationMuteResponse>('router_recommendation_mute', {
      monitor_id: monitorId,
      key,
      muted,
      reason: reason.trim().slice(0, 255),
    }),

  /** Daily SMART history of the router's disks; a missing value is null, never 0. */
  getStorageHistory: (monitorId: number, days = 90) =>
    request<StorageHistoryResponse>('storage_history' + `&monitor_id=${monitorId}&days=${days}`),

  /**
   * Where the WAN line is limited, as the server classified it. The verdicts
   * are computed on the server only - a second implementation here would
   * drift from the one the weekly e-mail uses.
   */
  getWanBottleneck: (monitorId: number) =>
    request<WanBottleneckResponse>('wan_bottleneck' + `&monitor_id=${monitorId}`),

  /**
   * The router's tariff. `null` for a rate means "not set" and makes the
   * classifier stay silent about the line, so it is sent as null, never as 0.
   */
  saveWanSettings: (body: WanSettingsSaveRequest) => mutate<WanSettingsSaveResponse>('wan_settings_save', body),

  /** The device's link to the control panel of its hosting (admin only). */
  getHostingLink: (assetId: number) => request<HostingLinkResponse>('hosting_link' + `&asset_id=${assetId}`),

  /** Stores the link. An empty key or hash keeps the stored one while the panel stays the same. */
  saveHostingLink: (assetId: number, link: { panel: string; key: string; hash: string }) =>
    mutate<HostingLinkResponse>('hosting_link_save', { asset_id: assetId, ...link }),

  /** Asks the panel whether the server is on. Takes up to 15 s when the panel is silent. */
  testHostingLink: (assetId: number) => mutate<HostingLinkResponse>('hosting_link_test', { asset_id: assetId }),

  /** Asks the same and switches the server on when it is off. The command takes up to 30 s more. */
  startHostedServer: (assetId: number) => mutate<HostingLinkResponse>('hosting_start', { asset_id: assetId }),

  /** Lets cron switch the server on, or stops it. */
  setHostingAutoStart: (assetId: number, enabled: boolean) =>
    mutate<HostingLinkResponse>('hosting_auto_start', { asset_id: assetId, enabled }),

  /** Lets a user who sees the device switch the server on, or takes it back. */
  allowServerStart: (assetId: number, userId: number, allowed: boolean) =>
    mutate<HostingLinkResponse>('hosting_start_allow', { asset_id: assetId, user_id: userId, allowed }),

  /** Forgets the link and its key. */
  deleteHostingLink: (assetId: number) => mutate<HostingLinkResponse>('hosting_link_delete', { asset_id: assetId }),

  /** The rented server for a user who may switch it on, a 404 for everybody else. */
  getServerPower: (assetId: number) => request<ServerPowerResponse>('server_power' + `&asset_id=${assetId}`),

  /** Their click. As with startHostedServer, the panel is asked first and may take up to 45 s in all. */
  switchServerOn: (assetId: number) => mutate<ServerPowerResponse>('server_power_on', { asset_id: assetId }),

  /** The services that a monitor's server lets be restarted (admin only). */
  getServiceRestarts: (monitorId: number) => request<ServiceRestarts>('service_restart' + `&monitor_id=${monitorId}`),

  /** Asks for a restart. The agent comes for it with its next report. */
  restartService: (monitorId: number, service: string) =>
    mutate<ServiceRestarts>('service_restart_now', { monitor_id: monitorId, service }),

  /** The service to restart by itself when this monitor is down, '' for none. */
  setServiceRestartRule: (monitorId: number, service: string) =>
    mutate<ServiceRestarts>('service_restart_rule', { monitor_id: monitorId, service }),

  /** Starts linking the account's own chat in Telegram. */
  startTelegramLink: () => mutate<TelegramAnswer>('telegram_link_start', {}),

  /** Reads whether Start was pressed. */
  checkTelegramLink: () => mutate<TelegramAnswer>('telegram_link_check', {}),

  /** The account's own switch of the messages to its chat. */
  setTelegramSwitch: (enabled: boolean) => mutate<TelegramAnswer>('telegram_switch', { enabled }),

  /** Sends one message to the chat. */
  testTelegram: () => mutate<TelegramAnswer>('telegram_test', {}),

  /** Forgets the chat. */
  unlinkTelegram: () => mutate<TelegramAnswer>('telegram_unlink', {}),

  /** When the registrations of the websites' domains end. */
  getDomains: () => request<DomainsResponse>('domains'),

  /** Stores the day a registration ends ('' = not known, left out = as it is) and whether to warn about it (admin only). */
  saveDomain: (domain: { name: string; endsOn?: string; watched: boolean }) =>
    mutate<DomainsResponse>('domain_save', domain),

  /**
   * The outgoing message log (admin only): what was sent, through which
   * channel, to whom, and whether it went.
   *
   * Paging is by cursor, not by offset: rows keep arriving while somebody
   * reads the log, and an offset would show the same row twice and skip
   * another. `summary` is asked for once, with the first page.
   */
  getOutgoingMessages: (params: OutgoingMessageQuery = {}) => {
    const q = new URLSearchParams();
    if (params.monitorId) q.set('monitor_id', String(params.monitorId));
    if (params.kind) q.set('kind', params.kind);
    if (params.channel) q.set('channel', params.channel);
    // Only "not confirmed" is a filter; "successes only" answers no question
    // anybody asks of this page. Unknown belongs with failed: nobody knows
    // that message arrived either.
    if (params.failedOnly) q.set('delivery', 'failed,unknown');
    if (params.q) q.set('q', params.q);
    if (params.beforeId) q.set('before_id', String(params.beforeId));
    if (params.limit) q.set('limit', String(params.limit));
    if (params.summary) q.set('summary', '1');
    const qs = q.toString();
    return request<OutgoingMessagePage>('notification_log' + (qs ? `&${qs}` : ''));
  },
};

/** Filters of `action=notification_log`; everything left out means "no restriction". */
export interface OutgoingMessageQuery {
  monitorId?: number;
  kind?: string;
  channel?: string;
  failedOnly?: boolean;
  /** Substring of the recipient. */
  q?: string;
  /** Cursor: only rows older than this id. */
  beforeId?: number;
  limit?: number;
  summary?: boolean;
}

/** What `action=agent_install_info` returns: the key and the addresses on this server. */
export interface AgentInstallInfo {
  monitorId: number;
  name: string;
  type: string;
  agentKey: string;
  apiUrl: string;
  files: { openwrt: string; shell: string; python: string; windows: string; docker: string };
}

/** One chart note as `action=annotations` returns it. */
export interface ChartAnnotation {
  id: number;
  /** Unix seconds. */
  ts: number;
  note: string;
  /** `null` when the author's account has since been deleted. */
  author: string | null;
}
