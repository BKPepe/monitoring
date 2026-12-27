import { ErrorState } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';

/**
 * Speaks only when the dashboard's status summary did not load: the reason
 * the request gave, and a retry. Liveness is the dashboard's FreshnessPill,
 * computed from timestamps; the verdict strip that once stood here repeated
 * the KPI row and claimed liveness from a fixed string.
 *
 * The error is the one of the page's own request, asked every minute. A
 * request of the banner's own was asked once, and its failure stood above
 * live figures for as long as the page was open (R183).
 */
export function DataSourceBanner({ error, reload }: { error: Error | null; reload: () => void }) {
  const { t } = useLanguage();
  if (!error) return null;
  return (
    <ErrorState
      tone="warning"
      onRetry={reload}
      message={
        <>
          <p>{t('banner.load_failed', 'Stav infrastruktury se nepodařilo načíst')}</p>
          <p className="font-normal opacity-80">{error.message}</p>
        </>
      }
    />
  );
}
