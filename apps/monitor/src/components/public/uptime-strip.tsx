import * as React from 'react';
import { dayCellStatus } from '@/components/day-strip';
import { useLanguage } from '@/context/language-context';
import type { DayStatus, DayUptime } from '@/data/model';
import { cn } from '@/lib/utils';

/** One day of `action=daily_uptime` (C-7), as the public card receives it. */
export type UptimeDay = DayUptime;

/** A state that lasts right now, and the server's day it began on (null = not known, so only today is certain). */
export interface RunningState {
  key: 'down' | 'warning' | 'maintenance';
  since: string | null;
}

/** Days that are over are grey, whatever happened in them. */
const PAST: Record<DayStatus, string> = {
  up: 'bg-foreground/25',
  warning: 'bg-foreground/45',
  down: 'bg-foreground/65',
  maintenance: 'border border-foreground/50',
  partial: 'border border-foreground/30',
  nodata: 'bg-foreground/20',
};

/** The days of an outage that has not ended belong to the present and have its colour. */
const RUNNING: Record<RunningState['key'], string> = {
  down: 'bg-(--fill-down)',
  warning: 'bg-warning',
  maintenance: 'bg-info',
};

/** Minutes of trouble in a day; null when the server did not count them. */
function troubleMinutes(day: UptimeDay, status: DayStatus): number | null {
  if (status === 'warning') return day.degradedMin ?? null;
  if (status === 'maintenance') return day.maintenanceMin ?? null;
  return day.downMin ?? (day.uptimePct == null ? null : ((100 - day.uptimePct) / 100) * 1440);
}

/** Days without trouble have one height each. */
const FLAT: Partial<Record<DayStatus, string>> = { up: 'h-1', partial: 'h-1', nodata: 'h-0.5' };

/**
 * The longer the trouble, the taller the bar: under ten minutes, under an
 * hour, under six hours, more. A length nobody counted takes the full height,
 * so an unknown outage never looks like a short one.
 */
function barHeight(day: UptimeDay, status: DayStatus): string {
  const flat = FLAT[status];
  if (flat) return flat;
  const minutes = troubleMinutes(day, status);
  if (minutes === null || minutes >= 360) return 'h-full';
  return minutes < 10 ? 'h-[45%]' : minutes < 60 ? 'h-[62%]' : 'h-[80%]';
}

/**
 * Outages by day, one bar a day, today on the right.
 *
 * Every day with a failure used to be one full red cell, so 28 seconds of an
 * outage in October looked the same as a service that is down right now, and
 * a healthy fleet looked like a fire (owner, 12/2026). Now the height says how
 * long the outage of that day was and the colour says it is not over.
 *
 * A caption under the strip shows the hovered, tapped or keyboard-picked day:
 * a title= tooltip does not exist on touch. It lies over the row's padding, so
 * picking a day moves nothing. An unknown status - the 'paused' an older
 * server sent for an unmeasured day included - is drawn as unmeasured: a day
 * nobody measured is not a day without outages.
 */
export function UptimeStrip({ days, running = null }: { days: UptimeDay[]; running?: RunningState | null }) {
  const { t } = useLanguage();
  // Ninety cells share a phone row too; the gap shrinks with them so the
  // cells, not the gaps, carry the width (NetPulse-thin bars).
  const dense = days.length > 45;
  const [picked, setPicked] = React.useState<number | null>(null);

  if (days.length === 0) {
    return (
      <p className="text-muted-foreground text-2xs">{t('public.no_history', 'Historie zatím není k dispozici')}</p>
    );
  }

  // The cells are marks, not controls, so the strip takes focus as a whole
  // and the arrow keys walk the days: the day detail was mouse- and
  // touch-only (PA-7).
  const last = days.length - 1;
  const onKeyDown = (e: React.KeyboardEvent<HTMLDivElement>) => {
    const from = picked ?? last;
    const next =
      e.key === 'ArrowLeft'
        ? Math.max(0, from - 1)
        : e.key === 'ArrowRight'
          ? Math.min(last, from + 1)
          : e.key === 'Home'
            ? 0
            : e.key === 'End'
              ? last
              : null;
    if (next === null) return;
    e.preventDefault();
    setPicked(next);
  };
  const shown = picked != null ? days[picked] : null;
  const isRunning = (day: UptimeDay, i: number, status: DayStatus) =>
    running !== null &&
    status !== 'up' &&
    status !== 'partial' &&
    status !== 'nodata' &&
    (i === last || (running.since !== null && day.day != null && day.day >= running.since));

  return (
    <div className="relative w-full min-w-0">
      <div
        role="group"
        tabIndex={0}
        aria-label={`${t('public.uptime_strip_aria', { days: days.length }, `Dostupnost po dnech, posledních ${days.length} dní`)} (${t('day.keys_hint', 'šipkami vlevo a vpravo po dnech')})`}
        // The newest day first: it is the one a visitor comes to check.
        onFocus={(e) => e.target === e.currentTarget && setPicked((p) => p ?? last)}
        onBlur={(e) => e.target === e.currentTarget && setPicked(null)}
        onKeyDown={onKeyDown}
        onMouseLeave={() => setPicked(null)}
        className={cn(
          'focus-visible:ring-ring flex rounded-[3px] focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none',
          dense ? 'gap-px' : 'gap-[2px] sm:gap-[3px]'
        )}
      >
        {days.map((d, i) => {
          const status = dayCellStatus(d.status);
          const now = isRunning(d, i, status);
          return (
            // Span, not button: a cell is a mark to read, and 30 tab stops per
            // service would bury the rest of the page. The whole height of the
            // strip answers the pointer, however short the bar is. The cell has
            // the height, not the row around it: on paper every div is as tall
            // as what is in it (theme.css), and the bars all came out flat.
            <span
              key={d.day ?? `${d.date}-${i}`}
              role="img"
              aria-label={`${d.date} ${d.detail ?? ''}`.trim()}
              data-day-status={status}
              data-running={now || undefined}
              onMouseEnter={() => setPicked(i)}
              onClick={(e) => {
                e.stopPropagation();
                setPicked(i);
              }}
              className={cn('flex h-7 min-w-0 flex-1 items-end rounded-[1px]', picked === i && 'bg-foreground/15')}
            >
              <span
                className={cn(
                  'block w-full rounded-[1px]',
                  barHeight(d, status),
                  now && running ? RUNNING[running.key] : PAST[status]
                )}
              />
            </span>
          );
        })}
      </div>
      {/* aria-live reads the day the arrow keys land on. */}
      <p
        aria-live="polite"
        className="text-muted-foreground pointer-events-none absolute inset-x-0 top-full truncate text-right text-3xs leading-4 tabular-nums"
      >
        {shown ? `${shown.date} ${shown.detail ?? ''}`.trim() : ''}
      </p>
    </div>
  );
}

/**
 * What the strips say, in one sentence, and the days that need a word of
 * their own - only those that are on the page, not a table of six colours.
 */
export function UptimeStripLegend({ series }: { series: Record<string, UptimeDay[]> | null }) {
  const { t } = useLanguage();
  const seen = new Set<DayStatus>();
  for (const days of Object.values(series ?? {})) for (const d of days) seen.add(dayCellStatus(d.status));
  const extra: [DayStatus, string][] = [
    ['warning', t('day.warning', 'Zhoršená odezva')],
    ['maintenance', t('common.maintenance', 'Údržba')],
    ['partial', t('day.partial', 'Měřeno jen zčásti')],
    ['nodata', t('reports.not_measured', 'Bez měření')],
  ];
  return (
    <p className="text-muted-foreground flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
      <span>
        {t(
          'public.strip_legend',
          'Sloupek je jeden den, vpravo je dnešek. Čím je vyšší, tím delší výpadek ten den byl. Barvu má jen to, co ještě trvá.'
        )}
      </span>
      {extra
        .filter(([status]) => seen.has(status))
        .map(([status, label]) => (
          <span key={status} className="inline-flex items-center gap-1.5">
            <span aria-hidden="true" className="flex h-3 w-2 items-end">
              <span className={cn('block w-full rounded-[1px]', FLAT[status] ?? 'h-full', PAST[status])} />
            </span>
            {label}
          </span>
        ))}
    </p>
  );
}
