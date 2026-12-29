import * as React from 'react';
import { Check, Copy } from 'lucide-react';
import { LoadingState } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';
import { useCopy } from '@/lib/use-copy';
import { cn } from '@/lib/utils';
import { readInstallAnswer, type InstallCron } from './setup-api';
import { SetupNotice } from './setup-ui';

/**
 * The cron job of this very installation, to copy: the command, the address for
 * a hosting that calls one, and the line for crontab. The installer shows it as
 * its last step and Settings for ever after. It used to be in the installer
 * alone, so whoever put the step off never saw the command again.
 */
export function CronJob() {
  const { t, lang } = useLanguage();
  const [cron, setCron] = React.useState<InstallCron | null>(null);
  const [cronError, setCronError] = React.useState<string | null>(null);
  const [tab, setTab] = React.useState<'command' | 'url' | 'cli'>('command');

  const loadCron = React.useCallback(() => {
    fetch(`/status/api.php?action=install_cron&lang=${lang}`, { credentials: 'include' })
      .then((res) => readInstallAnswer<InstallCron>(res))
      .then((answer) => {
        setCronError(null);
        setCron(answer);
      })
      .catch((err: unknown) => setCronError(err instanceof Error ? err.message : String(err)));
  }, [lang]);
  React.useEffect(loadCron, [loadCron]);

  const tabs = [
    { id: 'command' as const, label: t('install.cron_command', 'Příkaz') },
    ...(cron?.urlPath ? [{ id: 'url' as const, label: t('install.cron_url', 'Adresa') }] : []),
    { id: 'cli' as const, label: t('install.cron_tab_cli', 'crontab -e') },
  ];

  return (
    <>
      {cronError ? (
        <SetupNotice tone="error">
          <p>{cronError}</p>
          <button type="button" onClick={loadCron} className="text-foreground text-xs underline">
            {t('common.retry', 'Zkusit znovu')}
          </button>
        </SetupNotice>
      ) : !cron ? (
        <LoadingState size="inline" label={t('install.cron_loading', 'Připravuji řádek pro cron…')} />
      ) : (
        <div className="space-y-2">
          <div role="tablist" className="border-border flex gap-1 border-b">
            {tabs.map(({ id, label }) => (
              <button
                key={id}
                type="button"
                role="tab"
                aria-selected={tab === id}
                onClick={() => setTab(id)}
                className={cn(
                  '-mb-px border-b-2 px-3 py-1.5 text-xs font-semibold',
                  tab === id ? 'border-primary text-foreground' : 'text-muted-foreground border-transparent'
                )}
              >
                {label}
              </button>
            ))}
          </div>
          {tab === 'cli' ? (
            <>
              <CopyLine text={cron.crontabLine} />
              <p className="text-muted-foreground text-xs">
                {cron.user
                  ? t(
                      'install.cron_user',
                      { user: cron.user },
                      `Patří do crontabu uživatele ${cron.user}, pod kterým běží web (sudo crontab -u ${cron.user} -e). Jiný uživatel nemusí umět přečíst config.php a kontroly by neběžely.`
                    )
                  : t(
                      'install.cron_user_unknown',
                      'Patří do crontabu uživatele, pod kterým běží web. Jiný uživatel nemusí umět přečíst config.php a kontroly by neběžely.'
                    )}
              </p>
            </>
          ) : (
            <dl className="space-y-2 text-sm">
              <div>
                <dt className="text-muted-foreground text-xs">{t('install.cron_schedule', 'Jak často')}</dt>
                <dd>
                  {t('install.cron_every_minute', 'Jednou za minutu')} ·{' '}
                  <code className="font-mono">{cron.schedule}</code>
                </dd>
              </div>
              {tab === 'url' && cron.urlPath ? (
                <div>
                  <dt className="text-muted-foreground text-xs">{t('install.cron_url', 'Adresa')}</dt>
                  <dd>
                    <CopyLine text={`${window.location.origin}${cron.urlPath}`} />
                  </dd>
                  <dd className="text-muted-foreground mt-1 text-xs">
                    {t('install.cron_url_key', 'Je v ní klíč, který kontroly spouští, takže ji nikde nezveřejňujte.')}
                  </dd>
                </div>
              ) : (
                <div>
                  <dt className="text-muted-foreground text-xs">{t('install.cron_command', 'Příkaz')}</dt>
                  <dd>
                    <CopyLine text={cron.command} />
                  </dd>
                </div>
              )}
            </dl>
          )}
          {!cron.phpBinaryFound && tab !== 'url' && (
            <p className="text-muted-foreground text-xs">
              {t(
                'install.cron_php_path',
                'Pokud cron hlásí „php: command not found“, nahraďte php plnou cestou k PHP 8.2 nebo novějšímu. Říká ji nápověda hostingu.'
              )}
            </p>
          )}
        </div>
      )}
    </>
  );
}

/** One line to paste, with a copy button. */
function CopyLine({ text }: { text: string }) {
  const { t } = useLanguage();
  const { copy, copied, copyFailed, copyLabel } = useCopy();
  const label = copyLabel(t('common.copy', 'Kopírovat'));
  return (
    <div className="bg-inset border-border flex items-start gap-2 rounded-md border p-2">
      <code className="min-w-0 flex-1 font-mono text-xs break-all">{text}</code>
      <button
        type="button"
        onClick={() => void copy(text)}
        aria-label={label}
        title={label}
        className="text-muted-foreground hover:text-foreground flex shrink-0 items-center gap-1 text-xs"
      >
        {copied() ? <Check className="size-4" aria-hidden="true" /> : <Copy className="size-4" aria-hidden="true" />}
        {copyFailed() && label}
      </button>
    </div>
  );
}
