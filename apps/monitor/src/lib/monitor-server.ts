import type { ApiMonitor, MonitorServer } from '@/api/app-api';
import { formatDuration } from '@/lib/metric-format';
import { normalizeMonitorType } from '@/lib/monitor-type';
import { STATUS_RANK, type StatusMeta } from '@/lib/status';
import { formatRelative } from '@/lib/utils';

/**
 * A service and the server it runs on. Which one that is and what state it is
 * in decides the server (monitor_server.php), here are the words for it.
 */

type TranslateFn = (key: string, params?: Record<string, string | number> | string, fallback?: string) => string;

const isRouter = (server: { type: string }) => normalizeMonitorType(server.type) === 'openwrt';

/** The colour of the dot beside its name. */
export const SERVER_TONE: Record<MonitorServer['state'], StatusMeta['variant']> = {
  up: 'up',
  agent_silent: 'warning',
  quiet: 'warning',
  down: 'down',
  maintenance: 'info',
  paused: 'paused',
  new: 'neutral',
};

/** "Na serveru", before its name. Not "runs on": the service may be down. */
export function onServerText(server: MonitorServer, t: TranslateFn): string {
  return isRouter(server) ? t('server.on_router', 'Na routeru') : t('server.on_server', 'Na serveru');
}

/** "na serveru web01", for a line that says the kind of the service first. */
export function atServerText({ name, type }: MonitorServer, t: TranslateFn): string {
  return isRouter({ type })
    ? t('server.at_router', { name }, `na routeru ${name}`)
    : t('server.at_server', { name }, `na serveru ${name}`);
}

/** The heading over the services of a server or a router. */
export function servicesTitle(type: string, t: TranslateFn): string {
  return isRouter({ type })
    ? t('server.services_router', 'Služby na tomto routeru')
    : t('server.services_server', 'Služby na tomto serveru');
}

/** What is known of the machine, to follow its name. */
export function serverStateText(server: MonitorServer, lang: 'cs' | 'en', now: number, t: TranslateFn): string {
  const lasting = (iso: string | null) =>
    iso === null ? '' : formatDuration(Math.max(0, now - Date.parse(iso)) / 1000, lang);
  switch (server.state) {
    case 'up': {
      const time = server.heardAt === null ? '' : formatRelative(server.heardAt, lang, now);
      return t('server.heard', { time }, `ozval se ${time}`);
    }
    case 'agent_silent':
      return t('server.agent_silent', 'něco na něm odpovídá, ale jeho agent mlčí');
    case 'quiet':
      return t('server.quiet', { time: lasting(server.heardAt) }, `neozval se už ${lasting(server.heardAt)}`);
    case 'down':
      return t('server.down', { time: lasting(server.since) }, `má výpadek už ${lasting(server.since)}`);
    case 'maintenance':
      return t('server.maintenance', 'má údržbu');
    case 'paused':
      return t('server.paused', 'jeho sledování je pozastavené');
    case 'new':
      return t('server.new', 'zatím se neohlásil');
  }
}

/** The monitors that run on a server, those that need a look first. */
export function servicesOn(serverId: number, monitors: readonly ApiMonitor[]): ApiMonitor[] {
  return monitors
    .filter((m) => m.server?.id === serverId)
    .sort((a, b) => STATUS_RANK[a.status] - STATUS_RANK[b.status] || a.name.localeCompare(b.name));
}
