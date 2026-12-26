import { useLanguage } from '@/context/language-context';
import { splitLocationLabel } from '@/lib/public-location';
import { formatPercent } from '@/lib/utils';
import { CountryFlag } from './country-flag';

/** One place the checks run from, as the public `regions` projection sends it. */
export interface ProbeRegion {
  location: string | null;
  /** ISO 3166-1 alpha-2 from the server; null = no country known, no flag. */
  country?: string | null;
  successRate: number | null;
}

/**
 * Where the checks come FROM - it answers "is the service down, or can one
 * vantage point just not see it". Each place gets its own flag drawn from the
 * server's country code (components/public/country-flag.tsx), the city, the
 * network in a quieter line and the share of its checks that succeeded. The
 * share is of the last 30 days, so it has no colour.
 */
export function ProbeLocations({ regions }: { regions: readonly ProbeRegion[] }) {
  const { t, lang } = useLanguage();
  return (
    <ul className="grid gap-x-8 sm:grid-cols-2 lg:grid-cols-3">
      {regions.map((r, i) => {
        const { name, network } = splitLocationLabel(r.location);
        return (
          <li key={r.location ?? `none-${i}`} className="flex min-w-0 items-center gap-3 border-b border-border py-2.5">
            {/* No country known: no flag, only the space one takes, so the
                  names still start in one column. */}
            {r.country ? <CountryFlag code={r.country} /> : <span aria-hidden="true" className="h-3.5 w-5 shrink-0" />}
            <span className="min-w-0 flex-1">
              <span className="block truncate text-sm font-medium" title={r.location ?? undefined}>
                {name ?? t('public.location_unknown', 'Místo neuvedeno')}
              </span>
              {network && <span className="text-muted-foreground block truncate text-2xs">{network}</span>}
            </span>
            {/* Through the floor-safe formatter: a place that lost one check
                  in 20 000 is 99,99 %, never 100 (HF-1). */}
            <span title={t('public.region_rate', 'Úspěšné kontroly za 30 dní')} className="figure shrink-0 text-sm">
              <span className="sr-only">{t('public.region_rate', 'Úspěšné kontroly za 30 dní')}: </span>
              {formatPercent(r.successRate, 2, lang)}
            </span>
          </li>
        );
      })}
    </ul>
  );
}
