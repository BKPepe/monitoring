import { describe, expect, it } from 'vitest';
import type { ApiMonitor } from '@/api/app-api';
import {
  categoryOf,
  emptyMonitorForm,
  formFromMonitor,
  formToPayload,
  fromLocalInput,
  pageTextsClash,
  settingsCame,
  targetOptional,
  toLocalInput,
  usesPort,
  withMonitorType,
  withoutEndedWindow,
  withRemoteActions,
  type MonitorForm,
} from './monitor-form';

/** A monitor as action=monitors sends it to an administrator. */
function monitor(extra: Partial<ApiMonitor>): ApiMonitor {
  return {
    id: 6,
    name: 'Monitor',
    type: 'web',
    target: '',
    status: 'up',
    category: null,
    assetId: 42,
    assetName: 'Monitor',
    lastCheck: null,
    lastStatusChange: null,
    responseMs: null,
    cpu: null,
    ram: null,
    hdd: null,
    uptimeSeconds: null,
    agentLastSeen: null,
    hostname: null,
    os: null,
    ...extra,
  };
}

/** Every setting changed from its default, so a field that is lost shows. */
const CONFIGURED: Partial<ApiMonitor> = {
  timeout: 12,
  emailNotifications: false,
  smsNotifications: true,
  notes: 'pozn',
  maintenance: true,
  maintenanceDescription: 'kernel',
  maintenanceStart: '2026-08-12 02:00:00',
  maintenanceEnd: '2026-08-12 04:30:00',
  monitoredProcesses: 'nginx,mysql',
  presetId: 3,
  latencyThresholdMs: 250,
  latencyThresholdMins: 10,
  heartbeatIntervalSecs: 86400,
  heartbeatGraceSecs: 600,
  cpuThreshold: 70,
  ramThreshold: 80,
  hddThreshold: 85,
  bodyKeyword: 'Kings',
  cpanelStatsUrl: 'https://example.test/stats',
  sqUsername: 'qadmin',
  sqPasswordSet: true,
  ts3FiletransferPort: 30044,
  rconPort: 25576,
  rconPasswordSet: true,
  enabledMetrics: ['ssl_card', 'ports'],
  discordWebhookUrl: 'https://discord.example.test/w',
  slackWebhookUrl: null,
  telegramBotToken: 'tok',
  telegramChatId: null,
  remoteActionsEnabled: true,
  logLinesEnabled: false,
  isPublic: true,
  allowedActions: ['reboot_router'],
};

/** What saving CONFIGURED back sends, up to the switches the server may omit. */
const CONFIGURED_HEAD = {
  id: 6,
  name: 'Monitor',
  type: 'web',
  target: '',
  port: null,
  category: 'Weby',
  asset_id: 42,
  timeout: 12,
  email_notifications: 0,
  sms_notifications: 1,
  notes: 'pozn',
  maintenance: 1,
  maintenance_description: 'kernel',
  maintenance_start: '2026-08-12 02:00:00',
  maintenance_end: '2026-08-12 04:30:00',
  cpanel_stats_url: 'https://example.test/stats',
  body_keyword: 'Kings',
  heartbeat_interval: null,
  heartbeat_grace: null,
  sq_username: 'qadmin',
  sq_password: null,
  ts3_filetransfer_port: 30044,
  rcon_port: 25576,
  rcon_password: null,
  monitored_processes: 'nginx,mysql',
  preset_id: 3,
  latency_threshold_ms: 250,
  latency_threshold_mins: '10',
  cpu_threshold: 70,
  ram_threshold: 80,
  hdd_threshold: 85,
  remote_actions_enabled: 1,
};

/** And the rest, after log_lines_enabled and is_public when those go out. */
const CONFIGURED_TAIL = {
  allowed_actions: ['reboot_router'],
  enabled_metrics: ['ssl_card', 'ports'],
  discord_webhook_url: 'https://discord.example.test/w',
  slack_webhook_url: '',
  telegram_bot_token: 'tok',
  telegram_chat_id: '',
};

/**
 * The body saving CONFIGURED back sends, in the order formToPayload builds
 * it: `fields` replace values where they stand, `switches` go between
 * remote_actions_enabled and allowed_actions.
 */
function configuredPayload(fields: Record<string, unknown>, switches: Record<string, unknown> = {}) {
  return { ...CONFIGURED_HEAD, ...fields, ...switches, ...CONFIGURED_TAIL };
}

const saveBack = (mon: ApiMonitor) => formToPayload(formFromMonitor(mon), mon.id, mon.assetId);

/** A TeamSpeak body: CONFIGURED's, with the voice port after sq_password. */
function teamspeakPayload(fields: Record<string, unknown>, voicePort: number | null) {
  const out: Record<string, unknown> = {};
  for (const [key, value] of Object.entries(configuredPayload({ type: 'teamspeak', ...fields }))) {
    out[key] = value;
    if (key === 'sq_password') out.teamspeak_voice_port = voicePort;
  }
  return out;
}

/** The string, not just the values: the body is the same byte for byte. */
function expectSameBody(actual: object, expected: object) {
  expect(JSON.stringify(actual)).toBe(JSON.stringify(expected));
}

describe('formFromMonitor -> formToPayload: an untouched edit saves back what is stored', () => {
  it('web: every field, in the order the API has always received them', () => {
    const mon = monitor({ ...CONFIGURED, type: 'web', target: 'https://example.test:8443', category: 'Weby' });
    expectSameBody(saveBack(mon), configuredPayload({ target: 'https://example.test:8443' }));
  });

  it.each([
    ['minecraft', 'mc.example.test:25565', 'mc.example.test', 25565],
    ['vps', 'vps.example.test', 'vps.example.test', null],
    ['discord', '123456789', '123456789', null],
    ['port', 'host.example.test:2222', 'host.example.test', 2222],
    // Types the picker does not offer keep their own and save it back.
    ['dns', 'ns.example.test', 'ns.example.test', null],
    ['agent_service', 'nginx', 'nginx', null],
  ])('%s', (type, target, savedTarget, savedPort) => {
    const mon = monitor({ ...CONFIGURED, type, target, category: 'Weby' });
    // A limit stored where nothing measures a response goes with the first save.
    const limit = type === 'vps' || type === 'agent_service' ? { latency_threshold_ms: null } : {};
    expectSameBody(saveBack(mon), configuredPayload({ type, target: savedTarget, port: savedPort, ...limit }));
  });

  it('teamspeak: the voice port goes back next to the ServerQuery port (R344)', () => {
    const mon = monitor({
      ...CONFIGURED,
      type: 'teamspeak',
      target: 'ts.example.test:9988',
      port: 10011,
      category: 'Weby',
    });
    expectSameBody(saveBack(mon), teamspeakPayload({ target: 'ts.example.test', port: 10011 }, 9988));
  });

  it('openwrt: the log-lines switch the server sent goes back', () => {
    const mon = monitor({ ...CONFIGURED, type: 'openwrt', target: '', category: 'Weby' });
    expectSameBody(saveBack(mon), configuredPayload({ type: 'openwrt' }, { log_lines_enabled: 0 }));
  });

  it('heartbeat: interval and grace in seconds, as stored', () => {
    const mon = monitor({ ...CONFIGURED, type: 'heartbeat', target: '', category: 'Weby' });
    expectSameBody(
      saveBack(mon),
      configuredPayload({
        type: 'heartbeat',
        heartbeat_interval: 86400,
        heartbeat_grace: 600,
        latency_threshold_ms: null,
      })
    );
  });

  it('a monitor without the admin settings saves the defaults, not blanks', () => {
    const mon = monitor({ type: 'teamspeak', target: 'ts.example.test' });
    const payload = saveBack(mon);
    expect(payload).toMatchObject({
      category: '',
      timeout: 5,
      email_notifications: 1,
      sms_notifications: 0,
      sq_username: 'serveradmin',
      ts3_filetransfer_port: 30033,
      rcon_port: 25575,
      latency_threshold_ms: null,
      latency_threshold_mins: '5',
      cpu_threshold: 90,
      ram_threshold: 95,
      hdd_threshold: 90,
      allowed_actions: [],
      enabled_metrics: [],
    });
  });
});

describe('settingsCame: what may be opened in the form', () => {
  it('a monitor with its settings may, one without them or cut short may not', () => {
    expect(settingsCame(monitor(CONFIGURED))).toBe(true);
    // Nothing chosen is a setting that came.
    expect(settingsCame(monitor({ timeout: 5, allowedActions: [] }))).toBe(true);
    expect(settingsCame(monitor({}))).toBe(false);
    expect(settingsCame(monitor({ ...CONFIGURED, allowedActions: undefined }))).toBe(false);
  });
});

describe('formFromMonitor: target and port', () => {
  it.each([
    // The check goes to the port in the target, whatever the column has.
    ['minecraft', 'mc.example.test:25565', null, 'mc.example.test', '25565', ''],
    ['minecraft', 'mc.example.test:25565', 25570, 'mc.example.test', '25565', ''],
    ['minecraft', '2001:db8::5', 25570, '2001:db8::5', '25570', ''],
    ['port', '[2001:db8::5]:8080', null, '[2001:db8::5]', '8080', ''],
    ['port', '2001:db8::5', null, '2001:db8::5', '', ''],
    ['port', '::1', 22, '::1', '22', ''],
    ['teamspeak', '[2001:db8::5]:9988', 10011, '[2001:db8::5]', '10011', '9988'],
    ['teamspeak', '2001:db8::5', 10011, '2001:db8::5', '10011', ''],
    // No field for a port, so what stands in the target stays there.
    ['openwrt', '2001:db8::1', null, '2001:db8::1', '', ''],
    ['vps', 'server.example.test:22', null, 'server.example.test:22', '', ''],
    ['agent_service', 'nginx:80', null, 'nginx:80', '', ''],
  ])('%s %s (port %s)', (type, stored, column, target, port, ts3VoicePort) => {
    const mon = monitor({ type, target: stored, port: column });
    expect(formFromMonitor(mon)).toMatchObject({ target, port, ts3VoicePort });
    expect(saveBack(mon)).toMatchObject({ target, port: port === '' ? null : Number(port) });
  });

  it('a port goes out only with a type that has one of its own', () => {
    const sent = (type: string) => formToPayload({ ...emptyMonitorForm(), type, port: '8443' }, null, null).port;
    const types = ['web', 'port', 'vps', 'openwrt', 'minecraft', 'teamspeak', 'discord', 'heartbeat', 'agent_service'];
    const own = ['port', 'minecraft', 'teamspeak', 'agent_service'];
    expect(types.filter((type) => sent(type) === 8443)).toEqual(own);
    expect(types.filter((type) => sent(type) === null)).toHaveLength(types.length - own.length);
    expect(types.filter(usesPort)).toEqual(own);
  });

  it('keeps the colon of a URL', () => {
    expect(formFromMonitor(monitor({ type: 'web', target: 'https://example.test:8443/x' })).target).toBe(
      'https://example.test:8443/x'
    );
    expect(formFromMonitor(monitor({ type: 'port', target: 'http://example.test:81' })).target).toBe(
      'http://example.test:81'
    );
  });

  it('lower-cases the type and reads a missing one as web', () => {
    expect(formFromMonitor(monitor({ type: 'WEB' })).type).toBe('web');
    expect(formFromMonitor(monitor({ type: '' })).type).toBe('web');
  });
});

describe('TeamSpeak voice port (R344)', () => {
  it('a monitor made in admin.php opens with its voice port, not in the query port field', () => {
    expect(formFromMonitor(monitor({ type: 'teamspeak', target: 'ts.example.test:9988', port: 10011 }))).toMatchObject({
      target: 'ts.example.test',
      port: '10011',
      ts3VoicePort: '9988',
    });
    // With no query port stored, the voice port used to become the query port.
    expect(formFromMonitor(monitor({ type: 'teamspeak', target: 'ts.example.test:9987' }))).toMatchObject({
      target: 'ts.example.test',
      port: '',
      ts3VoicePort: '9987',
    });
  });

  it('a bare host has none: the field stays empty and null goes out', () => {
    const mon = monitor({ ...CONFIGURED, type: 'teamspeak', target: 'ts.example.test', category: 'Weby' });
    expect(formFromMonitor(mon).ts3VoicePort).toBe('');
    expectSameBody(saveBack(mon), teamspeakPayload({ target: 'ts.example.test' }, null));
  });

  it('a new TeamSpeak monitor starts empty; other types send none', () => {
    const form = emptyMonitorForm();
    expect(form.ts3VoicePort).toBe('');
    expect(formToPayload(form, null, null)).not.toHaveProperty('teamspeak_voice_port');
    expect(formToPayload(withMonitorType(form, 'teamspeak'), null, null).teamspeak_voice_port).toBeNull();
  });

  it('a port typed into a new target is not replaced by a default nobody chose', () => {
    const form = { ...withMonitorType(emptyMonitorForm(), 'teamspeak'), target: 'ts.example.test:9988' };
    expect(formToPayload(form, null, null)).toMatchObject({
      target: 'ts.example.test:9988',
      teamspeak_voice_port: null,
    });
  });
});

describe('the server it runs on', () => {
  const sent = (over: Partial<MonitorForm>) => {
    const { asset_id, new_asset_name } = formToPayload({ ...emptyMonitorForm(), name: 'Hlas', ...over }, 6, 42);
    return [asset_id, new_asset_name];
  };

  it('nobody chose: it stays on its device, whichever that is', () => {
    expect([formFromMonitor(monitor({})).onServer, emptyMonitorForm().onServer]).toEqual([null, null]);
    expect(sent({})).toEqual([42, undefined]);
  });

  it('a server is its device, and off a server it gets one of its own', () => {
    expect(sent({ onServer: '5' })).toEqual([5, undefined]);
    expect(sent({ onServer: '' })).toEqual([null, 'Hlas']);
  });

  it('an edited one whose device is not known says nothing about it, a new one asks for its own', () => {
    const form = { ...emptyMonitorForm(), name: 'Hlas' };
    expect('asset_id' in formToPayload(form, 6, null)).toBe(false);
    expect([formToPayload(form, null, null), formToPayload({ ...form, onServer: '5' }, 6, null)]).toMatchObject([
      { asset_id: null },
      { asset_id: 5 },
    ]);
  });

  it('a type that runs on no server keeps its device, whatever was chosen before', () => {
    for (const type of ['vps', 'openwrt', 'discord']) expect(sent({ type, onServer: '5' })).toEqual([42, undefined]);
  });
});

describe('the category', () => {
  const [web, games, network] = [
    'Webové Portály & API',
    'Komunikační & Herní Servery',
    'Síťová Infrastruktura & Routery',
  ];

  it('a new monitor goes into the one of its type until somebody chooses', () => {
    const of = (type: string) => categoryOf(withMonitorType(emptyMonitorForm(), type));
    expect(['web', 'teamspeak', 'minecraft', 'discord', 'vps', 'openwrt', 'port', 'heartbeat'].map(of)).toEqual([
      web,
      games,
      games,
      games,
      network,
      network,
      network,
      network,
    ]);
    const chosen = { ...emptyMonitorForm(), category: 'Doma' };
    expect(formToPayload(withMonitorType(chosen, 'minecraft'), null, null).category).toBe('Doma');
    expect(formToPayload(withMonitorType(emptyMonitorForm(), 'minecraft'), null, null).category).toBe(games);
  });

  it('a monitor without one keeps none, also after a change of its type', () => {
    for (const category of [null, '', 'Ostatní']) {
      const mon = monitor({ type: 'vps', category });
      expect(saveBack(mon).category).toBe('');
      expect(formToPayload(withMonitorType(formFromMonitor(mon), 'web'), 6, 42).category).toBe('');
    }
    expect(saveBack(monitor({ type: 'vps', category: 'Doma' })).category).toBe('Doma');
  });
});

describe('targetOptional', () => {
  const optional = (type: string, port = '') => targetOptional({ type, port });

  it('a service under an agent needs a process or a port, the server says the same', () => {
    expect([optional('agent_service', '51820'), optional('agent_service'), optional('agent_service', ' ')]).toEqual([
      true,
      false,
      false,
    ]);
  });

  it('an agent and a job report by themselves, a port never replaces the address of a check', () => {
    expect(['vps', 'openwrt', 'heartbeat'].map((type) => optional(type))).toEqual([true, true, true]);
    expect(['web', 'port', 'teamspeak', 'discord'].map((type) => optional(type, '443'))).toEqual([
      false,
      false,
      false,
      false,
    ]);
  });
});

describe('formToPayload: numbers', () => {
  it('a zero limit or timeout falls back to the default, a zero preset or latency does not', () => {
    const form: MonitorForm = {
      ...emptyMonitorForm(),
      timeout: '0',
      cpuThreshold: '0',
      presetId: '0',
      latencyThresholdMs: '0',
    };
    expect(formToPayload(form, null, null)).toMatchObject({
      timeout: 5,
      cpu_threshold: 90,
      preset_id: 0,
      latency_threshold_ms: 0,
    });
  });

  it('a limit of the response goes only with a type that measures one', () => {
    const limitOf = (type: string) =>
      formToPayload({ ...emptyMonitorForm(), type, latencyThresholdMs: '250' }, null, null).latency_threshold_ms;
    for (const type of ['web', 'port', 'dns', 'teamspeak', 'minecraft', 'discord', 'openwrt'])
      expect(limitOf(type), type).toBe(250);
    for (const type of ['vps', 'agent_service', 'heartbeat']) expect(limitOf(type), type).toBeNull();
  });

  it('a new password is sent, an empty one is not', () => {
    const form = { ...emptyMonitorForm(), sqPassword: 'tajne', rconPassword: '' };
    expect(formToPayload(form, null, null)).toMatchObject({ sq_password: 'tajne', rcon_password: null });
  });

  it('a stored password goes when it is asked for, and not when a new one was typed', () => {
    const sent = (over: Partial<MonitorForm>) => {
      const body = formToPayload({ ...formFromMonitor(monitor(CONFIGURED)), ...over }, 6, 42);
      return [body.remove_sq_password, body.remove_rcon_password];
    };
    expect(sent({})).toEqual([undefined, undefined]);
    expect(sent({ removeSqPassword: true })).toEqual([true, undefined]);
    expect(sent({ removeRconPassword: true })).toEqual([undefined, true]);
    expect(sent({ removeSqPassword: true, sqPassword: 'n', removeRconPassword: true, rconPassword: 'n' })).toEqual([
      undefined,
      undefined,
    ]);
  });
});

describe('withRemoteActions', () => {
  it('switched on with nothing allowed it starts like a new router, a choice made before stays', () => {
    const router = (allowedActions: string[]) => formFromMonitor(monitor({ type: 'openwrt', allowedActions }));
    const first = withRemoteActions(router([]), true);
    expect([first.remoteActionsEnabled, first.allowedActions]).toEqual([true, emptyMonitorForm().allowedActions]);
    expect(withRemoteActions(router(['reboot_router']), true).allowedActions).toEqual(['reboot_router']);
    const off = withRemoteActions(router(['reboot_router']), false);
    expect([off.remoteActionsEnabled, off.allowedActions]).toEqual([false, ['reboot_router']]);
    expect(withRemoteActions(router([]), false).allowedActions).toEqual([]);
  });
});

describe('withoutEndedWindow', () => {
  const end = '2026-12-29T02:00:00+01:00';
  const window = { maintenance: true, maintenanceStart: '2026-12-29T01:00:00+01:00', maintenanceDescription: 'jádro' };
  const saved = (mon: ApiMonitor | null, over: Partial<MonitorForm>, minutes: number) => {
    const form = { ...formFromMonitor(mon ?? monitor({})), ...over };
    const out = withoutEndedWindow(form, mon, Date.parse(end) + minutes * 60_000);
    return [out.maintenance, out.maintenanceDescription, out.maintenanceStart, out.maintenanceEnd];
  };
  const open = [true, 'jádro', '2026-12-29T01:00', '2026-12-29T02:00'];

  it('a window that ended while the form was open is not started again', () => {
    const mon = monitor({ ...window, maintenanceEnd: end });
    expect(saved(mon, {}, -1)).toEqual(open);
    expect(saved(mon, {}, 0)).toEqual([false, '', '', '']);
  });

  it('an end somebody typed stays, the server says what is wrong with it', () => {
    const mon = monitor({ ...window, maintenanceEnd: end });
    expect(saved(mon, { maintenanceEnd: '2026-12-29T01:30' }, 60)).toEqual([...open.slice(0, 3), '2026-12-29T01:30']);
    const typed = { ...window, maintenanceStart: '2026-12-29T01:00', maintenanceEnd: '2026-12-29T02:00' };
    expect(saved(null, typed, 60)).toEqual(open);
  });

  it('one without an end holds', () => {
    expect(saved(monitor({ ...window, maintenanceEnd: null }), {}, 60)).toEqual([...open.slice(0, 3), '']);
  });
});

describe('heartbeat interval and grace (R145)', () => {
  it('seconds that are no whole minute round up, so the deadline never shrinks', () => {
    const form = formFromMonitor(monitor({ type: 'heartbeat', heartbeatIntervalSecs: 89, heartbeatGraceSecs: 89 }));
    expect(form.heartbeatIntervalMins).toBe('2');
    expect(form.heartbeatGraceMins).toBe('2');
    expect(formToPayload(form, 6, 42)).toMatchObject({ heartbeat_interval: 120, heartbeat_grace: 120 });
  });

  it('a grace nobody set stays empty and is saved as null, not 0', () => {
    const form = formFromMonitor(monitor({ type: 'heartbeat', heartbeatIntervalSecs: 3600, heartbeatGraceSecs: null }));
    expect(form.heartbeatGraceMins).toBe('');
    expect(formToPayload(form, 6, 42).heartbeat_grace).toBeNull();
  });

  it('a monitor of another type has empty fields and sends no interval', () => {
    const form = formFromMonitor(monitor({ type: 'web', target: 'https://example.test' }));
    expect(form.heartbeatIntervalMins).toBe('');
    expect(form.heartbeatGraceMins).toBe('');
    expect(formToPayload(form, 6, 42)).toMatchObject({ heartbeat_interval: null, heartbeat_grace: null });
  });

  it('a new monitor starts at 60/5 minutes', () => {
    const form = withMonitorType(emptyMonitorForm(), 'heartbeat');
    expect(formToPayload(form, null, null)).toMatchObject({ heartbeat_interval: 3600, heartbeat_grace: 300 });
  });

  it('switching an edited monitor to Heartbeat fills the empty fields with 60/5', () => {
    const form = withMonitorType(
      formFromMonitor(monitor({ type: 'web', target: 'https://example.test' })),
      'heartbeat'
    );
    expect(form.heartbeatIntervalMins).toBe('60');
    expect(form.heartbeatGraceMins).toBe('5');
  });

  it('a click on Heartbeat that is already chosen invents no grace', () => {
    const form = formFromMonitor(monitor({ type: 'heartbeat', heartbeatIntervalSecs: 3600, heartbeatGraceSecs: null }));
    expect(withMonitorType(form, 'heartbeat').heartbeatGraceMins).toBe('');
  });

  it('switching to another type keeps what was typed', () => {
    const form = { ...emptyMonitorForm(), heartbeatIntervalMins: '1440' };
    expect(withMonitorType(form, 'web')).toStrictEqual({ ...form, type: 'web' });
  });
});

describe('switches the server may not have sent', () => {
  it.each([
    ['log lines', 'logLinesEnabled', 'log_lines_enabled'],
    ['the automatic restart of the WAN', 'restartWan', 'restart_wan'],
  ] as const)('%s go out only for a router whose value is known', (_label, field, key) => {
    const unknown = formFromMonitor(monitor({ type: 'openwrt' }));
    expect(key in formToPayload(unknown, 6, 42)).toBe(false);
    const saved = (on: boolean) => saveBack(monitor({ type: 'openwrt', [field]: on }))[key];
    expect([saved(true), saved(false)]).toEqual([1, 0]);
    const notRouter = formFromMonitor(monitor({ type: 'vps', [field]: true }));
    expect(key in formToPayload(notRouter, 6, 42)).toBe(false);
  });

  it('the check of the certificate goes out only for a website whose value is known', () => {
    expect('cert_check' in formToPayload(formFromMonitor(monitor({ type: 'web' })), 6, 42)).toBe(false);
    const saved = (on: boolean) => saveBack(monitor({ type: 'web', certCheck: on })).cert_check;
    expect([saved(true), saved(false)]).toEqual([1, 0]);
    expect('cert_check' in formToPayload(formFromMonitor(monitor({ type: 'port', certCheck: false })), 6, 42)).toBe(
      false
    );
  });

  it('the text a page must not hold goes out only for a website, and only when it is known', () => {
    expect('body_forbidden' in formToPayload(formFromMonitor(monitor({ type: 'web' })), 6, 42)).toBe(false);
    const saved = (text: string | null, type = 'web') => saveBack(monitor({ type, bodyForbidden: text }));
    expect([saved('Account Suspended').body_forbidden, saved(null).body_forbidden]).toEqual([
      'Account Suspended',
      null,
    ]);
    expect('body_forbidden' in saved('Account Suspended', 'port')).toBe(false);
  });

  it('the public switch goes out only after a click', () => {
    const form = formFromMonitor(monitor({ type: 'web', isPublic: true }));
    expect(form.readPublic).toBe(true);
    expect('is_public' in formToPayload(form, 6, 42)).toBe(false);
    expect(formToPayload({ ...form, publicChoice: false }, 6, 42).is_public).toBe(0);
  });

  it('all three go out in their place: after remote actions, the public one last', () => {
    const mon = monitor({ ...CONFIGURED, type: 'openwrt', target: '', category: 'Weby', restartWan: true });
    const form = { ...formFromMonitor(mon), publicChoice: false };
    expectSameBody(
      formToPayload(form, mon.id, mon.assetId),
      configuredPayload({ type: 'openwrt' }, { log_lines_enabled: 0, restart_wan: 1, is_public: 0 })
    );
  });
});

describe('pageTextsClash', () => {
  const clash = (bodyKeyword: string, bodyForbidden: string | null, type = 'web') =>
    pageTextsClash({ type, bodyKeyword, bodyForbidden });

  it('the text a page must not hold is in the one it must', () => {
    expect([clash('Blood Kings', 'Kings'), clash('Kings', 'Kings'), clash('Blood Kings', ' Kings ')]).toEqual([
      true,
      true,
      true,
    ]);
  });

  it('the other way round, one text or another type is fine', () => {
    const fine = [clash('Kings', 'Blood Kings'), clash('Kings', ''), clash('Kings', '  '), clash('Kings', null)];
    expect([...fine, clash('', 'Kings'), clash('Kings', 'Kings', 'port')]).toEqual(Array(6).fill(false));
  });
});

describe('emptyMonitorForm (R173)', () => {
  it('a new monitor sends the defaults it always has', () => {
    const form = { ...emptyMonitorForm(), name: 'Nový', target: 'https://example.test' };
    expect(JSON.stringify(formToPayload(form, null, null))).toBe(
      JSON.stringify({
        id: 0,
        name: 'Nový',
        type: 'web',
        target: 'https://example.test',
        port: null,
        category: 'Webové Portály & API',
        asset_id: null,
        timeout: 5,
        email_notifications: 1,
        sms_notifications: 0,
        notes: null,
        maintenance: 0,
        maintenance_description: null,
        maintenance_start: null,
        maintenance_end: null,
        cpanel_stats_url: null,
        body_keyword: null,
        heartbeat_interval: null,
        heartbeat_grace: null,
        sq_username: 'serveradmin',
        sq_password: null,
        ts3_filetransfer_port: 30033,
        rcon_port: 25575,
        rcon_password: null,
        monitored_processes: null,
        preset_id: null,
        latency_threshold_ms: null,
        latency_threshold_mins: '5',
        cpu_threshold: 90,
        ram_threshold: 95,
        hdd_threshold: 90,
        remote_actions_enabled: 0,
        body_forbidden: null,
        allowed_actions: [
          'restart_wan',
          'restart_wireguard',
          'reboot_router',
          'renew_dhcp',
          'restart_service',
          'reconnect_pppoe',
        ],
        enabled_metrics: [
          'check_pipeline',
          'response_breakdown',
          'ssl_card',
          'headers',
          'health_score',
          'process',
          'service',
          'clients_chart',
          'quality',
          'ports',
          'license_version',
        ],
        discord_webhook_url: '',
        slack_webhook_url: '',
        telegram_bot_token: '',
        telegram_chat_id: '',
      })
    );
  });

  it('every call is a fresh form: a ticked box does not carry over to the next Add', () => {
    const first = emptyMonitorForm();
    first.allowedActions.pop();
    first.enabledMetrics.length = 0;
    expect(emptyMonitorForm().allowedActions).toHaveLength(6);
    expect(emptyMonitorForm().enabledMetrics).toHaveLength(11);
  });
});

describe('maintenance window: time conversion', () => {
  it('MySQL datetime -> the datetime-local value', () => {
    expect(toLocalInput('2026-08-12 02:00:00')).toBe('2026-08-12T02:00');
    expect(toLocalInput('2026-08-12T02:00:00')).toBe('2026-08-12T02:00');
  });

  it('an empty or invalid value makes no nonsense', () => {
    expect(toLocalInput(null)).toBe('');
    expect(toLocalInput('')).toBe('');
    expect(toLocalInput('nesmysl')).toBe('');
  });

  it('back to the MySQL format, empty = null', () => {
    expect(fromLocalInput('2026-08-12T02:00')).toBe('2026-08-12 02:00:00');
    expect(fromLocalInput('')).toBeNull();
  });

  it('the time does not move with the zone (no Date parsing)', () => {
    // With new Date() this string would be read as local time or UTC
    // depending on the browser, shifting maintenance by hours.
    expect(fromLocalInput(toLocalInput('2026-01-15 23:30:00'))).toBe('2026-01-15 23:30:00');
  });
});
