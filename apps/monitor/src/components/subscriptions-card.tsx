import * as React from 'react';
import { BellRing, Check, Save } from 'lucide-react';
import { Panel } from '@/components/ui/panel';
import { useUnsaved } from '@/components/layout/shell-context';
import { useLanguage } from '@/context/language-context';
import { LoadingState, ErrorState } from '@/components/ui/states';
import { tapArea } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { apiAnswer } from '@/api/app-api';

const CHANNELS = { email: 'E-mail', sms: 'SMS', whatsapp: 'WhatsApp', telegram: 'Telegram' } as const;
type Channel = keyof typeof CHANNELS;

interface SubEntry {
  id: number;
  name: string;
  email: number;
  sms: number;
  whatsapp: number;
  /** Sent only to an account with a chat of its own in Telegram. */
  telegram?: number;
}

type Shown = Pick<SubEntry, Channel>;

const shownOf = (list: SubEntry[]) =>
  new Map<number, Shown>(
    list.map(({ id, email, sms, whatsapp, telegram }) => [id, { email, sms, whatsapp, telegram }])
  );

/** The channels the server offers this account. */
const channelsOf = (list: SubEntry[]) =>
  (Object.keys(CHANNELS) as Channel[]).filter((channel) => list.some((s) => s[channel] !== undefined));

/**
 * Per-monitor notification subscriptions for the logged-in account.
 *
 * Lived on the admin settings page first, but it configures MY notifications,
 * not the system - so it moved to the profile page with the rest of the
 * user-level settings.
 *
 * `profileSwitches` stands for the profile's switches and, with `telegram` in
 * it, for a linked chat. A monitor without a stored choice follows the SMS and
 * WhatsApp ones and a chat brings a column, so when it changes the card loads
 * again. With boxes changed and not saved yet it says so instead and loads
 * again after its own save.
 */
export function SubscriptionsCard({ profileSwitches = '' }: { profileSwitches?: string }) {
  const { t } = useLanguage();
  const [subs, setSubs] = React.useState<SubEntry[] | null>(null);
  const [saved, setSaved] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  // The last reload after a profile change failed; cleared by one that succeeds.
  const [reloadFailed, setReloadFailed] = React.useState(false);
  // The first load failed: nothing is known, and "no monitors to subscribe
  // to" would be the very mix-up the server answers 500 to prevent.
  const [loadFailed, setLoadFailed] = React.useState(false);
  const [retries, setRetries] = React.useState(0);
  // What each box showed when the card loaded (or last saved). The save posts
  // it so the server stores only the boxes changed here: a profile or monitor
  // switch flipped while the card stays open must not be pinned for every
  // monitor with the value the card still shows.
  const [shown, setShown] = React.useState(new Map<number, Shown>());
  // The profile switches the boxes were last loaded under.
  const [loadedFor, setLoadedFor] = React.useState<string | null>(null);
  // A load the profile change left waiting (or that failed) runs after a save.
  const [saves, setSaves] = React.useState(0);
  const unsaved = (subs ?? []).some((s) => {
    const was = shown.get(s.id);
    return !was || channelsOf([s]).some((channel) => was[channel] !== s[channel]);
  });
  useUnsaved(unsaved);

  React.useEffect(() => {
    // Loaded under these switches already, or boxes changed here and not
    // saved yet, which a load would overwrite.
    if (loadedFor === profileSwitches || unsaved) return;
    let active = true;
    fetch('/status/api.php?action=get_subscriptions', { credentials: 'include' })
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
      .then((d) => {
        if (!active) return;
        const list: SubEntry[] = Array.isArray(d.subscriptions) ? d.subscriptions : [];
        setShown(shownOf(list));
        setSubs(list);
        setLoadedFor(profileSwitches);
        setReloadFailed(false);
        setLoadFailed(false);
      })
      .catch(() => {
        if (!active) return;
        if (loadedFor === null) setLoadFailed(true);
        else setReloadFailed(true);
      });
    return () => {
      active = false;
    };
  }, [loadedFor, profileSwitches, unsaved, saves, retries]);

  const toggle = (id: number, field: Channel) => {
    setSubs((prev) => (prev ?? []).map((s) => (s.id === id ? { ...s, [field]: s[field] ? 0 : 1 } : s)));
  };

  const save = async () => {
    setError(null);
    const posted = subs ?? [];
    try {
      const res = await fetch('/status/api.php?action=save_subscriptions', {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ subscriptions: posted.map((s) => ({ ...s, shown: shown.get(s.id) })) }),
      });
      await apiAnswer(res);
      // A box changed again after this save is a new change.
      setShown(shownOf(posted));
      setSaves((n) => n + 1);
      setSaved(true);
      setTimeout(() => setSaved(false), 3000);
    } catch (e) {
      // Silently swallowing the error would tell the user the subscriptions saved.
      setError(e instanceof Error ? e.message : t('settings.save_error', 'Uložení se nezdařilo.'));
    }
  };

  const channels = channelsOf(subs ?? []);
  // On a phone the name takes a line of its own, or four boxes leave it no room.
  const columns = channels.includes('telegram')
    ? 'grid-cols-[minmax(0,1fr)_60px_60px_70px_70px] max-sm:grid-cols-4'
    : 'grid-cols-[minmax(0,1fr)_60px_60px_70px] max-sm:grid-cols-3';

  return (
    <Panel
      icon={BellRing}
      title={t('settings.subs_title', 'Odběr notifikací pro můj účet')}
      hint={t('settings.subs_desc', 'Zvolte, o kterých monitorech a kudy vám mají chodit upozornění.')}
      bodyClassName="space-y-5"
    >
      {error && <ErrorState size="inline" message={error} />}
      {reloadFailed && (
        <ErrorState
          size="inline"
          message={t(
            'settings.subs_reload_error',
            'Odběry se po změně profilu nepodařilo znovu načíst. Zaškrtnutí mohou ukazovat stav před ní.'
          )}
        />
      )}
      {loadedFor !== null && loadedFor !== profileSwitches && unsaved && (
        <ErrorState
          size="inline"
          tone="warning"
          message={t(
            'settings.subs_profile_changed',
            'Profil se mezitím změnil. Zaškrtnutí mohou ukazovat stav před touto změnou. Po uložení odběrů se načtou znovu.'
          )}
        />
      )}

      {subs === null && loadFailed ? (
        <ErrorState
          message={t('settings.subs_load_error', 'Odběry se nepodařilo načíst.')}
          onRetry={() => {
            setLoadFailed(false);
            setRetries((n) => n + 1);
          }}
        />
      ) : subs === null ? (
        <LoadingState label={t('settings.subs_loading', 'Načítám odběry…')} size="inline" />
      ) : subs.length === 0 ? (
        <p className="text-muted-foreground text-xs">{t('settings.subs_none', 'Žádné monitory k odběru.')}</p>
      ) : (
        <div className="space-y-2">
          {/sms:0(?:\s|$)/.test(profileSwitches) && (
            <p className="text-muted-foreground text-xs">
              {t(
                'settings.subs_sms_off',
                'SMS máte v profilu vypnuté: nepřijde žádná, ať je tu u monitoru zaškrtnutá jakkoli.'
              )}
            </p>
          )}
          {/telegram:0(?:\s|$)/.test(profileSwitches) && (
            <p className="text-muted-foreground text-xs">
              {t(
                'settings.subs_telegram_off',
                'Telegram máte v profilu vypnutý: nic do něj nepřijde, ať je tu u monitoru zaškrtnutý jakkoli.'
              )}
            </p>
          )}
          <div
            className={cn('text-muted-foreground grid gap-2 px-2 text-3xs font-bold tracking-wider uppercase', columns)}
          >
            <span className="max-sm:hidden">{t('common.monitor', 'Monitor')}</span>
            {channels.map((channel) => (
              <span key={channel} className="text-center">
                {CHANNELS[channel]}
              </span>
            ))}
          </div>
          {subs.map((s) => (
            <div
              key={s.id}
              className={cn(
                'bg-secondary/30 grid items-center gap-2 rounded-lg border border-border/50 p-2 text-xs max-sm:gap-y-0 max-sm:pb-0',
                columns
              )}
            >
              <span className="truncate font-medium max-sm:col-span-full" title={s.name}>
                {s.name}
              </span>
              {channels.map((field) => (
                <label key={field} className="flex cursor-pointer items-center justify-center max-sm:min-h-11">
                  <input
                    type="checkbox"
                    checked={s[field] === 1}
                    onChange={() => toggle(s.id, field)}
                    aria-label={`${s.name}: ${CHANNELS[field]}`}
                    className="rounded border-border"
                  />
                </label>
              ))}
            </div>
          ))}
          <div className="flex justify-end pt-2">
            <button
              type="button"
              onClick={save}
              className={cn(
                'inline-flex items-center gap-1.5 rounded bg-primary text-primary-foreground hover:bg-primary/90 px-3 py-1.5 text-xs font-bold shadow-sm transition-colors',
                tapArea
              )}
            >
              {saved ? <Check className="size-3.5" /> : <Save className="size-3.5" />}
              {saved ? t('settings.saved', 'Uloženo!') : t('settings.subs_save', 'Uložit odběry')}
            </button>
          </div>
        </div>
      )}
    </Panel>
  );
}
