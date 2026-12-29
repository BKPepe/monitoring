import { Panel } from '@/components/ui/panel';
import { Pill } from '@/components/ui/pill';
import { IconTile } from '@/components/ui/icon-tile';
import { Button } from '@/components/ui/button';
import { PageHeader } from '@/components/layout/page-header';
import {
  Terminal,
  Copy,
  Check,
  ShieldCheck,
  Lock,
  Cpu,
  Server,
  Router,
  Globe,
  Container,
  AlertTriangle,
  RefreshCw,
  Lightbulb,
} from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { useSession } from '@/api/use-session';
import { useLanguage } from '@/context/language-context';
import { appApi } from '@/api/app-api';
import { Link, useSearchParams } from 'react-router';
import { useCopy } from '@/lib/use-copy';
import { cn } from '@/lib/utils';
import { EmptyState, ErrorState, LoadingState } from '@/components/ui/states';
import { AgentInstallSteps } from '@/components/agent-install-steps';
import { CPANEL_STATS_COMMAND, type AgentPlatform } from '@/lib/agent-install';
import { hasAgent, monitorAddress } from '@/lib/monitor-type';

type PlatformId = 'linux' | 'openwrt' | 'windows' | 'cpanel' | 'docker';
const PLATFORM_IDS: readonly PlatformId[] = ['linux', 'openwrt', 'windows', 'cpanel', 'docker'];

interface PlatformInstaller {
  id: PlatformId;
  name: string;
  badge: string;
  icon: any;
  desc: string;
  /** One block to paste - only for what is not an agent (cPanel stats). */
  command?: string;
  extraNote?: string;
  /** Agent platforms get the full install steps instead of one command. */
  steps?: AgentPlatform[];
}

export function ApiAgentsPage() {
  const { t } = useLanguage();
  const { session } = useSession();
  // ?platform= preselects a card: the dashboard's first-run "Připojit router"
  // lands on OpenWrt (site W1-5 conv-12). Anything unknown keeps the default.
  const [searchParams] = useSearchParams();
  const [selectedPlatform, setSelectedPlatform] = useState<PlatformId>(() => {
    const asked = searchParams.get('platform');
    return (PLATFORM_IDS as readonly string[]).includes(asked ?? '') ? (asked as PlatformId) : 'linux';
  });
  const { copy, copied, copyLabel } = useCopy();
  const [agents, setAgents] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadFailed, setLoadFailed] = useState(false);
  const load = useCallback(() => {
    setLoading(true);
    appApi
      .getMonitors()
      .then((rows) => {
        const list = Array.isArray(rows) ? rows : ((rows as any)?.monitors ?? []);
        setAgents(list.filter(hasAgent));
        setLoadFailed(false);
      })
      // Not an empty list: "no registered agents" would be a claim about the
      // fleet, made because one request failed.
      .catch(() => setLoadFailed(true))
      .finally(() => setLoading(false));
  }, []);
  useEffect(load, [load]);

  if (!session?.authenticated) {
    return (
      <Panel bodyClassName="grid place-items-center gap-4 py-12 text-center">
        <div className="space-y-1">
          <p className="font-semibold text-lg">{t('common.login_required', 'Přihlášení vyžadováno')}</p>
          <p className="text-muted-foreground text-sm max-w-md">
            {t(
              'api_agents.login_required_desc',
              'Správa API klíčů a instalačních skriptů je přístupná pouze přihlášeným administrátorům.'
            )}
          </p>
        </div>
        <Link
          to="/setup"
          className="inline-flex items-center gap-2 rounded-md bg-primary px-4 py-2 text-sm font-semibold text-primary-foreground shadow hover:bg-primary/90 transition-colors"
        >
          {t('settings.go_to_login', 'Přejít na přihlášení')}
        </Link>
      </Panel>
    );
  }

  const platforms: PlatformInstaller[] = [
    {
      id: 'linux',
      name: 'Linux / VPS Server',
      badge: 'Python 3 / Bash',
      icon: Server,
      desc: t(
        'api_agents.desc_linux',
        'Automatický sběr CPU, RAM, zátěže disku, běžících procesů a služeb pro Debian, Ubuntu, CentOS a RHEL.'
      ),
      steps: ['shell', 'python'],
    },
    {
      id: 'openwrt',
      name: 'OpenWrt Router',
      badge: 'Shell + ubus',
      icon: Router,
      desc: t(
        'api_agents.desc_openwrt',
        'Lehký shell agent přímo pro routery OpenWrt/LEDE. Využívá ubus, iwinfo, /proc a podporuje bezpečné vzdálené akce (potvrzovací pingy).'
      ),
      steps: ['openwrt'],
    },
    {
      id: 'windows',
      name: 'Windows Server',
      badge: 'PowerShell',
      icon: Terminal,
      desc: t(
        'api_agents.desc_windows',
        'PowerShell agent pro Windows Server 2016 / 2019 / 2022. Do Plánovače úloh ho zaregistruje příkaz z postupu níže, agent sám to nedělá.'
      ),
      steps: ['windows'],
    },
    {
      id: 'cpanel',
      name: 'cPanel / Web Hosting',
      badge: 'PHP Stats API',
      icon: Globe,
      desc: t(
        'api_agents.desc_cpanel',
        'Není to agent, ale skript v kořenové složce webu. Monitoring z něj při kontrole webu čte disk, paměť, procesy a databázi hostingu. Bez klíče neodpoví nikomu.'
      ),
      command: CPANEL_STATS_COMMAND,
      extraNote: t(
        'api_agents.note_cpanel',
        'Příkazy spusťte v kořenové složce webu, třeba v Terminálu cPanelu. Poslední vypíše klíč. Do nastavení monitoru toho webu, v části Nastavení webu a cPanelu, pak zadejte adresu skriptu a za ni ?key= a ten klíč.'
      ),
    },
    {
      id: 'docker',
      name: 'Docker Container',
      badge: 'Docker Run / Compose',
      icon: Container,
      desc: t(
        'api_agents.desc_docker',
        'Izolovaný Docker kontejner pro provoz v prostředí Docker / Kubernetes bez zásahu do hostitelského OS.'
      ),
      steps: ['docker'],
    },
  ];

  const currentPlatform = platforms.find((p) => p.id === selectedPlatform) ?? platforms[0];

  // The server is the source of truth: it compares the reported version with the
  // agent FILE's version (agentUpdateAvailable/agentLatestVersion). This used to
  // compare against a hardcoded "3.13.8" - the TeamSpeak SERVER's version, not
  // the agent's - with a string '<' on top.
  const hasOutdatedAgent = agents.some((a) => Boolean(a.agentUpdateAvailable));

  // "All current" only when every agent said its version: an agent that never
  // reported one is not known to be current (it may not run at all).
  const unreported = agents.filter((a) => !a.details?.agent_version).length;

  return (
    <div className="space-y-6">
      <PageHeader
        title={t('api_agents.title', 'API a agenti')}
        subtitle={t('api_agents.subtitle', 'Verze agentů, jejich klíče a postup instalace.')}
      />

      {/* Quick agent installation by platform */}
      <Panel
        icon={Terminal}
        title={t('api_agents.install_scripts_title', 'Instalační skripty agentů dle platformy')}
        hint={t(
          'api_agents.install_scripts_desc',
          'Vyberte váš cílový systém pro zobrazení správného příkazu a postupu instalace'
        )}
        bodyClassName="space-y-4"
      >
        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-2">
          {platforms.map((p) => {
            const Icon = p.icon;
            const isSelected = selectedPlatform === p.id;
            return (
              <button
                key={p.id}
                type="button"
                aria-pressed={isSelected}
                onClick={() => setSelectedPlatform(p.id)}
                className={cn(
                  'focus-visible:ring-ring flex flex-col items-start gap-2 rounded-lg border p-3 text-left transition-colors focus-visible:ring-2 focus-visible:outline-none',
                  isSelected
                    ? 'border-primary/40 bg-primary/12 text-foreground'
                    : 'bg-inset text-muted-foreground hover:text-foreground hover:border-border-strong border-border'
                )}
              >
                <IconTile icon={Icon} size="sm" tone={isSelected ? 'primary' : 'neutral'} />
                <p className="text-xs leading-tight font-semibold">{p.name}</p>
                <span className="text-muted-foreground figure text-2xs">{p.badge}</span>
              </button>
            );
          })}
        </div>

        {/* The container respects the theme; only the terminal block with the
            command stays dark (a dark background is convention there, not an accident). */}
        <div className="bg-inset space-y-3 rounded-lg border border-border p-4">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div className="flex items-center gap-2.5">
              <IconTile icon={currentPlatform.icon} />
              <h3 className="text-sm font-semibold">{currentPlatform.name}</h3>
              <Pill size="sm">{currentPlatform.badge}</Pill>
            </div>
            {currentPlatform.command && (
              <Button
                size="sm"
                variant="outline"
                onClick={() => void copy(currentPlatform.command ?? '', currentPlatform.id)}
              >
                {copied(currentPlatform.id) ? <Check aria-hidden="true" /> : <Copy aria-hidden="true" />}
                {copyLabel(t('api_agents.copy_cmd', 'Kopírovat příkaz'), currentPlatform.id)}
              </Button>
            )}
          </div>

          <p className="text-xs text-muted-foreground leading-relaxed">{currentPlatform.desc}</p>

          {currentPlatform.command && (
            <pre className="bg-card rounded-lg border border-border p-3 font-mono text-xs break-all whitespace-pre-wrap select-all">
              <code>{currentPlatform.command}</code>
            </pre>
          )}
          {currentPlatform.steps && <AgentInstallSteps key={currentPlatform.id} platforms={currentPlatform.steps} />}

          {currentPlatform.extraNote && (
            <p className="text-muted-foreground flex items-start gap-2 text-xs leading-relaxed">
              <Lightbulb aria-hidden="true" className="mt-0.5 size-3.5 shrink-0" />
              <span>
                <strong className="text-foreground">{t('api_agents.setup_note_label', 'Poznámka k nastavení:')}</strong>{' '}
                {currentPlatform.extraNote}
              </span>
            </p>
          )}
        </div>
      </Panel>

      {/* Agent version status and automatic updates */}
      <Panel
        icon={Cpu}
        title={t(
          'api_agents.version_status_title',
          { count: agents.length },
          `Stav verzí & Automatické aktualizace agentů (${agents.length})`
        )}
        hint={t(
          'api_agents.recommended_version_hint',
          'Doporučená verze se určuje podle skriptu agenta nasazeného na serveru.'
        )}
        chip={
          !loading && agents.length > 0 ? (
            <Pill tone={hasOutdatedAgent ? 'down' : unreported > 0 ? 'neutral' : 'up'} dot>
              {hasOutdatedAgent
                ? t('api_agents.status_outdated', 'Zjištěna neaktuální verze agenta')
                : unreported > 0
                  ? t(
                      'api_agents.status_unreported',
                      { n: unreported, total: agents.length },
                      `Verze nehlášena: ${unreported} z ${agents.length}`
                    )
                  : t('api_agents.status_all_ok', 'Všichni agenti aktuální')}
            </Pill>
          ) : undefined
        }
      >
        {/*
          There used to be a toggle here, "Send email warnings when an outdated
          agent version is detected", with a badge reading "email alerts on 📧".
          Nothing about it worked: it saved in a shape save_settings rejects with
          400 (the `settings` wrapper was missing), the response was swallowed by
          an empty .catch(), and no code sent an email about an outdated agent
          anyway. So the badge claimed the alerts were running, and the toggle
          jumped back on the next page load.

          The system does detect an outdated version. It says so with the badge
          above, in the findings and in the weekly digest, and nothing more
          should be promised here.
        */}

        <div className="space-y-3">
          {loading ? (
            <LoadingState size="inline" label={t('api_agents.loading', 'Načítám agenty…')} />
          ) : loadFailed ? (
            <ErrorState message={t('api_agents.load_failed', 'Seznam agentů se nepodařilo načíst.')} onRetry={load} />
          ) : agents.length === 0 ? (
            <EmptyState
              boxed
              size="inline"
              title={t('api_agents.no_agents', 'Žádní registrovaní agenti v databázi.')}
            />
          ) : (
            agents.map((a) => {
              // The agent's version - never details.version (that is the SERVICE's, e.g. TS3).
              const version = a.details?.agent_version ?? null;
              const latestVersion = a.agentLatestVersion ?? null;
              const isOutdated = Boolean(a.agentUpdateAvailable);
              const autoUpdateRaw = a.details?.auto_update;
              const autoUpdateKnown = autoUpdateRaw !== undefined && autoUpdateRaw !== null;
              const autoUpdateEnabled = autoUpdateRaw === 1 || autoUpdateRaw === '1' || autoUpdateRaw === true;
              const address = monitorAddress(a);

              return (
                <div
                  key={a.id}
                  className={cn(
                    'bg-inset space-y-2 rounded-lg border border-l-2 border-border p-3.5 text-xs',
                    isOutdated ? 'border-l-down' : 'border-l-transparent'
                  )}
                >
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex flex-wrap items-center gap-2">
                      <p className="text-sm font-semibold">{a.name}</p>
                      <Pill size="sm">{a.type}</Pill>
                      {/* Whether the AGENT reports (agentSilent), not the monitor's
                          state: a router whose WAN is down still reports through
                          its backup and was called "Neaktivní". Unknown when the
                          silence detection is off or it never reported. */}
                      <Pill
                        size="sm"
                        dot
                        tone={a.agentSilent === false ? 'up' : a.agentSilent === true ? 'down' : 'neutral'}
                      >
                        {a.agentSilent === false
                          ? t('infra.active_since', 'Aktivní')
                          : a.agentSilent === true
                            ? t('api_agents.inactive', 'Neaktivní')
                            : t('api_agents.activity_unknown', 'Aktivita neznámá')}
                      </Pill>
                    </div>

                    {/* The chips sit on the plain page ground, not on a tint of their own
                        colour: stacked on the card's tint they fell to about 4.1:1. */}
                    <div className="flex items-center gap-2 flex-wrap">
                      {version ? (
                        isOutdated ? (
                          <span className="figure text-down border-down/40 bg-card inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-2xs font-semibold">
                            {t(
                              'api_agents.version_outdated',
                              { version, latest: latestVersion ?? '' },
                              `v${version} (Neaktuální — Doporučeno v${latestVersion})`
                            )}
                          </span>
                        ) : latestVersion ? (
                          <span className="figure text-up border-up/40 bg-card inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-2xs font-semibold">
                            {t('api_agents.version_current', { version }, `v${version} (Aktuální verze)`)}
                          </span>
                        ) : (
                          // Nothing to compare with: the server sends the latest
                          // version to admins only, and only when it knows it.
                          <span className="figure text-muted-foreground bg-card inline-flex items-center gap-1 rounded-md border border-border px-2 py-0.5 text-2xs">
                            {`v${version}`}
                          </span>
                        )
                      ) : (
                        <span className="figure text-muted-foreground bg-card inline-flex items-center gap-1 rounded-md border border-border px-2 py-0.5 text-2xs">
                          {t('api_agents.version_unreported', 'Verze nehlášena')}
                        </span>
                      )}

                      {/* Whether the agent updates itself. Off is a choice, not a
                          fault: it takes the files from the server unsigned. */}
                      {autoUpdateEnabled ? (
                        <span className="figure text-up border-up/30 bg-card inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-2xs font-semibold">
                          <RefreshCw className="size-3" /> {t('api_agents.auto_update_on', 'Auto-updates: Zapnuto')}
                        </span>
                      ) : autoUpdateKnown ? (
                        <span className="figure text-muted-foreground bg-card inline-flex items-center gap-1 rounded-md border border-border px-2 py-0.5 text-2xs">
                          {t('api_agents.auto_update_off', 'Auto-updates: Vypnuto')}
                        </span>
                      ) : null}
                    </div>
                  </div>

                  <p className="text-muted-foreground figure text-2xs">
                    OS: <span className="text-foreground font-semibold">{a.os || '—'}</span>
                    {address && (
                      <>
                        {' '}
                        · {t('common.target', 'Cíl')}: <span className="text-foreground">{address}</span>
                      </>
                    )}
                  </p>

                  {isOutdated && (
                    <div className="p-2.5 rounded-lg bg-down/10 border border-down/40 text-down text-xs flex items-center gap-2">
                      <AlertTriangle className="size-4 text-down shrink-0" />
                      <span>
                        <strong>{t('api_agents.outdated_warning_title', 'Agent je neaktuální!')}</strong>{' '}
                        {t(
                          'api_agents.outdated_warning_desc',
                          { version, latest: latestVersion ?? '' },
                          `Běží verze v${version}, na serveru je připravená v${latestVersion}.`
                        )}{' '}
                        {a.agentUpdateFailed ? (
                          <>
                            {t('api_agents.outdated_failed', 'Agent se zkusil aktualizovat sám, ale nepovedlo se to.')}{' '}
                            <Link
                              to={`/infrastructure/${a.id}`}
                              className="font-semibold underline underline-offset-2 max-sm:flex max-sm:min-h-11 max-sm:w-fit max-sm:items-center"
                            >
                              {t('api_agents.outdated_failed_why', 'Důvod je na stránce zařízení')}
                            </Link>
                          </>
                        ) : autoUpdateEnabled ? (
                          t(
                            'api_agents.outdated_updates_itself',
                            'Agent se má aktualizovat sám. Když tu stará verze zůstane do druhého dne, stáhněte novou ručně.'
                          )
                        ) : (
                          t('api_agents.outdated_download', 'Novou verzi stáhněte ručně.')
                        )}
                      </span>
                    </div>
                  )}
                </div>
              );
            })
          )}
        </div>
      </Panel>

      {/* Security & Privacy */}
      <div className="grid gap-4 md:grid-cols-2">
        <Panel
          icon={Lock}
          title={t('api_agents.privacy_title', 'Soukromí a žádná telemetrie')}
          chip={<Pill tone="up">{t('api_agents.privacy_chip', 'Bez telemetrie')}</Pill>}
        >
          <p className="text-muted-foreground text-xs leading-relaxed">
            {t(
              'api_agents.privacy_desc',
              'Naměřená data se ukládají do databáze na vašem serveru, pod vaší kontrolou, a aplikace neposílá žádnou telemetrii. Ven jdou upozornění, která si nastavíte, a pár dotazů, třeba registru, kdy končí vaše doména. Celý seznam je v dokumentaci.'
            )}
          </p>
        </Panel>

        <Panel
          icon={ShieldCheck}
          title={t('api_agents.auth_title', 'Autentizace agentů a upozornění na verzi')}
          chip={<Pill tone="up">{t('api_agents.key_hmac_badge', 'Klíč + HMAC-SHA256')}</Pill>}
        >
          <p className="text-muted-foreground text-xs leading-relaxed">
            {t(
              'api_agents.auth_desc',
              'Každé hlášení agenta ověřuje jeho klíč a vzdálené akce se podepisují HMAC-SHA256. Zastaralou verzi agenta ukazuje tato stránka a týdenní souhrn. Incident, SMS ani samostatný e-mail kvůli ní nevznikne, stejně jako kvůli neúspěšné akci, kterou poslal správce. Když nepomůže restart, který monitoring spustil sám, správci zprávu dostanou.'
            )}
          </p>
        </Panel>
      </div>
    </div>
  );
}
