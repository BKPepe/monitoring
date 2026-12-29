import * as React from 'react';
import { MapPin } from 'lucide-react';
import { Panel } from '@/components/ui/panel';
import { useLanguage } from '@/context/language-context';
import { formatMs, formatPercent } from '@/lib/utils';
import { ErrorState, LoadingState } from '@/components/ui/states';

interface Region {
  /** null = the node does not report its location. No guessing. */
  location: string | null;
  checks: number;
  upChecks: number;
  downChecks: number;
  successRate: number | null;
  avgResponseMs: number | null;
  monitors: number;
  lastSeen: string | null;
}

/**
 * Where the checks really ran from.
 *
 * Deliberately NOT a world map with dots: checks today run mostly from one
 * place (cron on the hosting) and lit-up dots across continents would claim
 * something untrue. Only what is in `checked_from` is listed -
 * including an honest "location not given" for rows without one.
 *
 * With `monitorId` it stands under the chart of one monitor's response, which
 * holds the checks of one place only. Until there is another place to compare
 * with, it is not there at all.
 */
export function RegionsPanel({ refreshKey = 0, monitorId }: { refreshKey?: number; monitorId?: number }) {
  const { t, lang } = useLanguage();
  const [regions, setRegions] = React.useState<Region[] | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [attempt, setAttempt] = React.useState(0);

  React.useEffect(() => {
    let active = true;
    const of = monitorId === undefined ? '' : `&monitor_id=${monitorId}`;
    fetch(`/status/api.php?action=regions&days=7${of}`, { credentials: 'include' })
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`))))
      .then((d) => {
        if (!active) return;
        if (!Array.isArray(d?.regions)) throw new Error('invalid response');
        // A server that does not know `monitor_id` answers with every monitor.
        setRegions(monitorId === undefined || d.monitorId === monitorId ? d.regions : []);
        setError(null);
      })
      .catch(() => {
        if (active) setError(t('regions.load_error', 'Přehled měřicích míst se nepodařilo načíst.'));
      });
    return () => {
      active = false;
    };
  }, [t, refreshKey, attempt, monitorId]);

  const total = regions?.reduce((sum, r) => sum + r.checks, 0) ?? 0;

  if (monitorId !== undefined && !error && (regions?.length ?? 0) < 2) return null;

  return (
    <Panel
      icon={MapPin}
      title={t('regions.title', 'Měřicí místa')}
      hint={
        monitorId === undefined
          ? t('regions.subtitle', 'Odkud se kontroly za posledních 7 dní skutečně prováděly.')
          : t(
              'regions.of_monitor',
              'Graf a čísla nahoře jsou z místa, kde běží monitoring. Tady je posledních 7 dní ze všech míst.'
            )
      }
      bodyClassName="flex flex-col gap-2"
    >
      {error ? (
        <ErrorState message={error} onRetry={() => setAttempt((n) => n + 1)} />
      ) : regions === null ? (
        <LoadingState label={t('common.loading', 'Načítám…')} />
      ) : regions.length === 0 ? (
        <p className="text-muted-foreground py-4 text-center text-sm">
          {t('regions.empty', 'Za posledních 7 dní neproběhla žádná kontrola.')}
        </p>
      ) : (
        regions.map((r, i) => {
          const share = total > 0 ? (r.checks / total) * 100 : 0;
          return (
            <div key={r.location ?? `unknown-${i}`} className="rounded-lg border border-border p-3">
              <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                <span className="text-sm font-semibold">
                  {r.location ?? (
                    <span className="text-muted-foreground italic">{t('regions.unknown', 'Místo neuvedeno')}</span>
                  )}
                </span>
                <span className="text-muted-foreground text-xs">
                  {t('regions.checks', { count: r.checks }, `${r.checks} kontrol`)}
                  {monitorId === undefined &&
                    ` · ${t('regions.monitors', { count: r.monitors }, `${r.monitors} monitorů`)}`}
                </span>
              </div>

              {/* Share of the total check count - a proportion, not a map. */}
              <div className="bg-muted mt-2 h-1.5 w-full overflow-hidden rounded-full">
                <div className="bg-primary h-full rounded-full" style={{ width: `${share}%` }} />
              </div>

              <div className="text-muted-foreground mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs">
                <span>
                  {t('regions.success', 'Úspěšnost')}:{' '}
                  <strong
                    className={
                      r.successRate == null
                        ? 'text-muted-foreground'
                        : r.successRate >= 99
                          ? 'text-up'
                          : r.successRate >= 95
                            ? 'text-warning'
                            : 'text-down'
                    }
                  >
                    {formatPercent(r.successRate, 2, lang)}
                  </strong>
                </span>
                <span>
                  {t('regions.avg_latency', 'Průměrná odezva')}:{' '}
                  <strong className="text-foreground">{formatMs(r.avgResponseMs, lang)}</strong>
                </span>
                {r.downChecks > 0 && (
                  <span className="text-down">
                    {t('regions.failures', { count: r.downChecks }, `${r.downChecks} selhání`)}
                  </span>
                )}
              </div>
            </div>
          );
        })
      )}

      {regions !== null && regions.length === 1 && (
        <p className="text-muted-foreground text-2xs leading-relaxed">
          {t(
            'regions.single_hint',
            'Kontroly běží z jednoho místa. Další přidá sonda Cloudflare Worker z repozitáře agentů — teprve pak má srovnání regionů smysl.'
          )}
        </p>
      )}
    </Panel>
  );
}
