import * as React from 'react';
import { SendHorizontal } from 'lucide-react';
import { Link, useLocation } from 'react-router';
import { appApi } from '@/api/app-api';
import type { OwnTelegram, TelegramAnswer, TelegramProblem } from '@/api/types';
import { useNow } from '@/components/charts/use-chart-theme';
import { Button } from '@/components/ui/button';
import { Panel } from '@/components/ui/panel';
import { Pill } from '@/components/ui/pill';
import { ErrorState, LoadingState } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';
import { everyWhileVisible } from '@/lib/every-while-visible';
import { stampText } from '@/lib/public-time';

/** How often an open profile asks whether Start was pressed. */
const ASK_MS = 3_000;

type T = ReturnType<typeof useLanguage>['t'];

/** Why the bot cannot be used, and whose job it is. */
function problemText(problem: Exclude<TelegramProblem, 'no_bot'>, t: T): string {
  if (problem === 'token') {
    return t('telegram.problem_token', 'Telegram token bota nezná. Správce ho musí v Nastavení opravit.');
  }
  if (problem === 'taken') {
    return t(
      'telegram.problem_taken',
      'Zprávy tohoto bota čte někdo jiný, takže by se tu o Startu nikdo nedozvěděl. Každá instalace monitoringu potřebuje vlastního bota.'
    );
  }
  return t('telegram.problem_no_answer', 'Telegram teď neodpovídá. Zkuste to za chvíli.');
}

/** What to do about a message Telegram refused, by its own words. */
function adviceFor(reason: string, t: T): { text: string; relink: boolean } {
  if (/blocked by the user/i.test(reason)) {
    return {
      text: t(
        'telegram.fix_blocked',
        'Bota máte v Telegramu zablokovaného. Odblokujte ho a pošlete si zkušební zprávu.'
      ),
      relink: false,
    };
  }
  if (/chat not found|initiate conversation/i.test(reason)) {
    return {
      text: t(
        'telegram.fix_relink',
        'Bot tenhle chat nezná, nejspíš ho správce vyměnil za jiného. Propojte chat znovu.'
      ),
      relink: true,
    };
  }
  if (/^(unauthorized|not found)$/i.test(reason)) return { text: problemText('token', t), relink: false };
  return { text: t('telegram.fix_test', 'Jestli to trvá, ukáže zkušební zpráva.'), relink: false };
}

/**
 * The account's own chat in Telegram: linking it, its switch and how the last
 * message to it ended.
 *
 * The app gets an address with a code that works once, and the person presses
 * Start in the chat it opens. The server learns about that only by reading what
 * people wrote to the bot, so the card asks it while the code waits. A phone
 * may throw the page away while Telegram is in front, so whether a code waits
 * comes from the server and not from this page.
 */
export function TelegramCard({
  telegram,
  isAdmin,
  onChange,
}: {
  telegram: OwnTelegram;
  isAdmin: boolean;
  onChange: (telegram: OwnTelegram) => void;
}) {
  const { t, lang } = useLanguage();
  const now = useNow();
  const { hash } = useLocation();
  const [link, setLink] = React.useState<{ url: string; qr: string | null } | null>(null);
  const [problem, setProblem] = React.useState<TelegramProblem | null>(null);
  const [note, setNote] = React.useState<'linked' | 'expired' | 'tested' | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [busy, setBusy] = React.useState(false);
  const opener = React.useRef<HTMLAnchorElement>(null);

  const { name, linkedAt, waitsUntil, last } = telegram;
  const waits = waitsUntil !== null;
  const at = (iso: string) => stampText(new Date(iso), now, lang);

  const take = React.useCallback(
    (answer: TelegramAnswer) => {
      setError(null);
      setProblem(answer.problem);
      onChange(answer.telegram);
    },
    [onChange]
  );

  React.useEffect(() => {
    if (!waits) return;
    let active = true;
    let asking = false;
    const ask = async () => {
      if (asking) return;
      asking = true;
      try {
        const answer = await appApi.checkTelegramLink();
        if (!active) return;
        take(answer);
        if (answer.telegram.waitsUntil !== null) return;
        setLink(null);
        setNote(answer.telegram.linkedAt === linkedAt ? 'expired' : 'linked');
      } catch (e) {
        if (active) setError(e instanceof Error ? e.message : String(e));
      } finally {
        asking = false;
      }
    };
    void ask();
    const stop = everyWhileVisible(() => void ask(), ASK_MS);
    return () => {
      active = false;
      stop();
    };
  }, [waits, linkedAt, take]);

  // The button that made the link is gone, so the keyboard goes on from the new one.
  const url = link?.url;
  React.useEffect(() => {
    if (url) opener.current?.focus();
  }, [url]);

  // Settings lead here once the token of a bot is saved.
  React.useEffect(() => {
    if (hash === '#telegram') document.getElementById('telegram')?.scrollIntoView?.({ block: 'center' });
  }, [hash]);

  const act = async (call: () => Promise<TelegramAnswer>, then?: (answer: TelegramAnswer) => Promise<void> | void) => {
    setBusy(true);
    setError(null);
    setNote(null);
    try {
      const answer = await call();
      take(answer);
      await then?.(answer);
    } catch (e) {
      setError(e instanceof Error ? e.message : String(e));
    } finally {
      setBusy(false);
    }
  };

  const start = () =>
    act(appApi.startTelegramLink, async (answer) => {
      if (answer.url === null) return;
      setLink({ url: answer.url, qr: null });
      try {
        // Loaded only now, few people ever need it. Without it the button still works.
        const { toDataURL } = await import('qrcode');
        setLink({ url: answer.url, qr: await toDataURL(answer.url, { width: 192, margin: 1 }) });
      } catch {
        // The same address stands behind the button.
      }
    });

  const advice = last !== null && last.result === 'failed' ? adviceFor(last.reason ?? '', t) : null;
  const toSettings = isAdmin && (
    <Link to="/settings#telegram" className="text-link font-medium hover:underline">
      {t('telegram.to_settings', 'Otevřít Nastavení')}
    </Link>
  );

  let chip: React.ReactNode;
  if (waits) {
    chip = (
      <Pill tone="info" dot pulse>
        {t('telegram.chip_waits', 'Čeká na Start')}
      </Pill>
    );
  } else if (name === null) {
    chip = <Pill>{t('telegram.chip_none', 'Nepropojeno')}</Pill>;
  } else if (!telegram.bot || (last !== null && last.result === 'failed')) {
    chip = (
      <Pill tone="down" dot>
        {t('telegram.chip_failing', 'Nedochází')}
      </Pill>
    );
  } else if (!telegram.notifications) {
    chip = <Pill>{t('common.off', 'Vypnuto')}</Pill>;
  } else {
    chip = (
      <Pill tone="up" dot>
        {t('telegram.chip_linked', 'Propojeno')}
      </Pill>
    );
  }

  return (
    <Panel id="telegram" icon={SendHorizontal} title="Telegram" chip={chip} bodyClassName="space-y-3">
      {error && <ErrorState size="inline" message={error} />}
      {problem !== null && problem !== 'no_bot' && (
        <ErrorState size="inline" tone={waits ? 'warning' : 'down'} message={problemText(problem, t)} />
      )}
      {note !== null && (
        <p role="status" className={note === 'expired' ? 'text-warning text-sm' : 'text-up text-sm'}>
          {note === 'linked'
            ? t('telegram.linked_now', 'Telegram je propojený. Monitory pro něj vyberete níž v odběrech.')
            : note === 'expired'
              ? t('telegram.expired', 'Start nikdo nestiskl včas. Zkuste to znovu.')
              : t('telegram.tested', 'Telegram zprávu převzal. Podívejte se do chatu.')}
        </p>
      )}

      {name === null && !waits && !telegram.bot && (
        <p className="text-muted-foreground text-xs">
          {isAdmin
            ? t(
                'telegram.no_bot_admin',
                'Nejdřív uložte v Nastavení token bota. Vlastní chat si pak tady propojí každý sám.'
              )
            : t('telegram.no_bot', 'Správce tu zatím nenastavil bota, od kterého by zprávy chodily.')}{' '}
          {toSettings}
        </p>
      )}

      {name === null && !waits && telegram.bot && (
        <div className="space-y-2">
          <p className="text-muted-foreground text-xs">
            {t(
              'telegram.intro',
              'Upozornění vám mohou chodit rovnou do chatu v Telegramu. Aplikace otevře bota a vy v něm stisknete Start.'
            )}
          </p>
          <Button size="sm" onClick={start} disabled={busy}>
            {t('telegram.link', 'Propojit Telegram')}
          </Button>
        </div>
      )}

      {name !== null && (
        <div className="space-y-3">
          <p className="text-sm">
            {t(
              'telegram.who',
              { name, at: linkedAt === null ? '—' : at(linkedAt) },
              `Chat patří: ${name}. Propojený od ${linkedAt === null ? '—' : at(linkedAt)}.`
            )}
          </p>
          {!telegram.bot && (
            <ErrorState
              size="inline"
              message={
                <>
                  {t('telegram.bot_gone', 'Bot v Nastavení není, takže sem teď nic nechodí.')} {toSettings}
                </>
              }
            />
          )}
          {last !== null && last.result === 'sent' && (
            <p className="text-muted-foreground text-xs">
              {t('telegram.last_sent', { at: at(last.at) }, `Poslední zprávu z ${at(last.at)} Telegram převzal.`)}
            </p>
          )}
          {last !== null && last.result === 'unknown' && (
            <ErrorState
              size="inline"
              tone="warning"
              message={t(
                'telegram.last_unknown',
                { at: at(last.at) },
                `Na poslední zprávu z ${at(last.at)} Telegram nestihl odpovědět, takže není jisté, jestli přišla.`
              )}
            />
          )}
          {last !== null && advice && (
            <div role="alert" className="space-y-1 text-xs">
              <p className="text-down font-semibold">
                {t('telegram.last_failed', { at: at(last.at) }, `Poslední zpráva z ${at(last.at)} neprošla.`)}
              </p>
              <p>{advice.text}</p>
              {last.reason && <p className="text-muted-foreground">Telegram: {last.reason}</p>}
            </div>
          )}
          {telegram.shared && (
            <p className="text-muted-foreground text-xs">
              {t(
                'telegram.shared',
                'Je to zároveň společný chat z Nastavení, takže sem chodí upozornění na všechny monitory. Nic nepřijde dvakrát. Vypínač a výběr monitorů začnou platit, až bude společný chat jiný.'
              )}
            </p>
          )}
          <label className="flex w-fit cursor-pointer items-center gap-2 text-xs max-sm:min-h-11">
            <input
              type="checkbox"
              checked={telegram.notifications}
              disabled={busy}
              onChange={(e) => {
                const enabled = e.target.checked;
                void act(() => appApi.setTelegramSwitch(enabled));
              }}
              className="border-border rounded"
            />
            {t('telegram.switch', 'Posílat mi zprávy do Telegramu')}
          </label>
          <div className="flex flex-wrap gap-2">
            {telegram.bot && (
              <Button
                size="sm"
                variant="outline"
                disabled={busy}
                onClick={() =>
                  act(appApi.testTelegram, (answer) => {
                    if (answer.telegram.last?.result === 'sent') setNote('tested');
                  })
                }
              >
                {t('telegram.test', 'Poslat zkušební zprávu')}
              </Button>
            )}
            {telegram.bot && advice?.relink && !waits && (
              <Button size="sm" onClick={start} disabled={busy}>
                {t('telegram.relink', 'Propojit znovu')}
              </Button>
            )}
            <Button size="sm" variant="ghost" disabled={busy} onClick={() => act(appApi.unlinkTelegram)}>
              {t('telegram.unlink', 'Odpojit')}
            </Button>
          </div>
        </div>
      )}

      {waitsUntil !== null && (
        <div className="bg-inset flex flex-wrap items-center gap-4 rounded-lg border border-border p-4">
          {link?.qr && (
            <img
              src={link.qr}
              alt={t('telegram.qr_alt', 'QR kód, který otevře bota v Telegramu')}
              className="hidden size-36 rounded-md bg-white p-1 sm:block"
            />
          )}
          <div className="min-w-0 flex-1 space-y-3">
            {link && (
              <Button size="sm" variant="primary" asChild>
                <a ref={opener} href={link.url} target="_blank" rel="noreferrer">
                  <SendHorizontal />
                  {t('telegram.open', 'Otevřít Telegram')}
                </a>
              </Button>
            )}
            {link?.qr && (
              <p className="text-muted-foreground hidden text-xs sm:block">
                {t('telegram.scan', 'Telegram máte jen v telefonu? Naskenujte jím kód a stiskněte Start.')}
              </p>
            )}
            <LoadingState
              size="inline"
              className="justify-start py-0 text-left"
              label={t(
                'telegram.waits',
                { at: at(waitsUntil) },
                `Čeká se na Start v Telegramu. Odkaz platí do ${at(waitsUntil)}.`
              )}
            />
            {!link && (
              <Button size="sm" variant="outline" onClick={start} disabled={busy}>
                {t('telegram.new_link', 'Vytvořit nový odkaz')}
              </Button>
            )}
          </div>
        </div>
      )}
    </Panel>
  );
}
