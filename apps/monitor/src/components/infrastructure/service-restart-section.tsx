import * as React from 'react';
import { RotateCw } from 'lucide-react';
import { Link } from 'react-router';
import { appApi } from '@/api/app-api';
import type { RestartableService, ServiceRestart, ServiceRestarts } from '@/api/types';
import { Button } from '@/components/ui/button';
import { ErrorState, LoadingState } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';
import { confirmed } from '@/lib/ask';
import { cn, formatRelative } from '@/lib/utils';

type T = ReturnType<typeof useLanguage>['t'];

/** While a restart waits for the agent, the answer is asked for again this often. */
const POLL_MS = 30_000;
/** What the server's owner adds to agent.cfg. Without the middle line a reboot is allowed as well. */
const AGENT_CFG = 'REMOTE_ACTIONS_ENABLED="1"\nALLOWED_ACTIONS="restart_service"\nRESTART_SERVICES="teamspeak, nginx"';

const isUnderway = (restart: ServiceRestart) => restart.stage === 'waiting' || restart.stage === 'running';
/** An agent this quiet does not come for a restart (BK_RESTART_SILENT_SECS in service_restart.php). */
const isSilent = (seenAt: string | null) => seenAt === null || Date.now() - Date.parse(seenAt) > 660_000;

/** A service's state as the agent reported it, in words, and the colour of it. */
function stateText(state: RestartableService['state'], t: T): { text: string; tone: string } {
  switch (state) {
    case 'active':
      return { text: t('restart.active', 'běží'), tone: 'text-up' };
    case 'reloading':
      return { text: t('restart.reloading', 'běží, načítá si nastavení'), tone: 'text-up' };
    case 'activating':
      return { text: t('restart.activating', 'právě startuje'), tone: 'text-warning' };
    case 'deactivating':
      return { text: t('restart.deactivating', 'právě se zastavuje'), tone: 'text-warning' };
    case 'exited':
      // Started, but its process is gone, or runs where systemd does not see it.
      return { text: t('restart.exited', 'systemd u ní nevidí žádný běžící proces'), tone: 'text-warning' };
    case 'inactive':
      return { text: t('restart.inactive', 'neběží'), tone: 'text-down' };
    case 'failed':
      return { text: t('restart.crashed', 'spadla'), tone: 'text-down' };
    case 'masked':
      return { text: t('restart.masked', 'je na serveru zakázaná, nejde spustit'), tone: 'text-warning' };
    case 'missing':
      return { text: t('restart.missing', 'server takovou službu nemá'), tone: 'text-warning' };
    default:
      return { text: t('restart.unknown', 'stav nejde zjistit'), tone: 'text-muted-foreground' };
  }
}

/** How far a restart got. */
function stageText(stage: ServiceRestart['stage'], t: T): string {
  switch (stage) {
    case 'waiting':
      return t('restart.waiting', 'čeká na další hlášení agenta, obvykle do pěti minut');
    case 'running':
      return t('restart.running', 'agent ji právě restartuje');
    case 'done':
      return t('restart.done', 'restart proběhl');
    case 'failed':
      return t('restart.failed', 'restart se nepovedl');
    default:
      return t('restart.silent', 'agent na pokyn neodpověděl');
  }
}

/** The services of a monitor's server and the calls that answer with them. */
function useServiceRestarts(monitorId: number) {
  const { t } = useLanguage();
  const [data, setData] = React.useState<ServiceRestarts | null>(null);
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  const run = React.useCallback(
    (call: () => Promise<ServiceRestarts>): Promise<void> =>
      call().then(
        (answer) => {
          setData(answer);
          setError(null);
        },
        (err: unknown) => setError(err instanceof Error ? err.message : String(err))
      ),
    []
  );
  const load = React.useCallback(() => run(() => appApi.getServiceRestarts(monitorId)), [run, monitorId]);
  React.useEffect(() => void load(), [load]);
  const underway = data?.restarts.some(isUnderway) ?? false;
  React.useEffect(() => {
    if (!underway) return;
    const timer = window.setInterval(() => void load(), POLL_MS);
    return () => window.clearInterval(timer);
  }, [underway, load]);

  /** One of the controls: busy until its call is answered. */
  const act = async (call: () => Promise<ServiceRestarts>) => {
    setBusy(true);
    await run(call);
    setBusy(false);
  };
  const restart = async (service: string) => {
    const text = t(
      'restart.confirm',
      { service },
      `Restartovat službu ${service}? Kdo ji zrovna používá, toho to odpojí.`
    );
    if (await confirmed({ text, action: t('restart.button', 'Restartovat'), danger: true })) {
      await act(() => appApi.restartService(monitorId, service));
    }
  };
  return { data, busy, error, act, restart, load };
}

/** The services with their states, a button at each that can be started, and what came of the last restarts. */
function ServiceList({
  data,
  busy,
  restart,
}: {
  data: ServiceRestarts;
  busy: boolean;
  restart: (service: string) => Promise<void>;
}) {
  const { t, lang } = useLanguage();
  const seenAt = data.agent?.seenAt ?? null;
  const silent = isSilent(seenAt);
  const time = seenAt === null ? '?' : formatRelative(seenAt, lang);
  const newest: ServiceRestart | undefined = data.restarts[0];
  return (
    <>
      {/* On a phone the gap keeps the invisible 44px tap areas apart. */}
      <ul className="space-y-3 sm:space-y-2">
        {data.services.map(({ name, state }) => {
          const { text, tone } = stateText(state, t);
          return (
            <li key={name} className="flex items-center justify-between gap-2">
              <span className="min-w-0 break-words">
                <span className="font-mono text-foreground">{name}</span>{' '}
                {/* The last word of an agent that is silent is no longer true for sure. */}
                <span className={cn('font-semibold', silent ? 'text-muted-foreground' : tone)}>{text}</span>
              </span>
              {state !== 'masked' && state !== 'missing' && (
                <Button
                  type="button"
                  size="sm"
                  variant="outline"
                  disabled={busy || silent || data.restarts.some((r) => r.service === name && isUnderway(r))}
                  onClick={() => void restart(name)}
                  aria-label={t('restart.button_label', { service: name }, `Restartovat službu ${name}`)}
                >
                  {t('restart.button', 'Restartovat')}
                </Button>
              )}
            </li>
          );
        })}
      </ul>
      <p className="text-2xs text-muted-foreground">
        {silent
          ? t(
              'restart.agent_silent',
              { time },
              `Agent se naposledy ozval ${time}. Dokud se neozve znovu, restart se k němu nedostane.`
            )
          : t('restart.seen', { time }, `Podle hlášení agenta ${time}.`)}
      </p>
      {/* Without the times, so a reader is told only when something changed. */}
      <p role="status" className="sr-only">
        {newest && `${newest.service}: ${stageText(newest.stage, t)}`}
      </p>
      {newest && (
        <div className="space-y-1">
          <p className="font-medium text-foreground">{t('restart.last', 'Poslední restarty')}</p>
          <ul className="space-y-1">
            {data.restarts.map((r) => (
              <li key={`${r.service} ${r.at}`} className="text-2xs text-muted-foreground break-words">
                {r.service}, {formatRelative(r.at, lang)},{' '}
                {r.automatic ? t('restart.by_itself', 'monitoring') : t('restart.by_admin', 'správce')}:{' '}
                {stageText(r.stage, t)}
                {r.message && <span className="block">{r.message}</span>}
              </li>
            ))}
          </ul>
        </div>
      )}
    </>
  );
}

/**
 * On the page of a monitor that is down: the services its server lets be
 * restarted. When it offers none, the way to where that is allowed.
 */
export function DownServices({ monitorId, serverId }: { monitorId: number; serverId: number | null }) {
  const { t } = useLanguage();
  const { data, busy, error, restart, load } = useServiceRestarts(monitorId);
  if (!error && !data?.services.length) {
    // Only where a restart is what helps, and not before the server has answered.
    if (serverId === null || data === null) return null;
    return (
      <p className="text-muted-foreground text-xs">
        {t('restart.not_allowed', 'Na linuxovém serveru ji umí restartovat i monitoring, když mu to server povolí.')}{' '}
        <Link
          to={`/infrastructure?edit=${serverId}&tab=advanced`}
          className="text-link font-medium hover:underline max-sm:flex max-sm:min-h-11 max-sm:w-fit max-sm:items-center"
        >
          {t('restart.how_to_allow', 'Jak to povolit')}
        </Link>
      </p>
    );
  }
  return (
    <div className="space-y-2 rounded-xl border border-border bg-secondary/30 p-3 text-xs">
      <p className="flex items-center gap-1.5 text-sm font-semibold">
        <RotateCw aria-hidden="true" className="text-muted-foreground size-4 shrink-0" />
        {t('restart.title', 'Restart služeb')}
      </p>
      {data && <ServiceList data={data} busy={busy} restart={restart} />}
      {error && <ErrorState size={data ? 'inline' : 'block'} message={error} onRetry={() => void load()} />}
    </div>
  );
}

/**
 * The services a monitor's server lets be restarted: how to allow them, a
 * restart of each, and the one that is restarted by itself when this monitor
 * is down. The list is in the server's own agent.cfg and cannot be changed
 * from here.
 *
 * A monitor without an agent of its own shows it only when the agent of its
 * device offers something.
 */
export function ServiceRestartSection({
  monitorId,
  type,
  hasAgent,
}: {
  monitorId: number;
  type: string;
  hasAgent: boolean;
}) {
  const { t } = useLanguage();
  const { data, busy, error, act, restart, load } = useServiceRestarts(monitorId);
  const id = React.useId();
  const names = data?.services.map((service) => service.name) ?? [];
  const rule = data?.rule ?? null;
  const gone = rule !== null && !names.includes(rule);
  const settable = names.length > 0 || rule !== null;
  if (!hasAgent && !error && !settable) return null;

  return (
    <div className="space-y-3 p-4 rounded-xl bg-secondary/30 border border-border text-xs">
      <div className="space-y-1">
        <h4 className="text-foreground flex items-center gap-1.5 text-sm font-bold">
          <RotateCw aria-hidden="true" className="text-muted-foreground size-4 shrink-0" />
          {t('restart.title', 'Restart služeb')}
        </h4>
        <p className="text-2xs text-muted-foreground">
          {t('restart.intro', 'Na linuxovém serveru umí monitoring restartovat služby, které mu server sám povolí.')}
        </p>
      </div>

      {!data && !error && <LoadingState size="inline" label={t('restart.loading', 'Načítám služby…')} />}

      {data && names.length === 0 && (
        <div className="space-y-2">
          <p className="text-muted-foreground">
            {t(
              'restart.setup',
              'Tenhle zatím žádnou nepovolil. Do souboru agent.cfg přidejte tyto tři řádky a na posledním vyjmenujte služby. S dalším hlášením agenta se tu objeví. Agent musí být agent.sh nebo agent.py v aktuální verzi.'
            )}
          </p>
          <pre className="overflow-x-auto rounded-md border border-border bg-background p-2 font-mono text-2xs text-foreground">
            {AGENT_CFG}
          </pre>
        </div>
      )}

      {data && names.length > 0 && <ServiceList data={data} busy={busy} restart={restart} />}

      {data && settable && (
        <div className="space-y-1">
          <label htmlFor={`${id}-rule`} className="block font-semibold text-foreground">
            {t('restart.rule', 'Když je tenhle monitor dole, restartovat')}
          </label>
          <select
            id={`${id}-rule`}
            value={rule ?? ''}
            disabled={busy}
            onChange={(e) => {
              const service = e.target.value;
              void act(() => appApi.setServiceRestartRule(monitorId, service));
            }}
            aria-describedby={`${id}-hint`}
            className="w-full rounded-md bg-background border border-border px-3 py-2 text-xs cursor-pointer max-sm:min-h-11 max-sm:text-base"
          >
            <option value="">{t('restart.rule_none', 'nic')}</option>
            {gone && (
              <option value={rule}>
                {t('restart.rule_gone', { service: rule }, `${rule} (server ji teď nenabízí)`)}
              </option>
            )}
            {names.map((name) => (
              <option key={name} value={name}>
                {name}
              </option>
            ))}
          </select>
          <p id={`${id}-hint`} className="text-2xs text-muted-foreground">
            {t(
              'restart.rule_hint',
              'Až bude monitor dvě minuty dole a agent ohlásí, že služba neběží, monitoring ji restartuje a napíše vám, jak to dopadlo. Zkusí to nejvýš třikrát za 24 hodin. Službu, která běží, nerestartuje. Než ji zastavíte schválně, zapněte údržbu.'
            )}{' '}
            {type === 'vps' &&
              t(
                'restart.rule_vps',
                'Tenhle monitor hlídá celý server. Kvůli jedné službě spadne, jen když máte její proces ve Sledovaných procesech.'
              )}
          </p>
        </div>
      )}

      {error && <ErrorState size={data ? 'inline' : 'block'} message={error} onRetry={() => void load()} />}
    </div>
  );
}
