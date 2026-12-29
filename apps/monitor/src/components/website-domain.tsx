import * as React from 'react';
import { CalendarClock } from 'lucide-react';
import { appApi } from '@/api/app-api';
import type { Domain, DomainsResponse } from '@/api/types';
import { useSession } from '@/api/use-session';
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';
import { cn } from '@/lib/utils';

type T = ReturnType<typeof useLanguage>['t'];

const errorText = (err: unknown) => (err instanceof Error ? err.message : String(err));

/**
 * The domains of the websites the account sees, read once for the whole page.
 * Two websites can share one, and a save answers with all of them.
 */
export function useDomains(enabled: boolean) {
  const [data, setData] = React.useState<DomainsResponse | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const load = React.useCallback(() => {
    if (!enabled) return;
    appApi
      .getDomains()
      .then((answer) => {
        // A 200 that is not the documented shape is a failure, not a list without domains.
        if (!Array.isArray(answer.domains)) throw new Error('invalid answer');
        setData(answer);
        setError(null);
      })
      .catch((err: unknown) => setError(errorText(err)));
  }, [enabled]);
  React.useEffect(load, [load]);
  return { data, setData, error, load };
}

export function DomainsFailed({ domains, size }: { domains: ReturnType<typeof useDomains>; size?: 'inline' }) {
  const { t } = useLanguage();
  const { error, load } = domains;
  if (!error) return null;
  return (
    <ErrorState
      tone="warning"
      size={size}
      message={t('domain.failed', { error }, `Konec registrace domén se nepodařilo načíst (${error}).`)}
      onRetry={load}
    />
  );
}

/** What is known about the end of a registration, in words. */
function domainText({ state, endsOn, daysLeft, registry }: Domain, lang: string, t: T): string {
  if (state === 'deleted') return t('domain.deleted', 'v registru je zrušená');
  if (state === 'gone') return t('domain.gone', 'zmizela z DNS, registrace je zrušená nebo pozastavená');
  if (state === 'unknown' && registry === null) return t('domain.asking', 'konec registrace se zjišťuje');
  const date =
    endsOn === null ? '' : new Date(`${endsOn}T00:00:00`).toLocaleDateString(lang === 'en' ? 'en-GB' : 'cs-CZ');
  const days = daysLeft ?? 0;
  if (state === 'expired') return t('domain.expired', { date }, `registrace skončila ${date}`);
  if (state === 'renewing')
    return t('domain.renewing', { date }, `registrace skončila ${date} a registr ji zatím sám prodloužil`);
  const known =
    endsOn === null
      ? t('domain.unknown', 'konec registrace není známý')
      : days < 0
        ? t('domain.ended', { date }, `registrace měla skončit ${date}`)
        : t('domain.ends', { date, days }, `registrace končí ${date}, zbývá dní: ${days}`);
  return state === 'off' ? `${known}, ${t('domain.unwatched', 'nehlídá se')}` : known;
}

/** Where the day comes from, and whether an administrator may type it in. */
function daySource({ state, registry, yearly }: Domain, t: T): { typed: boolean; text: string } {
  const typed = registry !== 'ok' && registry !== 'deleted';
  if (state === 'off')
    return { typed, text: t('domain.source_off', 'Dokud se doména nehlídá, monitoring se registru neptá.') };
  if (!typed)
    return {
      typed,
      text: t('domain.source_registry', 'Na konec registrace se monitoring jednou denně ptá registru domény.'),
    };
  if (registry === null)
    return { typed, text: t('domain.source_early', 'Registru domény se monitoring teprve zeptá.') };
  if (registry === 'renewing')
    return {
      typed,
      text: t(
        'domain.source_renewing',
        'Registr registraci po konci sám prodloužil a firma, přes kterou je doména koupená, to ještě může zrušit. Až bude prodloužení zaplacené, zadejte nové datum.'
      ),
    };
  if (state === 'gone')
    return {
      typed,
      text: t(
        'domain.source_gone',
        'Doména už nemá záznamy v DNS a její web neběží. Když ji zaregistrujete znovu, zadejte nové datum.'
      ),
    };
  if (yearly)
    return {
      typed,
      text: t(
        'domain.source_yearly',
        'Registr téhle koncovky datum nezveřejňuje, zadejte ho proto jednou. Najdete ho u firmy, přes kterou je doména koupená. Když doména po tom dni v registru zůstane, datum se samo posune o rok.'
      ),
    };
  return {
    typed,
    text: t('domain.source_silent', 'Registr domény datum neřekl. Najdete ho u firmy, přes kterou je doména koupená.'),
  };
}

function DomainDialog({
  domain,
  alertDays,
  onSaved,
  onClose,
}: {
  domain: Domain;
  alertDays: number;
  onSaved: (answer: DomainsResponse) => void;
  onClose: () => void;
}) {
  const { t } = useLanguage();
  const id = React.useId();
  const source = daySource(domain, t);
  const [endsOn, setEndsOn] = React.useState(domain.endsOn ?? '');
  const [watched, setWatched] = React.useState(domain.watched);
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      onSaved(await appApi.saveDomain({ name: domain.name, ...(source.typed ? { endsOn } : {}), watched }));
      onClose();
    } catch (err) {
      setError(errorText(err));
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent holdsInput>
        <form onSubmit={submit}>
          <DialogHeader className="border-b border-border">
            <DialogTitle className="pr-8 break-words">
              {t('domain.dialog_title', { name: domain.name }, `Doména ${domain.name}`)}
            </DialogTitle>
            <DialogDescription>
              {t('domain.dialog_intro', 'Bez prodloužené registrace přestane fungovat web i pošta.')}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-4 px-5 py-4 text-sm">
            {source.typed ? (
              <div className="space-y-1.5">
                <label htmlFor={`${id}-ends`} className="block font-medium">
                  {t('domain.ends_label', 'Registrace končí')}
                </label>
                <Input
                  id={`${id}-ends`}
                  type="date"
                  value={endsOn}
                  onChange={(e) => setEndsOn(e.target.value)}
                  aria-describedby={`${id}-source`}
                />
                <p id={`${id}-source`} className="text-muted-foreground text-xs">
                  {source.text}
                </p>
              </div>
            ) : (
              <p>{source.text}</p>
            )}
            <div>
              <label className="flex cursor-pointer items-center gap-2 max-sm:min-h-11">
                <input
                  type="checkbox"
                  checked={watched}
                  onChange={(e) => setWatched(e.target.checked)}
                  aria-describedby={`${id}-hint`}
                />
                {t('domain.watch', 'Upozornit před koncem registrace')}
              </label>
              <p id={`${id}-hint`} className="text-muted-foreground mt-1 text-xs">
                {alertDays > 0
                  ? t(
                      'domain.watch_hint',
                      { days: alertDays },
                      `Správci dostanou zprávu ${alertDays} dní předem a pak ještě několikrát, než registrace skončí.`
                    )
                  : t('domain.watch_off', 'Upozornění na konec domén jsou teď vypnutá v nastavení, je tam 0 dní.')}
              </p>
            </div>
            {error && <ErrorState size="inline" message={error} />}
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose}>
              {t('common.cancel', 'Zrušit')}
            </Button>
            <Button type="submit" variant="primary" disabled={busy}>
              {busy ? t('common.saving', 'Ukládám…') : t('common.save', 'Uložit změny')}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

const TONE: Partial<Record<Domain['state'], string>> = {
  ending: 'text-warning font-semibold',
  ended: 'text-warning font-semibold',
  expired: 'text-down font-semibold',
  deleted: 'text-down font-semibold',
  gone: 'text-down font-semibold',
};

/**
 * When the registration of a website's domain ends, with a button for an
 * administrator to change what the monitoring does about it. Nothing for a
 * website without a domain of its own (an IP address, a local name).
 */
export function WebsiteDomain({
  monitorId,
  domains,
  isAdmin,
}: {
  monitorId: number;
  domains: ReturnType<typeof useDomains>;
  isAdmin: boolean;
}) {
  const { t, lang } = useLanguage();
  const [editing, setEditing] = React.useState(false);
  const domain = domains.data?.domains.find((d) => d.monitorIds.includes(monitorId));
  if (!domains.data || !domain) return null;
  const { name, state, registry } = domain;
  return (
    <div className="flex items-center justify-between gap-3">
      <div className="min-w-0">
        <p className="micro-label flex items-center gap-1">
          <CalendarClock aria-hidden="true" className="size-3" /> {t('domain.label', 'Doména')}
        </p>
        <p className="mt-0.5 text-xs break-words">
          <span className="font-semibold">{name}</span>
          <span className={cn('block', TONE[state] ?? 'text-muted-foreground')}>{domainText(domain, lang, t)}</span>
        </p>
      </div>
      {isAdmin && (
        <Button
          type="button"
          size="sm"
          variant="outline"
          className="shrink-0"
          onClick={() => setEditing(true)}
          aria-label={t('domain.edit_label', { name }, `Konec registrace domény ${name}`)}
        >
          {state === 'unknown' && registry !== null ? t('domain.enter', 'Zadat datum') : t('domain.change', 'Nastavit')}
        </Button>
      )}
      {editing && (
        <DomainDialog
          domain={domain}
          alertDays={domains.data.alertDays}
          onSaved={domains.setData}
          onClose={() => setEditing(false)}
        />
      )}
    </div>
  );
}

/** The same on the page of one website, which reads the domains itself. */
export function DetailDomain({ monitorId }: { monitorId: number }) {
  const { session, isAdmin } = useSession();
  const domains = useDomains(Boolean(session?.authenticated));
  return (
    <div className="border-t border-border/40 pt-2 empty:hidden">
      <DomainsFailed domains={domains} size="inline" />
      <WebsiteDomain monitorId={monitorId} domains={domains} isAdmin={isAdmin} />
    </div>
  );
}
