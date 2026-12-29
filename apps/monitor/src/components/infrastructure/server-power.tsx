import * as React from 'react';
import { Power } from 'lucide-react';
import { ApiError, appApi } from '@/api/app-api';
import type { ServerPower, ServerPowerStart } from '@/api/types';
import { isStarting, START_TAKES_MS, startingText, startText } from '@/components/infrastructure/hosting-link-section';
import { Button } from '@/components/ui/button';
import { ErrorState } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';
import { everyWhileVisible } from '@/lib/every-while-visible';
import { localeFor } from '@/lib/metric-format';
import { cn, formatRelative } from '@/lib/utils';

type T = ReturnType<typeof useLanguage>['t'];

/** While something is wrong with the server, or it is coming up, its state is read again this often. */
const POLL_MS = 30_000;
/** Of a server that is fine, this often: the button is for whoever sits over an open page when it goes off. */
const FINE_POLL_MS = 120_000;
/** A server is watched for an hour after a command (bk_hosting_run_device in hosting_panel.php). */
const WATCHED_MS = 3_600_000;

const isWithin = (start: ServerPowerStart | undefined, ms: number) =>
  start !== undefined && Date.now() - Date.parse(start.at) < ms;

/** What came of the last command, for as long as that is the news. */
function commandText({ state, starts }: ServerPower, t: T): { text: string; tone?: string } | null {
  // "On" is only the first half of coming up. "Off" after the command is not.
  if (isStarting(starts) && state !== 'offline' && state !== 'disabled') return { text: startingText(t) };
  if (starts[0]?.error && isWithin(starts[0], START_TAKES_MS)) {
    return { text: t('power.failed', 'Příkaz neprošel. Proč, to vidí správce.'), tone: 'text-down' };
  }
  return null;
}

/**
 * Whether the server is up again after the last command and only some of its
 * services are missing. The command went out because nothing was heard, so
 * whatever answers now has started since.
 */
const isBack = ({ next, starts: [last] }: ServerPower) =>
  next === 'answers' && isWithin(last, WATCHED_MS) && last.error === null;

/** What the panel said, in a word that says what to do about it. Null when it has said nothing yet. */
function panelText({ state, error }: ServerPower, t: T): { text: string; tone: string } | null {
  if (error !== null) {
    return {
      text: t('power.unavailable', 'Panel hostingu teď stav serveru neřekl. Proč, to vidí správce.'),
      tone: 'text-warning',
    };
  }
  switch (state) {
    case 'online':
      return {
        text: t('power.online', 'Podle panelu hostingu server běží, takže zapnutí nepomůže. Dejte vědět správci.'),
        tone: 'text-warning',
      };
    case 'offline':
      return { text: t('hosting.offline', 'Server je podle panelu vypnutý.'), tone: 'text-down' };
    case 'disabled':
      return {
        text: t('power.disabled', 'Server podle panelu hostingu zablokoval poskytovatel. Dejte vědět správci.'),
        tone: 'text-down',
      };
    default:
      return null;
  }
}

/** What a click would come to now, and when it changes. */
function nextText(power: ServerPower, t: T, lang: 'cs' | 'en'): string {
  const { next, nextAt } = power;
  const time = (options: Intl.DateTimeFormatOptions) =>
    nextAt === null
      ? '?'
      : new Date(nextAt).toLocaleString(localeFor(lang), { hour: 'numeric', minute: '2-digit', ...options });
  switch (next) {
    case 'start':
      return t(
        'power.start',
        'Ze serveru se nic neozývá. Než ho monitoring zapne, zeptá se panelu hostingu, jestli je opravdu vypnutý.'
      );
    case 'wait': {
      const at = time({});
      return t('power.wait', { time: at }, `Další příkaz půjde poslat v ${at}.`);
    }
    case 'gave_up': {
      const at = time({ day: 'numeric', month: 'numeric' });
      return t(
        'power.gave_up',
        { time: at },
        `Uživatelé můžou server zapnout nejvýš třikrát za 24 hodin. Další příkaz půjde poslat ${at}, správce to může udělat dřív.`
      );
    }
    case 'answers':
      return isBack(power)
        ? t('power.back', 'Server se po zapnutí ozval, některá služba na něm ale ještě neběží.')
        : t(
            'power.answers',
            'Ze serveru se před chvílí ještě něco ozvalo. Jestli se opravdu vypnul, bude tu do sedmi minut tlačítko.'
          );
    case 'maintenance':
      return t('power.maintenance', 'Správce má server v údržbě, zatím ho zapnout nejde.');
    default:
      return t(
        'power.fine',
        'Monitoring na serveru žádnou potíž nevidí. Kdyby se vypnul, zapnete ho tlačítkem, které se tu objeví.'
      );
  }
}

function sender(by: ServerPowerStart['by'], t: T): string {
  switch (by) {
    case 'you':
      return t('hosting.by_you', 'vy');
    case 'user':
      return t('hosting.by_another', 'jiný uživatel');
    case 'admin':
      return t('hosting.by_admin', 'správce');
    default:
      return t('hosting.by_cron', 'monitoring');
  }
}

/**
 * On the page of a device, for a user whom an administrator lets switch its
 * rented server on (ApiMonitor.canStartServer). The server decides whether a
 * command would go out now, from all the monitors of the device and not only
 * from the one on this page. There is no button that switches a server off.
 *
 * `onBack` is called when something on the server is heard again and when the
 * trouble is over, so that the page around it stops saying that it is down.
 */
export function ServerPowerBox({ assetId, onBack }: { assetId: number; onBack: () => void }) {
  const { t, lang } = useLanguage();
  const [power, setPower] = React.useState<ServerPower | null>(null);
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  /** The permission is gone, or never was. */
  const [refused, setRefused] = React.useState(false);

  const run = React.useCallback(async (call: () => ReturnType<typeof appApi.getServerPower>): Promise<void> => {
    try {
      setPower((await call()).link);
      setError(null);
    } catch (err) {
      if (err instanceof ApiError && err.status === 404) setRefused(true);
      else setError(err instanceof Error ? err.message : String(err));
    }
  }, []);
  const load = React.useCallback(() => run(() => appApi.getServerPower(assetId)), [run, assetId]);
  React.useEffect(() => void load(), [load]);

  const last = power?.starts[0];
  const recent = isWithin(last, WATCHED_MS);
  const next = power?.next;
  const changing = next !== 'fine' || (recent && !last?.error && !last?.backAt);
  const watched = !refused && next !== undefined && !busy;
  React.useEffect(
    () => (watched ? everyWhileVisible(() => void load(), changing ? POLL_MS : FINE_POLL_MS) : undefined),
    [watched, changing, load]
  );

  const before = React.useRef(next);
  React.useEffect(() => {
    const was = before.current;
    before.current = next;
    if (was !== undefined && was !== next && (next === 'fine' || next === 'answers')) onBack();
  }, [next, onBack]);

  const start = async () => {
    setBusy(true);
    await run(() =>
      appApi.switchServerOn(assetId).catch((err: unknown) => {
        // Refused, because something has changed since the button was drawn. The state says what.
        if (err instanceof ApiError && err.status === 409) return appApi.getServerPower(assetId);
        throw err;
      })
    );
    setBusy(false);
  };

  if (power === null) {
    return error && !refused ? <ErrorState message={error} onRetry={() => void load()} /> : null;
  }
  if (!refused && next === 'fine' && !recent && !error) {
    return (
      <p className="text-muted-foreground flex items-start gap-1.5 text-xs">
        <Power aria-hidden="true" className="mt-0.5 size-3.5 shrink-0" />
        {nextText(power, t, lang)}
      </p>
    );
  }
  const quiet = next === 'fine' || isBack(power);
  const news = quiet ? null : commandText(power, t);
  const said = quiet ? null : (news ?? panelText(power, t));
  return (
    <div className="space-y-2 rounded-xl border border-border bg-secondary/30 p-3 text-xs">
      <p className="flex items-center gap-1.5 text-sm font-semibold">
        <Power aria-hidden="true" className="text-muted-foreground size-4 shrink-0" />
        {t('power.title', 'Zapnutí serveru')}
      </p>
      {/* Without a time that runs, so a reader is told only when something changed. */}
      <div role="status" className="space-y-1">
        {refused ? (
          <p>{t('power.refused', 'Tenhle server už zapnout nemůžete. Povolení dává správce.')}</p>
        ) : busy ? (
          <p className="text-muted-foreground">{t('hosting.testing', 'Ptám se panelu…')}</p>
        ) : (
          <>
            {said && <p className={cn('font-semibold', said.tone)}>{said.text}</p>}
            {(!said || next !== 'start') && <p className="text-muted-foreground">{nextText(power, t, lang)}</p>}
          </>
        )}
      </div>
      {!refused && (
        <>
          {next === 'start' && (
            <Button type="button" size="sm" variant="primary" disabled={busy} onClick={() => void start()}>
              {t('hosting.start', 'Zapnout server')}
            </Button>
          )}
          {power.starts.length > 0 && (
            <div className="space-y-1">
              <p className="font-medium text-foreground">{t('hosting.starts', 'Poslední pokusy o zapnutí')}</p>
              <ul className="space-y-1">
                {power.starts.map((attempt) => (
                  <li key={attempt.at} className="text-2xs text-muted-foreground break-words">
                    {startText(attempt, sender(attempt.by, t), t, lang)}
                  </li>
                ))}
              </ul>
            </div>
          )}
          {said && !news && power.checkedAt && !busy && (
            <p className="text-2xs text-muted-foreground">
              {t(
                'power.checked',
                { time: formatRelative(power.checkedAt, lang) },
                `Panelu se monitoring ptal ${formatRelative(power.checkedAt, lang)}.`
              )}
            </p>
          )}
          {error && <ErrorState size="inline" message={error} />}
        </>
      )}
    </div>
  );
}
