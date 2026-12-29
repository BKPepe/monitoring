import * as React from 'react';
import { Link, useSearchParams } from 'react-router';
import { CheckCircle2, KeyRound } from 'lucide-react';
import { Panel } from '@/components/ui/panel';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { useLanguage } from '@/context/language-context';
import { ErrorState } from '@/components/ui/states';
import { apiBody } from '@/api/app-api';

/**
 * Setting a password from an invite or reset link.
 *
 * Invite e-mails used to point at admin.php?action=set_password, so a new
 * user's very first step was the legacy admin. New e-mails point here; the
 * legacy page keeps working for links that were already sent.
 *
 * The token is consumed server-side on first success, and an invalid token
 * gets the same answer as an expired one - whether it ever existed cannot be
 * probed from here.
 */
export function SetPasswordPage() {
  const { t } = useLanguage();
  const [params] = useSearchParams();
  const token = params.get('token') ?? '';

  const [password, setPassword] = React.useState('');
  const [confirm, setConfirm] = React.useState('');
  const [error, setError] = React.useState<string | null>(null);
  // The link itself was refused, so no password can pass here any more.
  const [refused, setRefused] = React.useState(false);
  const [busy, setBusy] = React.useState(false);
  const [done, setDone] = React.useState(false);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (password.length < 8) {
      setError(t('setpw.too_short', 'Heslo musí mít alespoň 8 znaků.'));
      return;
    }
    if (password !== confirm) {
      setError(t('setpw.mismatch', 'Hesla se neshodují.'));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const res = await fetch('/status/api.php?action=set_password', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ token, password }),
      });
      const data = await apiBody(res);
      setRefused(data.code === 'link_refused');
      if (!res.ok || data.error) throw new Error(data.message || data.error || `HTTP ${res.status}`);
      setDone(true);
    } catch (err) {
      setError(err instanceof Error ? err.message : t('setpw.failed', 'Heslo se nepodařilo nastavit.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="grid min-h-screen place-items-center p-4">
      <Panel className="w-full max-w-sm" bodyClassName="space-y-4 sm:p-6">
        <div className="flex items-center gap-2.5">
          <KeyRound className="size-5 text-primary" />
          <h1 className="text-lg font-bold">{t('setpw.title', 'Nastavení hesla')}</h1>
        </div>

        {done ? (
          <div className="space-y-4">
            <p className="text-up flex items-center gap-2 text-sm font-medium">
              <CheckCircle2 className="size-4" />
              {t('setpw.done', 'Heslo bylo nastaveno.')}
            </p>
            <Button asChild className="w-full">
              <Link to="/setup">{t('setpw.go_login', 'Přihlásit se')}</Link>
            </Button>
          </div>
        ) : refused ? (
          <div className="space-y-4">
            <ErrorState message={error} />
            <p className="text-muted-foreground text-sm">
              {t(
                'setpw.new_link_hint',
                'Pozvánka platí 48 hodin, odkaz pro nové heslo 2 hodiny. Nový odkaz přijde na e-mail, který je u účtu.'
              )}
            </p>
            <Button asChild variant="primary" className="w-full">
              <Link to="/setup?forgot=1">{t('setpw.new_link', 'Poslat nový odkaz')}</Link>
            </Button>
          </div>
        ) : !token ? (
          <p className="text-muted-foreground text-sm">
            {t('pubsub.no_token', 'Odkazu chybí token. Použijte celý odkaz z e-mailu.')}
          </p>
        ) : (
          <form onSubmit={submit} className="space-y-3">
            {error && <ErrorState size="inline" message={error} />}
            <label className="block">
              <span className="text-muted-foreground mb-1 block text-xs font-medium">
                {t('profile.new_password', 'Nové heslo')}
              </span>
              <Input
                type="password"
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                autoComplete="new-password"
                autoFocus
              />
            </label>
            <label className="block">
              <span className="text-muted-foreground mb-1 block text-xs font-medium">
                {t('setpw.confirm', 'Heslo znovu')}
              </span>
              <Input
                type="password"
                value={confirm}
                onChange={(e) => setConfirm(e.target.value)}
                autoComplete="new-password"
              />
            </label>
            <Button type="submit" disabled={busy} className="w-full">
              {busy ? t('setpw.saving', 'Nastavuji…') : t('setpw.submit', 'Nastavit heslo')}
            </Button>
          </form>
        )}
      </Panel>
    </div>
  );
}
