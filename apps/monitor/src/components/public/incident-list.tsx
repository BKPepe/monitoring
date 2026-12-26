import * as React from 'react';
import { ChevronDown } from 'lucide-react';
import { useLanguage } from '@/context/language-context';
import { formatDuration } from '@/lib/metric-format';
import { agoText, lastsText, serverStamp, stampText, windowText } from '@/lib/public-time';
import type { StatusKey } from '@/lib/status';
import { cn } from '@/lib/utils';

export interface IncidentUpdate {
  status: string;
  message: string;
  /** The app wrote it by itself. Only a plain `false` is somebody's own words. */
  automatic?: boolean;
  at: string;
  atIso?: string | null;
}

export interface PublicIncident {
  id: number;
  title: string;
  /** 'open' | 'investigating' | 'resolved' - the state decides, not a guess. */
  status: string;
  impact: string | null;
  /** The monitor the lifecycle opened it for; null = announced by hand for no one monitor. */
  monitorId?: number | null;
  /** The server's wall time, and the same moment with its zone, which is the one to count from. */
  createdAt: string;
  createdAtIso?: string | null;
  resolvedAt: string | null;
  resolvedAtIso?: string | null;
  /** When somebody took it over; who it was the public answer never says. */
  acknowledgedAt?: string | null;
  acknowledgedAtIso?: string | null;
  /** Seconds; the page formats it in the reader's language. */
  durationSecs: number | null;
  /** Resolution progress (investigating -> identified -> ...) from incident_updates. */
  updates?: IncidentUpdate[];
  /** The post-resolution summary - the admin writes it precisely for the public. */
  postmortem?: string | null;
}

type TranslateFn = ReturnType<typeof useLanguage>['t'];

/** What people wrote. The rest are the app's own sentences, which say nothing the page does not. */
const written = (inc: PublicIncident) => (inc.updates ?? []).filter((u) => u.message && u.automatic === false);

export const startedAt = (inc: PublicIncident) => serverStamp(inc.createdAtIso ?? inc.createdAt);
export const endedAt = (inc: PublicIncident) => serverStamp(inc.resolvedAtIso ?? inc.resolvedAt);

/**
 * Somebody works on it: the incident was taken over or written to. That it is
 * open says nothing of the kind - every outage opens one by itself, and
 * "řešíme" stood over an outage nobody had looked at for two weeks.
 */
export function incidentHandled(inc: PublicIncident): boolean {
  return inc.acknowledgedAt != null || written(inc).length > 0;
}

/** The lifecycle names an incident "Výpadek: E-shop". The page around it already says it is an outage. */
export function incidentName(inc: PublicIncident): string {
  return inc.title.replace(/^Výpadek: /, '');
}

/** One thing that is not all right at this moment. */
export interface NowRow {
  key: string;
  name: string;
  statusKey: StatusKey;
  /** The state in words; null for an incident announced for no one service. */
  label: string | null;
  since: Date | null;
  secs: number | null;
  /** Maintenance: when it is to end and what is being done, as announced. */
  until?: Date | null;
  note?: string | null;
  incident: PublicIncident | null;
}

/** The row says more than the list of services does: an announcement, or what people wrote about the outage. */
export function saysMore({ name, label, incident }: NowRow): boolean {
  if (label === null) return true;
  return incident !== null && (incidentName(incident) !== name || incidentHandled(incident));
}

/**
 * What is happening right now, under the verdict: how long it lasts, since
 * when, and what people wrote about it. The only place of the page besides a
 * service's own state where an outage has a colour.
 */
export function NowList({ rows, named, now }: { rows: readonly NowRow[]; named: boolean; now: number }) {
  const { t, lang } = useLanguage();
  if (rows.length === 0) return null;
  // "2 hodiny 20 minut, od 11:31", and a maintenance window from when to when.
  const time = (row: NowRow) => {
    if (row.since !== null && row.until != null) return windowText(row.since, row.until, now, lang);
    if (row.secs === null && row.since === null) return null;
    const lasts = lastsText(row.secs ?? (now - (row.since as Date).getTime()) / 1000, lang);
    if (row.since === null) return lasts;
    const at = stampText(row.since, now, lang);
    return t('public.now_since', { lasts, at }, `${lasts}, od ${at}`);
  };
  // The one service the headline already names: only the time is new.
  if (named && rows.length === 1) {
    const text = time(rows[0]);
    return (
      <div className="space-y-2">
        {text && <p className="text-base">{t('public.now_lasts', { time: text }, `Trvá ${text}.`)}</p>}
        <Written incident={rows[0].incident} name={rows[0].name} now={now} />
      </div>
    );
  }
  return (
    <ul className="space-y-2">
      {rows.map((row) => (
        <li key={row.key} className="text-base">
          <div className="flex flex-wrap items-baseline gap-x-2.5">
            <span className="font-semibold">{row.name}</span>
            {row.label && <span className={cn('font-medium', WORD[row.statusKey])}>{row.label}</span>}
            <span className="text-muted-foreground max-sm:w-full">
              {[time(row), row.note].filter(Boolean).join(', ')}
            </span>
          </div>
          <Written incident={row.incident} name={row.name} now={now} />
        </li>
      ))}
    </ul>
  );
}

const WORD: Record<StatusKey, string> = {
  up: 'text-muted-foreground',
  down: 'text-down',
  warning: 'text-warning',
  maintenance: 'text-info',
  paused: 'text-muted-foreground',
  unknown_new: 'text-muted-foreground',
  unknown_stale: 'text-warning',
};

/** What people said about an incident, newest first: the last word in full, the rest one click away. */
function Written({ incident, name, now }: { incident: PublicIncident | null; name: string; now: number }) {
  const { t, lang } = useLanguage();
  if (incident === null) return null;
  // A title somebody gave it says more than the name of the service above it.
  const title = incidentName(incident) === name ? null : incident.title;
  const updates = written(incident).reverse();
  const taken = updates.length > 0 ? null : serverStamp(incident.acknowledgedAtIso ?? incident.acknowledgedAt);
  if (title === null && updates.length === 0 && taken === null) return null;
  const line = (u: IncidentUpdate, i: number) => {
    const at = serverStamp(u.atIso ?? u.at);
    return (
      <li key={i}>
        <span className="font-medium">{updateStatusLabel(u.status, t)}:</span> {u.message}{' '}
        {at && <span className="text-muted-foreground whitespace-nowrap">{stampText(at, now, lang)}</span>}
      </li>
    );
  };
  return (
    <div className="mt-1 max-w-[65ch] text-sm">
      {title !== null && <p className="font-semibold break-words">{title}</p>}
      {taken !== null && (
        <p className="text-muted-foreground">
          {t('public.taken_over', { at: stampText(taken, now, lang) }, `Řešíme to od ${stampText(taken, now, lang)}.`)}
        </p>
      )}
      {updates.length > 0 && <ul>{line(updates[0], 0)}</ul>}
      {updates.length > 1 && (
        <details className="group">
          <summary className="text-muted-foreground hover:text-foreground focus-visible:ring-ring flex min-h-11 w-fit cursor-pointer list-none items-center gap-1 rounded-sm font-medium transition-colors focus-visible:ring-2 focus-visible:outline-none sm:min-h-8 [&::-webkit-details-marker]:hidden">
            {t('public.updates_earlier', { n: updates.length - 1 }, `Předchozí zprávy (${updates.length - 1})`)}
            <ChevronDown
              aria-hidden="true"
              className="size-4 transition-transform group-open:rotate-180 motion-reduce:transition-none"
            />
          </summary>
          <ul className="space-y-1.5 pb-1">{updates.slice(1).map(line)}</ul>
        </details>
      )}
    </div>
  );
}

/**
 * Outages that are over: one quiet line each, by when they ended. No colour
 * and no state chip, the heading above says they are past. What people wrote
 * about one, the summary above all, stays under its line.
 */
export function PastOutages({ incidents, now }: { incidents: readonly PublicIncident[]; now: number }) {
  const { t, lang } = useLanguage();
  const [shown, setShown] = React.useState(10);
  return (
    <>
      <ul className="divide-y divide-border">
        {incidents.slice(0, shown).map((inc) => {
          const to = endedAt(inc);
          const until =
            to && t('public.past_until', { at: stampText(to, now, lang) }, `do ${stampText(to, now, lang)}`);
          const notes = written(inc);
          return (
            <li key={inc.id} className="py-2.5 text-sm">
              <div className="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 sm:grid-cols-[minmax(0,20rem)_9rem_9rem_max-content]">
                <span className="min-w-0 break-words">{incidentName(inc)}</span>
                <span className="text-muted-foreground max-sm:order-last max-sm:col-span-2 max-sm:text-xs">
                  {inc.durationSecs != null &&
                    t(
                      'public.past_lasted',
                      { time: formatDuration(inc.durationSecs, lang) },
                      `trval ${formatDuration(inc.durationSecs, lang)}`
                    )}
                  {until && <span className="sm:hidden">, {until}</span>}
                </span>
                <span className="text-muted-foreground text-right sm:text-left">{to && agoText(to, now, lang)}</span>
                <span className="text-muted-foreground tabular-nums max-sm:hidden">{until}</span>
              </div>
              {(notes.length > 0 || inc.postmortem) && (
                <div className="text-muted-foreground mt-1.5 max-w-[65ch] space-y-1.5 text-sm">
                  {notes.map((u, i) => (
                    <p key={i}>
                      {updateStatusLabel(u.status, t)}: {u.message}
                    </p>
                  ))}
                  {inc.postmortem && (
                    <p className="whitespace-pre-wrap">
                      <span className="text-foreground font-medium">
                        {t('public.postmortem', 'Co se stalo (postmortem)')}:
                      </span>{' '}
                      {inc.postmortem}
                    </p>
                  )}
                </div>
              )}
            </li>
          );
        })}
      </ul>
      {incidents.length > shown && (
        <button
          type="button"
          onClick={() => setShown((n) => n + 10)}
          className="text-link focus-visible:ring-ring mt-2 min-h-11 rounded-sm text-sm font-medium hover:underline focus-visible:ring-2 focus-visible:outline-none"
        >
          {t(
            'public.show_more_events',
            { n: incidents.length - shown },
            `Zobrazit další (${incidents.length - shown})`
          )}
        </button>
      )}
    </>
  );
}

/** States from incident_updates - enumerated, so a missing translation cannot leak into EN. */
function updateStatusLabel(status: string, t: TranslateFn): string {
  switch (status) {
    case 'open':
      return t('public.upd_open', 'Nahlášeno');
    case 'investigating':
      return t('public.upd_investigating', 'Vyšetřuje se');
    case 'identified':
      return t('public.upd_identified', 'Příčina nalezena');
    case 'monitoring':
      return t('public.upd_monitoring', 'Sledujeme');
    case 'resolved':
      return t('public.upd_resolved', 'Vyřešeno');
    default:
      return status;
  }
}
