import * as React from 'react';
import { Link } from 'react-router';
import { Download, ExternalLink, Package } from 'lucide-react';
import type { UpdateStatus } from '@/api/types';
import { useUpdateStatus } from '@/api/use-update-status';
import { Button } from '@/components/ui/button';
import { Panel } from '@/components/ui/panel';
import { useLanguage } from '@/context/language-context';
import { localeFor } from '@/lib/metric-format';
import { UPGRADE_STEPS } from '@/lib/upgrade-steps';
import { cn } from '@/lib/utils';
import { releaseUrls } from '@/lib/version';

/**
 * The line under the server card: a newer release is out. It leads to
 * Settings, where it says how to install it. Nothing is wrong, so it is grey
 * like the menu above and has no part in the alerts.
 */
export function UpdateLink({ newer, collapsed = false }: { newer: string | null; collapsed?: boolean }) {
  const { t } = useLanguage();
  if (newer === null) return null;
  const label = t('update.out', { version: newer }, `Vyšla verze ${newer}`);
  return (
    <Link
      to="/settings#update"
      title={collapsed ? label : undefined}
      aria-label={collapsed ? label : undefined}
      className={cn(
        'text-muted-foreground hover:bg-sidebar-accent hover:text-foreground focus-visible:ring-ring flex min-h-10 items-center gap-2.5 rounded-lg px-3 text-xs transition-colors focus-visible:ring-2 focus-visible:outline-none max-lg:min-h-11',
        collapsed && 'justify-center px-0'
      )}
    >
      <Package aria-hidden="true" className="size-4 shrink-0" />
      {!collapsed && <span className="min-w-0">{label}</span>}
    </Link>
  );
}

/**
 * Settings: which release runs, whether a newer one is out and how to install
 * it, and what came of the last question to GitHub. `children` is the switch,
 * which means something only for a copy installed from a released ZIP.
 *
 * `reveal` brings the panel into view, for the link from the side panel: it
 * stands at the end of a long tab. The page holds it, because a save or a
 * change of the tab makes this panel anew and must not jump here again.
 */
export function UpdatePanel({
  reveal,
  setReveal,
  children,
}: {
  reveal: boolean;
  setReveal: (reveal: boolean) => void;
  children: React.ReactNode;
}) {
  const { t } = useLanguage();
  const probe = useUpdateStatus(true);
  const status = probe?.state === 'ok' ? probe.data : null;

  const loading = probe === null;
  React.useEffect(() => {
    if (!reveal) return;
    document.getElementById('update')?.scrollIntoView?.({ block: 'center' });
    // Once more with the answer, the panel grows with it.
    if (!loading) setReveal(false);
  }, [reveal, setReveal, loading]);

  return (
    <Panel id="update" icon={Package} title={t('update.title', 'Verze monitoringu')} bodyClassName="space-y-4 text-sm">
      {loading && <p className="text-muted-foreground">{t('footer.api_checking', 'Zjišťuji…')}</p>}
      {probe?.state === 'failed' && <p>{t('update.failed', 'Verzi serveru se nepodařilo načíst.')}</p>}
      {status && status.running === null && (
        <p>
          {t('update.source', 'Na serveru běží kopie nahraná ze zdrojového kódu, na nová vydání se neptá.')}
          {status.build && <span className="text-muted-foreground figure"> {status.build}</span>}
        </p>
      )}
      {status && status.running !== null && (
        <>
          <Release status={status} running={status.running} />
          {children}
        </>
      )}
    </Panel>
  );
}

function Release({ status, running }: { status: UpdateStatus; running: string }) {
  const { t, lang } = useLanguage();
  const { watched, newer, askedAt, answeredAt, problem } = status;
  const when = (iso: string | null) =>
    iso === null ? '—' : new Date(iso).toLocaleString(localeFor(lang), { dateStyle: 'medium', timeStyle: 'short' });
  const asked = when(askedAt);
  const words: Record<string, string> = {
    refused: t(
      'update.refused',
      { when: asked },
      `Poslední dotaz (${asked}) GitHub odmítl, nejspíš jich z adresy hostingu dostal moc. Server to po šesti hodinách zkusí znovu.`
    ),
    no_package: t(
      'update.no_package',
      { when: asked },
      `U nejnovějšího vydání zatím nebyl ZIP (${asked}). Server se po šesti hodinách zeptá znovu.`
    ),
  };
  const outcome = !watched
    ? t('update.off', 'Na nová vydání se server neptá.')
    : problem !== null
      ? (words[problem] ??
        t(
          'update.no_answer',
          { when: asked },
          `Na poslední dotaz (${asked}) GitHub neodpověděl. Server to po šesti hodinách zkusí znovu.`
        ))
      : answeredAt === null
        ? t('update.waiting', 'Na nová vydání se server zeptá při příštím běhu cronu.')
        : t('update.answered', { when: when(answeredAt) }, `GitHub naposledy odpověděl ${when(answeredAt)}.`);
  // Only after an answer. A question that failed proves nothing.
  const none = watched && newer === null && problem === null && answeredAt !== null;
  const urls = newer === null ? null : releaseUrls(newer);

  return (
    <>
      <div className="space-y-1">
        {newer !== null && (
          <p className="font-semibold">{t('update.out', { version: newer }, `Vyšla verze ${newer}`)}</p>
        )}
        <p>
          {t('update.running', { version: running }, `Na serveru běží ${running}.`)}
          {none && ` ${t('update.none', 'Novější vydání není.')}`}
        </p>
        <p className="text-muted-foreground text-xs">{outcome}</p>
      </div>
      {urls && (
        <>
          <p className="max-w-prose leading-relaxed">
            {t('update.steps', UPGRADE_STEPS.cs)
              .split('`')
              .map((part, i) =>
                i % 2 ? (
                  <code key={i} className="font-mono text-xs">
                    {part}
                  </code>
                ) : (
                  part
                )
              )}
          </p>
          <div className="flex flex-wrap gap-2">
            <Button asChild size="sm" variant="outline">
              <a href={urls.notes} target="_blank" rel="noreferrer">
                <ExternalLink aria-hidden="true" />
                {t('update.notes', 'Co je v ní nového')}
              </a>
            </Button>
            <Button asChild size="sm" variant="outline">
              <a href={urls.zip}>
                <Download aria-hidden="true" />
                {t('update.zip', 'Stáhnout ZIP')}
              </a>
            </Button>
          </div>
        </>
      )}
    </>
  );
}
