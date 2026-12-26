import * as React from 'react';
import { ChevronDown, Headphones, LineChart, Users } from 'lucide-react';
import { Link } from 'react-router';
import { useSession } from '@/api/use-session';
import { KeyValueList, type KeyValueRow } from '@/components/ui/key-value';
import { Sparkline } from '@/components/sparkline';
import { StatBlock, StatRow } from '@/components/stat-block';
import { UptimeStrip, type RunningState, type UptimeDay } from './uptime-strip';
import { useLanguage } from '@/context/language-context';
import { formatNumber } from '@/lib/metric-format';
import type { SparkSample } from '@/lib/sparkline-segments';
import { monitorStatusKey, statusLabel, statusMeta, type StatusKey } from '@/lib/status';
import { cn, formatPercent } from '@/lib/utils';
import { lastsText, serverDay, serverStamp, stampText } from '@/lib/public-time';
import { coverageStart, formatCoverageDay } from '@/lib/window-coverage';

export interface PublicMonitor {
  id: number;
  name: string;
  type: string;
  status: string;
  /** The shared status key (C-11); an older server does not send it and it is derived. */
  statusKey?: string | null;
  category: string | null;
  responseMs: number | null;
  lastCheck: string | null;
  lastStatusChange: string | null;
  details: Record<string, unknown> | null;
  assetId: number | null;
  /** null = the agent does not report CPU; this tells whether charts exist. */
  cpu: number | null;
  ram: number | null;
  hdd: number | null;
  /** Announced-maintenance flag - future windows too (status stays 'up' then). */
  maintenance?: boolean;
  maintenanceDescription?: string | null;
  maintenanceStart?: string | null;
  maintenanceEnd?: string | null;
  /** true = the agent has been silent past agent_offline_timeout; null = no verdict. */
  agentSilent?: boolean | null;
  /** How long the present state has lasted, counted by the server. */
  sinceStatusChangeSeconds?: number | null;
}

/**
 * One service on the public page: its name, its state right now, the days
 * behind it and an expandable detail with the fields that make sense for its
 * type. The state is the only thing in the row with a colour. The strip and
 * the share are about days that are over, so they stay grey.
 *
 * The per-type fields mirror what the legacy page showed - Minecraft has a
 * version and MOTD, TeamSpeak its server process, the router its model and
 * radios. Only fields the API actually returned are rendered; a missing
 * value produces no row rather than a dash-filled skeleton, because on a
 * public page an empty grid reads as broken.
 */
/** Availability per window from action=uptime_windows; null = a window without measurements. */
export interface UptimeWindows {
  d1: number | null;
  d7: number | null;
  d30: number | null;
  d90: number | null;
  /** The first day with data in the 90-day window (server-local "Y-m-d", W1-B2). */
  since?: string | null;
}

export function PublicMonitorCard({
  monitor,
  uptime,
  uptimePct,
  windows,
  windowStart90 = null,
  days = 30,
  now,
  statusOnly = false,
}: {
  monitor: PublicMonitor;
  /** The day strip; null = its answer is still on the way (the row is held for it). */
  uptime: UptimeDay[] | null;
  /** 30-day availability; null = unmeasured yet -> a dash. */
  uptimePct: number | null;
  windows?: UptimeWindows | null;
  /** The first calendar day of the 90-day window, as the server counted it. */
  windowStart90?: string | null;
  /** The period the page shows (the strip and the row's figure). */
  days?: 30 | 90;
  /** The page's present moment: a time of today is written without its date. */
  now: number;
  /** A page with detailLevel 'status': no expanding, just state and numbers. */
  statusOnly?: boolean;
}) {
  const { t, lang } = useLanguage();
  const { session } = useSession();
  const signedIn = !!session?.authenticated;
  const [open, setOpen] = React.useState(false);
  const detailId = React.useId();
  const d = (monitor.details ?? {}) as Record<string, any>;

  const rows = buildRows(monitor, d, t, lang);
  const statusKey = publicStatusKey(monitor);
  const meta = statusMeta(statusKey);
  // The row's figure follows the period on screen: "99,98 %" beside a 90-day
  // strip must be the 90-day share, not the 30-day one.
  const pct = days === 90 ? (windows?.d90 ?? null) : uptimePct;
  const pctLabel =
    days === 90 ? t('public.uptime_90d', 'Dostupnost 90 dní') : t('public.stat_uptime', 'Dostupnost 30 dní');
  const samples = React.useMemo(() => responseSamples(uptime ?? []), [uptime]);
  // What is wrong at this moment, for the strip and for the word in the row.
  const running: RunningState | null =
    statusKey === 'down' || statusKey === 'warning' || statusKey === 'maintenance'
      ? { key: statusKey, since: serverDay(monitor.lastStatusChange) }
      : null;
  const lasts =
    running !== null && monitor.sinceStatusChangeSeconds != null
      ? lastsText(monitor.sinceStatusChangeSeconds, lang)
      : null;
  const maintenanceEnd = serverStamp(monitor.maintenanceEnd);
  const until = maintenanceEnd ? stampText(maintenanceEnd, now, lang) : monitor.maintenanceEnd;

  return (
    <li className="px-4 py-4 sm:px-5" data-status={statusKey}>
      {/* The row is a div, not a button: the name may be a link, and a link in a
          button is invalid HTML. The arrow is what opens the detail. On a phone
          the strip takes a line of its own under the name. */}
      <div className={PUBLIC_ROW}>
        <div className="min-w-0">
          {/* The detail lives in the app, which needs a login and shows a user only
              the monitors assigned to them - an anonymous visitor gets the name alone. */}
          {signedIn ? (
            <Link
              to={`/infrastructure/${monitor.id}`}
              className="text-foreground focus-visible:ring-ring block w-fit max-w-full truncate rounded-sm text-base leading-6 font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none"
              title={t('public.open_detail', 'Otevřít detail služby')}
            >
              {monitor.name}
            </Link>
          ) : (
            <span className="block truncate text-base leading-6 font-semibold">{monitor.name}</span>
          )}
          {/* The one status vocabulary (C-11), always as a word, the dot only repeats it. */}
          <p className="text-muted-foreground flex min-w-0 flex-wrap items-center gap-x-3 text-sm leading-5">
            <span
              data-slot="state"
              data-tone={meta.variant}
              className={cn('inline-flex flex-wrap items-center gap-x-1.5', STATE_WORD[meta.variant])}
            >
              <span
                aria-hidden="true"
                className={cn(
                  'size-2 shrink-0 rounded-full',
                  meta.dashed ? 'border border-dashed border-current' : 'bg-current',
                  meta.variant === 'up' && 'text-up',
                  meta.variant === 'down' && 'text-(--fill-down)'
                )}
              />
              {statusLabel(statusKey, t)}
              {lasts && <span className="font-normal">{lasts}</span>}
            </span>
            {statusKey === 'up' && liveCount(monitor, d, t)}
          </p>
          {/* Maintenance is unavailability too - just an announced one. The visitor should
              see WHY and until when. */}
          {monitor.status === 'maintenance' && (monitor.maintenanceDescription || monitor.maintenanceEnd) && (
            <p className="text-muted-foreground text-sm">
              {monitor.maintenanceDescription || t('public.maintenance', 'Údržba')}
              {until ? ' ' + t('public.maintenance_until', { until }, `(do ${until})`) : ''}
            </p>
          )}
        </div>
        <div className="max-lg:order-last max-lg:col-span-full min-w-0">
          {uptime === null ? (
            // The strip's row is held while daily_uptime is on the way: every
            // card grew by a strip when it answered, and the whole indexed
            // page jumped under the visitor's eyes (PA-10, layout shift).
            <span
              aria-hidden="true"
              data-strip-pending=""
              className="bg-muted/60 block h-7 rounded-[2px] motion-safe:animate-pulse"
            />
          ) : (
            uptime.length > 0 && <UptimeStrip days={uptime} running={running} />
          )}
        </div>
        <span title={pctLabel} className={cn('figure text-right text-sm', pct === null && 'text-muted-foreground')}>
          <span className="sr-only">{pctLabel}: </span>
          {formatPercent(pct, 2, lang)}
        </span>
        {statusOnly ? (
          <span aria-hidden="true" />
        ) : (
          <button
            type="button"
            onClick={() => setOpen((o) => !o)}
            aria-expanded={open}
            aria-controls={open ? detailId : undefined}
            aria-label={t('public.toggle_detail', 'Rozbalit detail')}
            className="text-muted-foreground hover:text-foreground hover:bg-raised focus-visible:ring-ring -mr-2 grid size-11 shrink-0 place-items-center rounded-md transition-colors focus-visible:ring-2 focus-visible:outline-none"
          >
            <ChevronDown
              aria-hidden="true"
              className={cn('size-5 transition-transform motion-reduce:transition-none', open && 'rotate-180')}
            />
          </button>
        )}
      </div>

      {open && !statusOnly && (
        <div id={detailId} className="bg-inset mt-3 space-y-4 rounded-lg border border-border p-4">
          {/* Availability over several windows - like HetrixTools. An unmeasured window is
              a dash: a fresh monitor has no "100 % over 90 days". */}
          {windows && (
            <div className="space-y-1.5">
              <StatRow cols={4}>
                {(
                  [
                    ['d1', t('public.win_24h', '24 h')],
                    ['d7', t('public.win_7d', '7 dní')],
                    ['d30', t('public.win_30d', '30 dní')],
                    ['d90', t('public.win_90d', '90 dní')],
                  ] as const
                ).map(([key, label]) => (
                  <StatBlock
                    key={key}
                    variant="plain"
                    size="xs"
                    label={label}
                    // Through the floor-safe formatter in the page language: printed
                    // raw it read "99.983 %" on a Czech page, and a window with
                    // a failure in it could round up to 100.
                    value={windows[key] === null ? null : formatPercent(windows[key], 2, lang)}
                  />
                ))}
              </StatRow>
              {coverageStart(windows.since, windowStart90) && (
                // A monitor younger than 90 days: the long windows cover only its history.
                <p className="text-muted-foreground text-2xs">
                  {t(
                    'public.win_since',
                    { date: formatCoverageDay(coverageStart(windows.since, windowStart90)!, lang) },
                    `Data od ${formatCoverageDay(coverageStart(windows.since, windowStart90)!, lang)}, delší okna pokrývají jen tuto dobu.`
                  )}
                </p>
              )}
            </div>
          )}
          <ResponseCurve samples={samples} days={days} />
          {/* Server load - only where an agent measures. */}
          {(monitor.cpu !== null || monitor.ram !== null || monitor.hdd !== null) && (
            <div className="space-y-1.5">
              <UsageBar label="CPU" percent={monitor.cpu} />
              <UsageBar label="RAM" percent={monitor.ram} />
              <UsageBar label={t('public.disk', 'Disk')} percent={monitor.hdd} />
            </div>
          )}
          {/* Hosting limits usage (cPanel) - with the formatted value
              ("1.45 GB / 50 GB"), because with limits the percentage alone does not
              say how much room actually remains. */}
          {(() => {
            const cp = d.cpanel_stats;
            if (!cp || typeof cp !== 'object') return null;
            const bars = CPANEL_KEYS.filter(([k]) => cp[k] && typeof cp[k].percent === 'number');
            if (bars.length === 0) return null;
            return (
              <div className="space-y-1.5">
                <p className="micro-label">{t('public.hosting_limits', 'Čerpání limitů hostingu')}</p>
                {bars.map(([k, labelKey, fallback]) => (
                  <UsageBar key={k} label={t(labelKey, fallback)} percent={cp[k].percent} detail={cp[k].formatted} />
                ))}
              </div>
            );
          })()}
          {rows.length > 0 && <KeyValueList dense rows={rows} />}
          {/* Charts live in the app's metric detail; the link only appears
              where an agent actually reports metrics (cpu !== null), so it
              never leads into an empty page. Verified: monitors 4 and 5 have
              no agent and get no link. */}
          {monitor.cpu !== null && signedIn && (
            <Link
              to={`/infrastructure/${monitor.id}/metric/${monitor.id}/cpu`}
              className="text-link inline-flex items-center gap-1.5 text-xs font-medium hover:underline"
            >
              <LineChart aria-hidden="true" className="size-3.5" />
              {t('public.view_charts', 'Zobrazit grafy metrik')}
            </Link>
          )}
        </div>
      )}
    </li>
  );
}

/** The columns every row shares with the line above the list: name, days, share, arrow. */
export const PUBLIC_ROW =
  'grid grid-cols-[minmax(0,1fr)_auto_auto] items-center gap-x-3 gap-y-3 lg:grid-cols-[18rem_minmax(0,1fr)_5rem_2.25rem] lg:gap-x-6';

/** A service that runs has a quiet word and a green dot. Anything else says so in its colour. */
const STATE_WORD: Record<ReturnType<typeof statusMeta>['variant'], string> = {
  up: '',
  down: 'text-down font-semibold',
  warning: 'text-warning font-semibold',
  info: 'text-info font-semibold',
  paused: '',
  neutral: '',
};

interface ResponseSamples {
  points: SparkSample[];
  window: { from: number; to: number } | null;
  measured: number[];
}

/**
 * The strip's days as a time series of their average response. x is the
 * middle of each day and the window runs to the end of the last one (today),
 * so a day nobody measured - today before its first check included - is a
 * gap, never a line drawn across it. An older server without the day key
 * gets the days spaced by their position.
 */
function responseSamples(days: readonly UptimeDay[]): ResponseSamples {
  const DAY = 86_400_000;
  const at = (day: UptimeDay, i: number) => {
    const t = day.day ? Date.parse(`${day.day}T12:00:00`) : NaN;
    return Number.isFinite(t) ? t : i * DAY;
  };
  const points = days.map((day, i) => ({
    t: at(day, i),
    v: typeof day.avgMs === 'number' && Number.isFinite(day.avgMs) ? day.avgMs : null,
  }));
  const measured = points.map((p) => p.v).filter((v): v is number => v !== null);
  const window = points.length > 0 ? { from: points[0].t - DAY / 2, to: points[points.length - 1].t + DAY / 2 } : null;
  return { points, window, measured };
}

/**
 * The daily response over the strip's period, larger in the expanded detail:
 * the curve, the best-worst day beside it and a visible caption, because a
 * tooltip does not exist on touch and an unexplained squiggle says nothing.
 * Fewer than two measured days draw nothing - a single point is no trend.
 */
function ResponseCurve({ samples, days }: { samples: ResponseSamples; days: 30 | 90 }) {
  const { t, lang } = useLanguage();
  if (samples.measured.length < 2) return null;
  const min = Math.min(...samples.measured);
  const max = Math.max(...samples.measured);
  const range =
    min === max ? `${formatNumber(max, lang, 0)} ms` : `${formatNumber(min, lang, 0)}–${formatNumber(max, lang, 0)} ms`;
  const label = days === 90 ? t('public.latency_90d', 'Odezva 90 dní') : t('public.latency_30d', 'Odezva 30 dní');
  return (
    <div className="space-y-1">
      <div className="flex items-baseline justify-between gap-3">
        <p className="micro-label">{label}</p>
        <p className="figure text-muted-foreground text-xs">{range}</p>
      </div>
      <Sparkline points={samples.points} window={samples.window} tone="latency" unit="ms" className="h-12" />
      <p className="text-muted-foreground text-2xs">
        {t(
          'public.latency_hint',
          'Každý bod je denní průměr odezvy, čísla vpravo nahoře jsou nejlepší a nejhorší den. Mezera je den bez měření.'
        )}
      </p>
    </div>
  );
}

/**
 * The card's status key. An agent past its offline timeout keeps the last
 * status it reported, which is no longer known: the verdict above already
 * counts it as "unknown state", and a green dot next to that verdict
 * contradicted it. A worse status (down, maintenance) stays - it says more.
 */
export function publicStatusKey(monitor: PublicMonitor): StatusKey {
  const key = monitorStatusKey(monitor);
  return monitor.agentSilent === true && (key === 'up' || key === 'warning') ? 'unknown_stale' : key;
}

/** The one live number worth showing collapsed - players online, people in voice. Only while the service runs. */
function liveCount(
  monitor: PublicMonitor,
  d: Record<string, any>,
  t: (key: string, params?: Record<string, string | number> | string, fallback?: string) => string
): React.ReactNode {
  const count = (Icon: typeof Users, text: string, title?: string) => (
    <span className="inline-flex items-center gap-1.5 tabular-nums" title={title}>
      <Icon aria-hidden="true" className="size-3.5" />
      {text}
    </span>
  );
  if (monitor.type === 'minecraft' && d.players_online != null && d.players_max != null) {
    return count(Users, `${d.players_online} / ${d.players_max}`);
  }
  if (monitor.type === 'discord' && d.presence_count != null) {
    return count(Users, t('public.discord_online', { n: d.presence_count }, `${d.presence_count} online`));
  }
  // TeamSpeak: connected clients, same headset + "3 / 32" the legacy page had.
  if (monitor.type === 'teamspeak' && d.clients_online != null) {
    return count(
      Headphones,
      `${d.clients_online}${d.clients_max != null ? ` / ${d.clients_max}` : ''}`,
      t('public.ts_clients', 'Připojení klienti')
    );
  }
  return null;
}

/**
 * The legacy page's "mini chart": a horizontal usage bar with the value.
 * Colour by pressure - green under 70, amber under 90, red above - matching
 * the legacy chart-bar-fill classes. null renders nothing, never an empty bar
 * pretending to be a measured zero.
 */
function UsageBar({ label, percent, detail }: { label: string; percent: number | null; detail?: string }) {
  const { lang } = useLanguage();
  if (percent === null || percent === undefined || !Number.isFinite(percent)) return null;
  const clamped = Math.min(100, Math.max(0, percent));
  return (
    <div className="flex items-center gap-3 text-xs">
      <span className="micro-label w-20 shrink-0">{label}</span>
      <span className="bg-muted h-1.5 min-w-0 flex-1 overflow-hidden rounded-full">
        <span
          className={cn(
            'block h-full rounded-full',
            clamped >= 90 ? 'bg-down' : clamped >= 70 ? 'bg-warning' : 'bg-up'
          )}
          style={{ width: `${clamped}%` }}
        />
      </span>
      {/* nowrap: "39.01 GB / 124.4 GB" did not fit the fixed width and wrapped
          onto two lines - the value takes what it needs and the bar shrinks,
          not the legibility. */}
      <span className="figure shrink-0 text-right whitespace-nowrap" title={detail}>
        {detail ?? `${formatNumber(percent, lang, 1)} %`}
      </span>
    </div>
  );
}

/**
 * cpanel_stats keys in the order the legacy page shows them, with the label's
 * translation key - the labels were Czech words on the English page too.
 */
const CPANEL_KEYS: [string, string, string][] = [
  ['disk', 'public.cp_disk', 'Disk'],
  ['memory', 'public.cp_memory', 'RAM'],
  ['database', 'public.cp_database', 'DB'],
  ['bandwidth', 'public.cp_bandwidth', 'Přenos'],
  ['inodes', 'public.cp_inodes', 'Inody'],
  ['processes', 'public.cp_processes', 'Procesy'],
  ['cpu', 'public.cp_cpu', 'CPU'],
];

function buildRows(
  monitor: PublicMonitor,
  d: Record<string, any>,
  t: (key: string, params?: Record<string, string | number> | string, fallback?: string) => string,
  lang: string
): KeyValueRow[] {
  const rows: KeyValueRow[] = [];
  const add = (label: string, value: unknown, mono = true) => {
    if (value === null || value === undefined || value === '') return;
    // Jen skalary. `members` z Discordu je POLE OBJEKTU a String() z nej
    // udela "[object Object],[object Object]" - presne to se ukazalo na
    // produkci. Objekt, ktery neumime zobrazit, radek proste nevytvori.
    if (typeof value === 'object') return;
    rows.push({ label, value: String(value), mono });
  };

  // Type-specific fields first - they are why someone expands the card.
  switch (monitor.type) {
    case 'minecraft':
      add(t('public.f_version', 'Verze'), d.version);
      add(t('public.f_motd', 'Popis (MOTD)'), d.motd, false);
      break;
    // The public details are an allowlist (bk_public_monitor_details): the
    // ts3server process and the router's radios stay with signed-in users,
    // so the card has no rows for them.
    case 'teamspeak':
      add(t('public.f_version', 'Verze'), d.version);
      break;
    case 'discord':
      // Numbers only, the server keeps the names. How many are online is in
      // the badge of the header.
      if (typeof d.voice_channels_used === 'number' && d.voice_channels_used > 0) {
        add(t('public.f_voice_channels', 'Obsazené hlasové kanály'), d.voice_channels_used);
      }
      break;
    case 'openwrt':
      add(t('public.f_model', 'Model'), d.model);
      add(t('public.f_os', 'Systém'), d.os, false);
      break;
  }

  add(t('public.f_last_check', 'Poslední kontrola'), fmtStamp(monitor.lastCheck, lang));
  // Of that check. The curve above has whole days, and an outage has no response at all.
  add(
    t('public.response', 'Odezva'),
    monitor.responseMs === null ? null : `${formatNumber(monitor.responseMs, lang, 0)} ms`
  );
  add(t('public.f_last_change', 'Poslední změna stavu'), fmtStamp(monitor.lastStatusChange, lang));
  return rows;
}

/**
 * A server timestamp ("2026-09-23 10:00:00" or ISO) in the page language and
 * the visitor's time zone, like the update time above; an unparseable value
 * is shown as sent rather than as "Invalid Date".
 */
function fmtStamp(v: string | null, lang: string): string | null {
  if (!v) return null;
  const at = new Date(v.includes('T') ? v : v.replace(' ', 'T'));
  return Number.isNaN(at.getTime())
    ? v
    : at.toLocaleString(lang === 'en' ? 'en-GB' : 'cs-CZ', { dateStyle: 'medium', timeStyle: 'short' });
}
