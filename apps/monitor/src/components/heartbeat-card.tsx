import * as React from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { HeartPulse, Copy, Check, RefreshCw, AlertTriangle } from 'lucide-react';
import { useLanguage } from '@/context/language-context';
import { ErrorState, LoadingState } from '@/components/ui/states';
import { confirmed } from '@/lib/ask';
import { useCopy } from '@/lib/use-copy';

interface HeartbeatInfo {
  monitorId: number;
  name: string;
  token: string;
  url: string | null;
  intervalSecs: number | null;
  graceSecs: number | null;
  lastSignalAt: string | null;
  lastResult: string | null;
  lastMessage: string | null;
  state: string;
  stateReason: string | null;
  ageSecs: number | null;
}

/**
 * Heartbeat monitor setup.
 *
 * Shows the address the job should report to and a ready-made command to put
 * into cron. Without it the administrator would assemble the URL by hand from
 * the token, which is exactly the kind of step where a typo happens and the
 * monitor then silently reports an outage that never happened.
 */
export function HeartbeatCard({ monitorId, archived = false }: { monitorId: number; archived?: boolean }) {
  const { t } = useLanguage();
  const [info, setInfo] = React.useState<HeartbeatInfo | null>(null);
  /** The HTTP status of a refused request, 0 when no usable answer came. */
  const [failed, setFailed] = React.useState<number | null>(null);
  const [attempt, setAttempt] = React.useState(0);
  const { copy, copied, copyFailed, copyLabel } = useCopy();
  const [regenerating, setRegenerating] = React.useState(false);
  const [regenerateFailed, setRegenerateFailed] = React.useState(false);

  React.useEffect(() => {
    let active = true;
    let status = 0;
    setFailed(null);
    fetch(`/status/api.php?action=heartbeat_info&monitor_id=${monitorId}`, { credentials: 'include' })
      .then((r) => {
        if (!r.ok) status = r.status;
        return r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`));
      })
      .then((d) => active && setInfo(d))
      .catch(() => active && setFailed(status));
    return () => {
      active = false;
    };
  }, [monitorId, attempt]);

  const regenerate = () => {
    setRegenerating(true);
    setRegenerateFailed(false);
    fetch(`/status/api.php?action=heartbeat_info&monitor_id=${monitorId}&regenerate=1`, {
      method: 'POST',
      credentials: 'include',
    })
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`))))
      .then((d) => setInfo(d))
      // The address on screen still works then, so it stays.
      .catch(() => setRegenerateFailed(true))
      .finally(() => setRegenerating(false));
  };

  // An icon alone, so a failure is the one thing it says in words.
  const copyButton = (value: string, id: string) => {
    const label = copyLabel(t('common.copy', 'Kopírovat'), id);
    return (
      <Button variant="outline" size="sm" onClick={() => void copy(value, id)} aria-label={label} className="shrink-0">
        {copied(id) ? <Check className="size-3.5" /> : <Copy className="size-3.5" />}
        {copyFailed(id) && label}
      </Button>
    );
  };

  if (!info) {
    return (
      <div data-slot="well" className="bg-inset rounded-xl border border-border p-5">
        {failed === null ? (
          <LoadingState label={t('hb.loading', 'Načítám nastavení heartbeatu…')} />
        ) : failed === 401 || failed === 403 ? (
          <p className="text-muted-foreground text-xs">
            {t('hb.unavailable_desc', 'Adresu vidí jen přihlášený administrátor.')}
          </p>
        ) : (
          <ErrorState
            message={t('hb.unavailable_title', 'Nastavení heartbeatu se nepodařilo načíst.')}
            onRetry={() => setAttempt((n) => n + 1)}
          />
        )}
      </div>
    );
  }

  const minutes = (secs: number | null) => (secs != null ? Math.round(secs / 60) : null);
  const intervalMins = minutes(info.intervalSecs);
  const graceMins = minutes(info.graceSecs);

  const curl = info.url ? `curl -fsS -m 10 "${info.url}"` : null;

  const stateVariant = info.state === 'up' ? 'up' : info.state === 'down' ? 'down' : 'neutral';
  const stateLabel =
    info.state === 'up'
      ? t('hb.state_up', 'Hlásí se včas')
      : info.state === 'down'
        ? info.lastResult === 'fail'
          ? t('hb.reported_failure', 'Úloha ohlásila selhání')
          : t('hb.state_down', 'Neozvala se')
        : info.lastSignalAt
          ? t('hb.state_waiting', 'Čeká na další hlášení')
          : t('hb.state_unknown', 'Zatím bez signálu');

  return (
    <div data-slot="well" className="bg-inset rounded-xl border border-border space-y-4 p-5">
      <div className="flex flex-wrap items-center gap-3 border-b border-border pb-3">
        <HeartPulse className="text-muted-foreground size-5" aria-hidden="true" />
        <div className="min-w-0">
          <h3 className="text-sm font-semibold">{t('hb.title', 'Heartbeat')}</h3>
          <p className="text-muted-foreground text-xs">
            {intervalMins != null
              ? t(
                  'hb.subtitle',
                  { interval: intervalMins, grace: graceMins ?? 0 },
                  `Očekáváno každých ${intervalMins} min (tolerance ${graceMins ?? 0} min)`
                )
              : t('hb.subtitle_no_interval', 'Interval není nastavený')}
          </p>
        </div>
        {!archived && (
          <Badge variant={stateVariant} className="ml-auto">
            {stateLabel}
          </Badge>
        )}
      </div>

      {/* The state in plain words - "unknown" without an explanation looks like an
          error, yet the job has only not run yet, or it was to report while the
          monitoring itself was out of reach. */}
      {info.stateReason && !archived && <p className="text-muted-foreground text-xs">{info.stateReason}</p>}

      {info.lastResult === 'fail' && !archived && (
        <div className="border-down/40 bg-down/10 flex gap-2 rounded-lg border p-3">
          <AlertTriangle className="text-down mt-0.5 size-4 shrink-0" />
          <div className="text-xs">
            <p className="text-foreground font-semibold">{t('hb.reported_failure', 'Úloha ohlásila selhání')}</p>
            {info.lastMessage && <p className="text-muted-foreground mt-0.5">{info.lastMessage}</p>}
          </div>
        </div>
      )}

      {/* The signals of an archived one are refused, so there is no address to give out. */}
      {!archived && (
        <div>
          <p className="text-muted-foreground mb-1 text-xs font-medium">
            {t('hb.url_label', 'Adresa, na kterou se úloha hlásí')}
          </p>
          {info.url ? (
            <div className="flex items-center gap-2">
              <code className="bg-muted min-w-0 flex-1 overflow-x-auto rounded-md px-2 py-1.5 font-mono text-2xs whitespace-nowrap">
                {info.url}
              </code>
              {copyButton(info.url, 'url')}
            </div>
          ) : (
            <p className="text-muted-foreground text-sm">—</p>
          )}
        </div>
      )}

      {curl && !archived && (
        <div>
          <p className="text-muted-foreground mb-1 text-xs font-medium">
            {t('hb.cron_label', 'Na konec úlohy (cron, skript zálohy)')}
          </p>
          <div className="flex items-center gap-2">
            <code className="bg-muted min-w-0 flex-1 overflow-x-auto rounded-md px-2 py-1.5 font-mono text-2xs whitespace-nowrap">
              {curl}
            </code>
            {copyButton(curl, 'curl')}
          </div>
          <p className="text-muted-foreground mt-1.5 text-2xs">
            {t(
              'hb.fail_hint',
              'Když úloha selže, přidejte &status=fail&msg=popis - monitor pak spadne hned, ne až po vypršení intervalu.'
            )}
          </p>
        </div>
      )}

      {regenerateFailed && (
        <ErrorState
          size="inline"
          message={t('hb.regenerate_failed', 'Nový token se nepodařilo vytvořit. Platí dál adresa výše.')}
        />
      )}

      <div className="flex items-center justify-between border-t border-border pt-3">
        <p className="text-muted-foreground text-2xs">
          {info.lastSignalAt
            ? t('hb.last_signal', { at: info.lastSignalAt }, `Poslední signál: ${info.lastSignalAt}`)
            : t('hb.never', 'Zatím nepřišel žádný signál.')}
        </p>
        {!archived && (
          <Button
            variant="ghost"
            size="sm"
            disabled={regenerating}
            onClick={async () => {
              const sure = await confirmed({
                text: t(
                  'hb.regenerate_confirm',
                  'Vygenerovat nový token? Stará adresa přestane fungovat a je nutné ji přepsat všude, kde je zadaná.'
                ),
                action: t('hb.regenerate', 'Nový token'),
                danger: true,
              });
              if (sure) regenerate();
            }}
            className="gap-1.5"
          >
            <RefreshCw className="size-3.5" /> {t('hb.regenerate', 'Nový token')}
          </Button>
        )}
      </div>
    </div>
  );
}
