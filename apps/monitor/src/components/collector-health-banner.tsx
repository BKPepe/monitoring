import { AlertOctagon } from 'lucide-react';
import { Link } from 'react-router';
import { useAdminProbe } from '@/api/use-admin-probe';
import { ProbeFailedNotice } from '@/components/probe-failed-notice';
import { AlertStrip } from '@/components/ui/alert-strip';
import { useLanguage } from '@/context/language-context';

interface Health {
  lastRunAt: string | null;
  ageSecs: number | null;
  maxAgeSecs: number;
  stale: boolean;
  lastDurationMs: number | null;
  monitorsChecked: number | null;
}

/**
 * Whether the thing that produces all the other numbers is still running.
 *
 * Every panel in this app renders what cron last wrote. When cron stops, the
 * pages keep showing the last known state and look calm - the one failure the
 * whole product must not present quietly. The server has exposed
 * collection_health (last run, its age, how long it took, how many monitors it
 * checked) for a long time and nothing in the app ever asked.
 *
 * Silent while collection is healthy: a banner that is always there is not
 * read when it matters. Not silent when its own check fails: that is no
 * proof cron died, but quiet it read exactly like a collector that runs, so
 * it says the check failed, in amber, like the other health banners.
 *
 * Only an administrator may ask for the details. Everybody else hears that the
 * collection stands (`stopped`, from the counts the shell polls), without them.
 */
function isHealth(data: unknown): data is Health {
  return typeof data === 'object' && data !== null && typeof (data as Health).stale === 'boolean';
}

export function CollectorHealthBanner({ isAdmin, stopped }: { isAdmin: boolean; stopped: boolean }) {
  const { t, lang } = useLanguage();
  const probe = useAdminProbe('/status/api.php?action=collection_health', isAdmin, isHealth, 60_000);

  if (!isAdmin) {
    return stopped ? (
      <AlertStrip
        tone="down"
        icon={<AlertOctagon />}
        title={t('collector.heading', 'Sběr dat neběží')}
        summary={t('collector.last_known', 'Stavy a hodnoty jsou jen poslední známé.')}
      />
    ) : null;
  }
  if (!probe) return null;
  if (probe.state === 'failed') {
    return (
      <ProbeFailedNotice
        title={t('collector.probe_failed', 'Kontrola sběru dat se nepovedla')}
        failure={probe.failure}
      />
    );
  }
  const health = probe.data;
  if (!health.stale) return null;

  const locale = lang === 'cs' ? 'cs-CZ' : 'en-GB';
  const minutes = health.ageSecs != null ? Math.round(health.ageSecs / 60) : null;
  const limit = Math.round(health.maxAgeSecs / 60);

  return (
    <AlertStrip
      tone="down"
      icon={<AlertOctagon />}
      title={t('collector.heading', 'Sběr dat neběží')}
      summary={
        minutes == null
          ? t('collector.never_short', 'Cron se nikdy nepřihlásil.')
          : t('collector.stale_short', { minutes }, `Poslední běh cronu před ${minutes} min.`)
      }
      action={
        <Link to="/settings#cron" className="text-link font-semibold hover:underline">
          {t('collector.to_cron', 'Příkaz pro cron')}
        </Link>
      }
    >
      <p>
        {minutes == null
          ? t('collector.never', 'Cron se nikdy nepřihlásil, takže žádná hodnota na téhle stránce není čerstvá.')
          : t(
              'collector.stale',
              { minutes, limit },
              `Poslední běh cronu byl před ${minutes} min, limit je ${limit} min. Čísla níž jsou z té doby, ne z teď.`
            )}
      </p>
      {health.lastRunAt && (
        <p className="text-muted-foreground font-mono text-2xs">
          {t('collector.last_run', 'Poslední běh')}: {new Date(health.lastRunAt).toLocaleString(locale)}
          {health.monitorsChecked != null
            ? ` · ${t('collector.checked', { n: health.monitorsChecked }, `zkontrolováno ${health.monitorsChecked} monitorů`)}`
            : ''}
        </p>
      )}
      <p className="text-muted-foreground text-2xs leading-relaxed">
        {minutes == null
          ? t(
              'collector.hint_never',
              'V plánovači hostingu nejspíš ještě není. Příkaz i adresu pro něj ukazuje Nastavení.'
            )
          : t(
              'collector.hint',
              'Nejčastější příčina: cron úloha na hostingu se přestala spouštět, nebo běh spadl na chybě. Zkontrolujte plánovač a log cronu.'
            )}
      </p>
    </AlertStrip>
  );
}
