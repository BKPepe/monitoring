import * as React from 'react';
import { Loader2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { useLanguage } from '@/context/language-context';
import { CronJob } from './cron-job';
import { SetupNotice } from './setup-ui';

/** How often the step asks whether the first run has landed. */
const POLL_MS = 10_000;

/**
 * The last step (site W1-5): the exact cron job for this directory, then a
 * wait for its first completed run. Green only once collection_health has a
 * `lastRunAt` - an install that says "done" while nothing collects data is
 * the silent failure the whole product is built against.
 */
export function CronStep({ lang }: { lang: string }) {
  const { t } = useLanguage();
  const [lastRunAt, setLastRunAt] = React.useState<string | null>(null);
  const [healthError, setHealthError] = React.useState<string | null>(null);

  React.useEffect(() => {
    if (lastRunAt) return;
    let active = true;
    const poll = () =>
      fetch('/status/api.php?action=collection_health', { credentials: 'include' })
        .then(async (res) => {
          const data = await res.json().catch(() => null);
          if (!res.ok || !data) throw new Error(data?.message || `HTTP ${res.status}`);
          if (!active) return;
          setHealthError(null);
          // A run inside the age limit, not just any run: a database carried
          // over from an old install has a lastRunAt from long ago.
          if (typeof data.lastRunAt === 'string' && data.lastRunAt && data.stale === false)
            setLastRunAt(data.lastRunAt);
        })
        .catch((err: unknown) => {
          // Said, and asked again: a failed check is not "still waiting".
          if (active) setHealthError(err instanceof Error ? err.message : String(err));
        });
    void poll();
    const timer = window.setInterval(poll, POLL_MS);
    return () => {
      active = false;
      window.clearInterval(timer);
    };
  }, [lastRunAt]);

  const when = lastRunAt ? new Date(lastRunAt) : null;

  return (
    <div className="space-y-4">
      <p className="text-muted-foreground text-sm">
        {t(
          'install.cron_intro',
          'Monitoring měří jen tehdy, když ho cron spouští každou minutu. V administraci hostingu k tomu zadejte příkaz, nebo adresu, podle toho, co hosting umí.'
        )}
      </p>

      <CronJob />

      {lastRunAt && when ? (
        <SetupNotice tone="success">
          {t(
            'install.cron_ok',
            { time: when.toLocaleTimeString(lang === 'en' ? 'en-GB' : 'cs-CZ') },
            `Cron běží, první běh doběhl v ${when.toLocaleTimeString('cs-CZ')}.`
          )}
        </SetupNotice>
      ) : (
        <p role="status" className="text-muted-foreground flex items-center gap-2 text-sm">
          <Loader2 className="size-4 shrink-0 animate-spin" aria-hidden="true" />
          {t('install.cron_waiting', 'Čekám na první běh cronu…')}
        </p>
      )}
      {healthError && (
        <SetupNotice tone="warning">
          {t(
            'install.cron_health_failed',
            { error: healthError },
            `Stav cronu se nepodařilo zjistit (${healthError}). Zkouším to znovu.`
          )}
        </SetupNotice>
      )}

      <Button asChild variant={lastRunAt ? 'primary' : 'outline'} size="lg" className="w-full">
        <a href="/app/">
          {lastRunAt
            ? t('install.open_dashboard', 'Otevřít přehled')
            : t('install.skip_cron', 'Dokončím později, otevřít přehled')}
        </a>
      </Button>
      {!lastRunAt && (
        <p className="text-muted-foreground text-center text-xs">
          {t('install.cron_later', 'Příkaz i adresu najdete potom v Nastavení.')}
        </p>
      )}
    </div>
  );
}
