import { HealthBreakdown, HealthRing } from '@/components/health-ring';
import { ErrorState, Skeleton } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';
import { formatNumber } from '@/lib/metric-format';
import type { PublicHealth } from '@/lib/public-health';

/**
 * The public services score (owner decision: a health ring with its point
 * breakdown): the server's number, the components it was built from and the
 * named items that cost points.
 *
 * It is the score of the PUBLIC SET - availability, latency, alerts and data
 * freshness of the services on this page, no hardware - and the caption says
 * so. "—" is the server's "not enough data"; a request that failed is said
 * as a failure, never drawn as an empty ring.
 */
export function PublicHealthScore({ health, failed }: { health: PublicHealth | null; failed: boolean }) {
  const { t, lang } = useLanguage();
  const caption = t('public.health_caption', 'Skóre veřejných služeb');

  if (health === null) {
    return failed ? (
      <ErrorState tone="warning" message={t('public.health_failed', 'Skóre se nepodařilo načíst.')} />
    ) : (
      <Skeleton className="h-40 w-full" />
    );
  }

  const top = health.deductions.slice(0, 3);
  const scale = Math.max(10, ...top.map((d) => d.points));
  return (
    <div
      className="grid items-center gap-x-12 gap-y-6 sm:grid-cols-[max-content_minmax(0,30rem)] sm:justify-start"
      data-slot="public-health"
    >
      <HealthRing
        score={health.score}
        grade={health.grade}
        size="md"
        caption={caption}
        className="justify-self-start"
      />
      <div className="flex min-w-0 flex-col gap-4">
        {health.components.length > 0 && (
          <HealthBreakdown
            components={health.components}
            variant="compact"
            className="items-start [&>ul]:justify-start"
          />
        )}
        {health.assetsTotal != null && health.assetsScored != null && (
          <p className="text-muted-foreground text-sm">
            {t(
              'public.health_scored',
              { scored: health.assetsScored, total: health.assetsTotal },
              `Hodnoceno služeb: ${health.assetsScored} z ${health.assetsTotal}`
            )}
          </p>
        )}
        {/* What cost the points, worst first, the NetPulse deduction rows. The
          sentence is the server's, in the page language; the bar only ranks. */}
        {top.length > 0 && (
          <ul aria-label={t('public.health_deductions', 'Co ubírá body')} className="flex w-full flex-col gap-1.5">
            {top.map((d, i) => {
              const points = formatNumber(d.points, lang, 1);
              return (
                <li
                  key={`${d.monitorId ?? 'n'}-${d.component}-${i}`}
                  className="grid grid-cols-[minmax(0,1fr)_3.5rem_2.5rem] items-center gap-2.5"
                >
                  {/* Wraps, never truncates: the cut-off part was the number that
                    explains the deduction ("Odezva 1 240 ms, nad…", V-11). */}
                  <span className="text-muted-foreground text-sm break-words">
                    {d.monitorName && <span className="text-foreground">{d.monitorName} · </span>}
                    {d.label}
                  </span>
                  <span aria-hidden="true" className="bg-inset h-1.5 overflow-hidden rounded-full">
                    <span
                      className="bg-foreground/50 block h-full rounded-full"
                      style={{ width: `${Math.min(100, (d.points / scale) * 100)}%` }}
                    />
                  </span>
                  <span className="figure text-right text-sm">−{points}</span>
                </li>
              );
            })}
          </ul>
        )}
      </div>
      {failed && (
        <p className="text-warning text-2xs font-medium" role="status">
          {t('public.health_stale', 'Obnovení skóre selhalo, platí poslední známé.')}
        </p>
      )}
    </div>
  );
}
