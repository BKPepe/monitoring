import { Link } from 'react-router';
import type { MetricCorrelationsResponse, MetricRange } from '@/api/types';
import { useLanguage } from '@/context/language-context';
import { MetricHelpIcon } from '@/components/metric-help-icon';
import { localeFor } from '@/lib/metric-format';
import { metricPath } from '@/lib/metric-path';
import { cn } from '@/lib/utils';

/**
 * Which other metrics of the same device moved together with this one.
 *
 * The chart says CPU peaked at 19:40 and "what was running" answers with
 * processes; this answers with the device's other measurements - the peak came
 * with iowait, or with nothing at all.
 *
 * Two deliberate choices about honesty:
 *
 *   - A metric whose coefficient is undefined (it never changed, or too few
 *     overlapping samples) shows a dash and the reason, never a bar at zero.
 *     Zero would assert "these two are unrelated", which is a claim the data
 *     did not make.
 *   - The bar is diverging in blue/orange, not the status green/red. A
 *     negative correlation is not bad news; the colour carries direction only.
 */
export function CorrelationPanel({
  data,
  detailId,
  monitorId,
  range,
  onShowAll,
  showingAll,
}: {
  data: MetricCorrelationsResponse;
  /** The monitors.id of the detail page the metric sits under (/infrastructure/:id). */
  detailId: string | number | undefined;
  monitorId: number;
  /** The period the metrics were compared over, it opens with them. */
  range?: MetricRange;
  /** Loads every comparison, not only the strongest few. */
  onShowAll?: () => void;
  showingAll?: boolean;
}) {
  const { t, lang } = useLanguage();
  // The page of a year is compared over the last 30 days: older values are
  // kept as daily averages only.
  const days = data.cappedDays ?? null;

  if (data.correlations.length === 0) {
    return (
      <p className="text-muted-foreground text-xs">
        {data.samples > 0
          ? t('corr.no_others', 'Toto zařízení nehlásí žádnou další metriku, se kterou by šlo porovnávat.')
          : days !== null
            ? t(
                'corr.no_samples_days',
                { days },
                `Za posledních ${days} dní tu nejsou žádná měření, ze kterých by šlo počítat. Starší se ukládají jen jako denní průměry.`
              )
            : t('corr.no_samples', 'Za zvolené období nejsou od agenta žádná měření, ze kterých by šlo počítat.')}
      </p>
    );
  }

  // What the bars say, in words. The list is a set of coloured bars with
  // numbers; a screen reader was given no summary of it at all.
  const strongest = data.correlations.find((c) => c.r !== null);

  return (
    <div className="space-y-3">
      <p className="sr-only">
        {strongest
          ? t(
              'corr.summary',
              { label: strongest.label, value: formatR(strongest.r as number, lang), total: data.total },
              `Nejsilnější souběh má ${strongest.label} (${formatR(strongest.r as number, lang)}), porovnáno ${data.total} metrik.`
            )
          : t('corr.summary_none', 'Žádná z porovnávaných metrik nemá spočitatelný souběh.')}
      </p>
      <ul className="space-y-1">
        {data.correlations.map((c) => {
          const row = (
            <>
              <span className="flex min-w-0 flex-1 items-center gap-1.5 truncate">
                <span className="truncate">{c.label}</span>
                {/* Each metric explains itself here too - the list is where
                    people meet names like "free memory" or "RSRQ" for the
                    first time. Renders nothing when there is no explainer. */}
                <MetricHelpIcon metric={c.key} className="size-3 shrink-0" />
              </span>
              <CorrelationBar r={c.r} />
              <span
                className={cn(
                  'w-12 shrink-0 text-right font-mono text-xs tabular-nums',
                  c.r === null && 'text-muted-foreground'
                )}
              >
                {c.r === null ? '—' : formatR(c.r, lang)}
              </span>
            </>
          );

          return (
            <li key={c.key} className="border-border/40 border-b last:border-0">
              {detailId !== undefined ? (
                <Link
                  to={metricPath(detailId, monitorId, c.key, range)}
                  className="hover:bg-secondary/50 focus-visible:ring-ring -mx-2 flex items-center gap-3 rounded-md px-2 py-1.5 text-xs transition-colors focus-visible:ring-2 focus-visible:outline-none"
                >
                  {row}
                </Link>
              ) : (
                <div className="-mx-2 flex items-center gap-3 px-2 py-1.5 text-xs">{row}</div>
              )}
              {c.reason && (
                <p className="text-muted-foreground -mt-0.5 px-2 pb-1 text-3xs">
                  {c.reason === 'constant'
                    ? t('corr.reason_constant', 'hodnota se za tu dobu nezměnila, vztah nelze spočítat')
                    : t(
                        'corr.reason_few',
                        { pairs: c.pairs },
                        `měření se překrývají jen v ${c.pairs} bodech, na výpočet je to málo`
                      )}
                </p>
              )}
            </li>
          );
        })}
      </ul>

      <p className="text-muted-foreground text-2xs leading-relaxed">
        {days !== null
          ? t(
              'corr.from_days',
              { samples: data.samples, days },
              `Spočítáno z ${data.samples} měření, která agent poslal za posledních ${days} dní. Starší se ukládají jen jako denní průměry, a ty se porovnat nedají.`
            )
          : t(
              'corr.from_period',
              { samples: data.samples },
              `Spočítáno z ${data.samples} měření, která agent poslal za zvolené období.`
            )}{' '}
        {t(
          'corr.note',
          'Číslo je míra souběhu od -1 do +1: kladné znamená, že metriky rostly společně, záporné, že šly proti sobě. Souběh ale neříká nic o příčině - obojí může mít společného původce, nebo jít o náhodu.'
        )}
      </p>
      {data.total > data.correlations.length && (
        <p className="text-muted-foreground text-2xs">
          {t(
            'corr.truncated',
            { shown: data.correlations.length, total: data.total },
            `Zobrazeno ${data.correlations.length} nejsilnějších z ${data.total} porovnávaných metrik.`
          )}{' '}
          {/* A metric below the cut read as simply absent ("where is IPv4?"),
              so the rest has to be reachable rather than merely counted. */}
          {onShowAll && !showingAll && (
            <button
              type="button"
              onClick={onShowAll}
              className="text-link underline-offset-2 hover:underline focus-visible:ring-ring rounded focus-visible:ring-2 focus-visible:outline-none"
            >
              {t('corr.show_all', 'Zobrazit všechny')}
            </button>
          )}
        </p>
      )}
    </div>
  );
}

/**
 * Diverging bar: zero in the middle, positive to the right, negative to the
 * left. An undefined coefficient draws no bar at all - a zero-length bar at
 * the centre is indistinguishable from a measured zero.
 */
function CorrelationBar({ r }: { r: number | null }) {
  const { t, lang } = useLanguage();

  if (r === null) {
    return (
      <span className="relative h-3 w-28 shrink-0" aria-hidden="true">
        <span className="bg-border absolute inset-y-0 left-1/2 w-px" />
      </span>
    );
  }

  const width = Math.abs(r) * 50; // percent of the track, half per direction
  const positive = r >= 0;

  return (
    <span
      className="relative h-3 w-28 shrink-0"
      title={t('corr.bar_title', { value: formatR(r, lang) }, `Míra souběhu ${formatR(r, lang)}`)}
    >
      <span className="bg-secondary absolute inset-0 rounded-sm" />
      {/* Rounded at the data end only: the square end sits on the zero line
          the bar grows from. */}
      <span
        className={cn('absolute inset-y-0.5', positive ? 'rounded-r-[4px]' : 'rounded-l-[4px]')}
        style={{
          left: positive ? '50%' : `${50 - width}%`,
          width: `${width}%`,
          backgroundColor: positive ? 'var(--chart-corr-positive)' : 'var(--chart-corr-negative)',
        }}
      />
      {/* The zero line stays on top of the bar so the direction is readable
          even when the bar nearly fills its half. */}
      <span className="bg-border absolute inset-y-0 left-1/2 w-px" />
    </span>
  );
}

/** Always signed: "+0.87" reads as a direction, "0.87" only as a size. */
function formatR(r: number, lang: string): string {
  const two = { minimumFractionDigits: 2, maximumFractionDigits: 2 };
  const size = new Intl.NumberFormat(localeFor(lang), two).format(Math.abs(r));
  return `${r > 0 ? '+' : r < 0 ? '−' : ''}${size}`;
}
