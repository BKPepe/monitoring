import * as React from 'react';
import { Power } from 'lucide-react';
import { ApiError, appApi } from '@/api/app-api';
import type { HostingLink, HostingLinkResponse, HostingStart } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { ErrorState, LoadingState } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';
import { confirmed } from '@/lib/ask';
import { cn, formatRelative } from '@/lib/utils';

type T = ReturnType<typeof useLanguage>['t'];
type Field = 'panel' | 'key' | 'hash';
type Busy = 'save' | 'test' | 'start' | 'auto' | 'people' | 'delete' | null;

/** What the panel said last, or why it said nothing, and the colour of it. */
function verdict(link: HostingLink, t: T): { text: string; tone: string } {
  if (link.checkedAt === null) {
    return { text: t('hosting.untested', 'Spojení zatím nikdo nevyzkoušel.'), tone: 'text-muted-foreground' };
  }
  const warning = 'text-warning';
  switch (link.state ?? link.error) {
    case 'online':
      return { text: t('hosting.online', 'Server je podle panelu zapnutý.'), tone: 'text-up' };
    case 'offline':
      return { text: t('hosting.offline', 'Server je podle panelu vypnutý.'), tone: 'text-down' };
    case 'disabled':
      return { text: t('hosting.disabled', 'Server podle panelu zablokoval poskytovatel.'), tone: 'text-down' };
    case 'unreachable':
      return {
        text: t(
          'hosting.unreachable',
          'K panelu se nejde připojit. Zkontrolujte adresu i port. Pokud vám panel v prohlížeči funguje, spojení nejspíš blokuje hosting, na kterém běží monitoring.'
        ),
        tone: warning,
      };
    case 'certificate':
      return {
        text: t(
          'hosting.certificate',
          'Certifikát panelu nepatří k téhle adrese nebo není důvěryhodný. Klíč se proto neodeslal.'
        ),
        tone: warning,
      };
    case 'http':
      return {
        text: t('hosting.http', 'Místo stavu serveru přišla chyba. Zkontrolujte adresu panelu i port.'),
        tone: warning,
      };
    case 'not_solusvm':
      return {
        text: t('hosting.not_solusvm', 'Na téhle adrese neodpovídá panel SolusVM. Zkontrolujte ji i s portem.'),
        tone: warning,
      };
    case 'refused':
      return {
        text: t(
          'hosting.refused',
          'Panel dotaz odmítl. Zkontrolujte klíč a hash a jestli je v panelu zapnutý přístup přes API.'
        ),
        tone: warning,
      };
    default:
      return {
        text: t('hosting.unexpected', 'Panel odpověděl něčím, čemu monitoring nerozumí.'),
        tone: warning,
      };
  }
}

/** Who sent a start command. Only an administrator gets the name of a user. */
function sender(start: HostingStart, t: T): string {
  if (start.by === 'user') return start.user ?? t('hosting.by_deleted', 'smazaný účet');
  return start.by === 'cron' ? t('hosting.by_cron', 'monitoring') : t('hosting.by_admin', 'správce');
}

/** One start command: when, who sent it, and what came of it. */
/** A server has this long to come up before another command may go out (BK_HOSTING_RETRY_SECS in hosting_panel.php). */
export const START_TAKES_MS = 15 * 60_000;

/** Whether the server should be coming up: the panel has just taken the last command and nothing was heard since. */
export function isStarting([last]: { at: string; error: string | null; backAt: string | null }[]): boolean {
  return (
    last !== undefined &&
    last.error === null &&
    last.backAt === null &&
    Date.now() - Date.parse(last.at) < START_TAKES_MS
  );
}

export function startingText(t: T): string {
  return t('hosting.starting', 'Panel příkaz přijal. Server by se měl ozvat během pár minut.');
}

export function startText(
  start: { at: string; error: string | null; detail?: string | null; backAt: string | null },
  who: string,
  t: T,
  lang: 'cs' | 'en'
): string {
  const minutes = (until: number) => Math.max(1, Math.round((until - Date.parse(start.at)) / 60000));
  let result: string;
  if (start.error !== null) {
    result = t('hosting.start_failed', 'příkaz neprošel') + (start.detail ? ` (${start.detail})` : '');
  } else if (start.backAt !== null) {
    const n = minutes(Date.parse(start.backAt));
    result = t('hosting.start_back', { n }, `server se ozval po ${n} min`);
  } else {
    result =
      minutes(Date.now()) < 60
        ? t('hosting.start_taken', 'panel příkaz přijal, server se zatím neozval')
        : t('hosting.start_silent', 'panel příkaz přijal, server se do hodiny neozval');
  }
  return `${formatRelative(start.at, lang)}, ${who}: ${result}`;
}

/**
 * A device's link and the calls that answer with it. `link` is undefined until
 * it is read and null for a device without one.
 */
function useHostingLink(assetId: number) {
  const [link, setLink] = React.useState<HostingLink | null | undefined>(undefined);
  const [wrong, setWrong] = React.useState<string[]>([]);
  const [busy, setBusy] = React.useState<Busy>(null);
  const [error, setError] = React.useState<string | null>(null);

  /** Shows the link a call answers with, or what went wrong. True when it went through. */
  const run = React.useCallback(async (call: () => Promise<HostingLinkResponse>): Promise<boolean> => {
    try {
      setLink((await call()).link);
      return true;
    } catch (err) {
      if (err instanceof ApiError && err.invalidKeys.length > 0) setWrong(err.invalidKeys);
      else setError(err instanceof Error ? err.message : String(err));
      return false;
    }
  }, []);
  const load = React.useCallback(() => run(() => appApi.getHostingLink(assetId)), [run, assetId]);
  React.useEffect(() => void load(), [load]);

  const forget = () => {
    setError(null);
    setWrong([]);
  };
  /** One of the buttons: busy until its call is answered. */
  const act = async (what: Busy, call: () => Promise<HostingLinkResponse>): Promise<boolean> => {
    forget();
    setBusy(what);
    const ok = await run(call);
    setBusy(null);
    return ok;
  };
  const reload = () => {
    forget();
    void load();
  };
  return { link, wrong, busy, error, act, forget, reload };
}

/**
 * What the panel says about the server, and what came of the last commands to
 * switch it on. An answer from before `since` (the start of an outage) says
 * nothing about now, so it is not shown.
 */
function PanelState({ link, busy, since = null }: { link: HostingLink; busy: Busy; since?: string | null }) {
  const { t, lang } = useLanguage();
  const said = verdict(link, t);
  const outdated = since !== null && link.checkedAt !== null && Date.parse(link.checkedAt) < Date.parse(since);
  // Nor does "off" from before the panel took the last command.
  const starting =
    isStarting(link.starts) && link.checkedAt !== null && Date.parse(link.checkedAt) <= Date.parse(link.starts[0].at);
  return (
    <>
      <div role="status" className="space-y-1">
        {busy === 'test' || busy === 'start' ? (
          <p className="text-muted-foreground">{t('hosting.testing', 'Ptám se panelu…')}</p>
        ) : outdated ? (
          <p className="text-muted-foreground">
            {t('hosting.not_asked', 'Od začátku výpadku se panelu nikdo neptal.')}
          </p>
        ) : starting ? (
          <p className="font-semibold">{startingText(t)}</p>
        ) : (
          <>
            <p className={cn('font-semibold', said.tone)}>{said.text}</p>
            {link.detail && (
              <p className="text-2xs text-muted-foreground break-words">
                {t('hosting.detail', { detail: link.detail }, `Podrobnosti: ${link.detail}`)}
              </p>
            )}
            {link.checkedAt && (
              <p className="text-2xs text-muted-foreground">
                {t(
                  'hosting.checked',
                  { time: formatRelative(link.checkedAt, lang) },
                  `Zjištěno ${formatRelative(link.checkedAt, lang)}.`
                )}
              </p>
            )}
          </>
        )}
      </div>
      {link.starts.length > 0 && (
        <div className="space-y-1">
          <p className="font-medium text-foreground">{t('hosting.starts', 'Poslední pokusy o zapnutí')}</p>
          <ul className="space-y-1">
            {link.starts.map((start) => (
              <li key={start.at} className="text-2xs text-muted-foreground break-words">
                {startText(start, sender(start, t), t, lang)}
              </li>
            ))}
          </ul>
        </div>
      )}
    </>
  );
}

/**
 * On the page of a device that is down: what its hosting says about the
 * server, and the button that switches it on. The panel is asked first and
 * gets no command when the server is on. Nothing for a device without a link.
 */
export function HostingPower({ assetId, since }: { assetId: number; since: string | null }) {
  const { t } = useLanguage();
  const { link, busy, error, act, reload } = useHostingLink(assetId);
  if (!link && !error) return null;
  return (
    <div className="space-y-2 rounded-xl border border-border bg-secondary/30 p-3 text-xs">
      <p className="flex items-center gap-1.5 text-sm font-semibold">
        <Power aria-hidden="true" className="text-muted-foreground size-4 shrink-0" />
        {t('hosting.title', 'Panel hostingu')}
      </p>
      {link && (
        <>
          <PanelState link={link} busy={busy} since={since} />
          <Button
            type="button"
            size="sm"
            variant="primary"
            disabled={busy !== null}
            onClick={() => void act('start', () => appApi.startHostedServer(assetId))}
          >
            {t('hosting.start', 'Zapnout server')}
          </Button>
        </>
      )}
      {error && <ErrorState size={link ? 'inline' : 'block'} message={error} onRetry={reload} />}
    </div>
  );
}

/**
 * The link from a device to the control panel of its hosting (SolusVM): set
 * up, tested and removed here, with the switch that lets cron start the
 * server and the list of users who may do it too. The key stays with the
 * monitoring's server.
 *
 * It stands inside the monitor's form without being a part of it. The link
 * belongs to the device and has buttons of its own, so Enter in one of its
 * fields saves the link, not the monitor.
 */
export function HostingLinkSection({ assetId }: { assetId: number }) {
  const { t } = useLanguage();
  const { link, wrong, busy, error, act, forget, reload } = useHostingLink(assetId);
  const [form, setForm] = React.useState<Record<Field, string> | null>(null);
  const id = React.useId();

  /** Opens the form, or closes it without saving (null). */
  const edit = (panel: string | null) => {
    forget();
    setForm(panel === null ? null : { panel, key: '', hash: '' });
  };
  const test = () => act('test', () => appApi.testHostingLink(assetId));
  const save = async () => {
    if (!form || busy) return;
    if (await act('save', () => appApi.saveHostingLink(assetId, form))) {
      setForm(null);
      await test();
    }
  };
  const remove = async () => {
    const text = t('hosting.remove_confirm', 'Odebrat propojení s panelem? Uložený klíč se smaže.');
    if (!(await confirmed({ text, action: t('hosting.remove', 'Odebrat'), danger: true }))) return;
    await act('delete', () => appApi.deleteHostingLink(assetId));
  };

  const field = (name: Field, label: string, wrongText: string, props: React.ComponentProps<typeof Input> = {}) => {
    const invalid = wrong.includes(name);
    return (
      <div>
        <label htmlFor={`${id}-${name}`} className="block text-xs font-medium text-muted-foreground mb-1">
          {label}
        </label>
        <Input
          id={`${id}-${name}`}
          value={form?.[name] ?? ''}
          onChange={(e) => setForm((prev) => prev && { ...prev, [name]: e.target.value })}
          onKeyDown={(e) => {
            if (e.key !== 'Enter') return;
            e.preventDefault();
            void save();
          }}
          aria-invalid={invalid}
          aria-describedby={invalid ? `${id}-${name}-wrong` : undefined}
          autoComplete="off"
          {...props}
        />
        {invalid && (
          <p id={`${id}-${name}-wrong`} role="alert" className="text-2xs text-down mt-1">
            {wrongText}
          </p>
        )}
      </div>
    );
  };
  // new-password keeps the browser from filling in a password saved for this
  // site, which the server would then send to the panel.
  const secret = { type: 'password', autoComplete: 'new-password' };
  const secretWrong = t('hosting.wrong_secret', 'Zadejte celou hodnotu z panelu, bez mezer.');
  // Allowed only for a link that has worked. Forbidding it is always possible.
  const autoReady = !!link && (link.autoStart || link.state !== null);

  return (
    <div className="space-y-3 p-4 rounded-xl bg-secondary/30 border border-border text-xs">
      <div className="space-y-1">
        <h4 className="text-foreground flex items-center gap-1.5 text-sm font-bold">
          <Power aria-hidden="true" className="text-muted-foreground size-4 shrink-0" />
          {t('hosting.title', 'Panel hostingu')}
        </h4>
        <p className="text-2xs text-muted-foreground">
          {t(
            'hosting.intro',
            'U pronajatého serveru se monitoring umí zeptat panelu poskytovatele, jestli je server zapnutý, a umí ho zapnout. Podporuje SolusVM. Propojení platí pro celé zařízení, ne jen pro tenhle monitor.'
          )}
        </p>
      </div>

      {link === undefined && !error && (
        <LoadingState size="inline" label={t('hosting.loading', 'Načítám propojení…')} />
      )}

      {link === null && !form && (
        <Button type="button" size="sm" variant="outline" disabled={busy !== null} onClick={() => edit('')}>
          {t('hosting.connect', 'Propojit s panelem')}
        </Button>
      )}

      {link && !form && (
        <>
          <p className="font-mono text-foreground break-all">{link.panel}</p>
          <PanelState link={link} busy={busy} />
          <div className="flex flex-wrap gap-2">
            {link.state === 'offline' && (
              <Button
                type="button"
                size="sm"
                variant="primary"
                disabled={busy !== null}
                onClick={() => void act('start', () => appApi.startHostedServer(assetId))}
              >
                {t('hosting.start', 'Zapnout server')}
              </Button>
            )}
            <Button type="button" size="sm" disabled={busy !== null} onClick={() => void test()}>
              {t('hosting.test', 'Vyzkoušet spojení')}
            </Button>
            <Button type="button" size="sm" variant="outline" disabled={busy !== null} onClick={() => edit(link.panel)}>
              {t('common.edit', 'Upravit')}
            </Button>
            <Button type="button" size="sm" variant="outline" disabled={busy !== null} onClick={() => void remove()}>
              {t('hosting.remove', 'Odebrat')}
            </Button>
          </div>
          <div className="space-y-1">
            <label className="flex cursor-pointer items-center gap-2 font-semibold text-foreground">
              <input
                type="checkbox"
                checked={link.autoStart}
                disabled={busy !== null || !autoReady}
                onChange={() => void act('auto', () => appApi.setHostingAutoStart(assetId, !link.autoStart))}
                aria-describedby={`${id}-auto`}
                className="rounded border-border"
              />
              {t('hosting.auto', 'Zapínat server automaticky')}
            </label>
            <p id={`${id}-auto`} className="text-2xs text-muted-foreground">
              {autoReady
                ? t(
                    'hosting.auto_hint',
                    'Když panel pět minut hlásí vypnutý server a nic se z něj neozývá, monitoring ho zapne a napíše vám. Zkusí to nejvýš třikrát za 24 hodin. Než server vypnete schválně, zapněte údržbu, jinak ho monitoring zase zapne.'
                  )
                : t('hosting.auto_untested', 'Půjde povolit, až projde zkouška spojení.')}
            </p>
          </div>
          {/* min-w-0: a fieldset is as wide as its longest word by default. */}
          <fieldset className="min-w-0 space-y-1" aria-describedby={`${id}-people`}>
            <legend className="mb-1 font-semibold text-foreground">
              {t('hosting.people', 'Kdo další smí server zapnout')}
            </legend>
            {link.people.map(({ id: userId, name, mayStart }) => (
              <label key={userId} className="flex cursor-pointer items-center gap-2 text-foreground max-sm:min-h-11">
                <input
                  type="checkbox"
                  checked={mayStart}
                  disabled={busy !== null || (!mayStart && link.state === null)}
                  onChange={() => void act('people', () => appApi.allowServerStart(assetId, userId, !mayStart))}
                  className="rounded border-border"
                />
                <span className="min-w-0 break-words">{name}</span>
              </label>
            ))}
            <p id={`${id}-people`} className="text-2xs text-muted-foreground">
              {link.people.length === 0
                ? t(
                    'hosting.people_none',
                    'Zatím nikdo, zařízení vidí jen správci. Přístup k monitoru dáte účtu na stránce Uživatelé.'
                  )
                : link.state === null
                  ? t('hosting.auto_untested', 'Půjde povolit, až projde zkouška spojení.')
                  : t(
                      'hosting.people_hint',
                      'Zaškrtnutý uživatel dostane na stránce zařízení tlačítko. Zapne jím server, ze kterého se nic neozývá a o kterém panel říká, že je vypnutý. Vypnout ho nemůže. Uživatelé mají dohromady tři pokusy za 24 hodin a o každém vám přijde zpráva.'
                    )}
            </p>
          </fieldset>
        </>
      )}

      {form && (
        <>
          {field(
            'panel',
            t('hosting.panel', 'Adresa panelu'),
            t('hosting.wrong_panel', 'Zadejte adresu, která začíná https://, bez jména a hesla.'),
            { placeholder: 'https://panel.example.com:5656', inputMode: 'url', className: 'font-mono' }
          )}
          <p className="text-2xs text-muted-foreground">
            {t(
              'hosting.panel_hint',
              'Ta, na které se do panelu přihlašujete. Zadejte jméno, ne IP adresu, jinak nebude sedět certifikát.'
            )}
          </p>
          <div className="grid gap-3 sm:grid-cols-2">
            {field('key', t('hosting.key', 'API klíč'), secretWrong, secret)}
            {field('hash', t('hosting.hash', 'API hash'), secretWrong, secret)}
          </div>
          <p className="text-2xs text-muted-foreground">
            {t(
              'hosting.key_hint',
              'Klíč i hash vytvoříte v panelu u svého serveru na záložce API. Dá se jimi server i vypnout nebo restartovat. To monitoring nikdy neudělá, jen se ptá na stav a server zapíná.'
            )}{' '}
            {link &&
              t(
                'hosting.keep_hint',
                'Prázdné pole nechá uloženou hodnotu. Když změníte adresu, zadejte klíč i hash znovu.'
              )}
          </p>
          <div className="flex flex-wrap gap-2">
            <Button type="button" size="sm" disabled={busy !== null} onClick={() => void save()}>
              {busy === 'save' ? t('common.saving', 'Ukládám…') : t('hosting.save', 'Uložit a vyzkoušet')}
            </Button>
            <Button type="button" size="sm" variant="outline" disabled={busy !== null} onClick={() => edit(null)}>
              {t('common.cancel', 'Zrušit')}
            </Button>
          </div>
        </>
      )}

      {error && <ErrorState size={link === undefined ? 'block' : 'inline'} message={error} onRetry={reload} />}
    </div>
  );
}
