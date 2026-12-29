import * as React from 'react';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { ErrorState } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';
import { setReauthAsker } from '@/api/reauth';

/**
 * Asks for the password when a sensitive action needs a fresh one (R356).
 *
 * The user management, the Prometheus token, the sensitive settings and the
 * fields of the profile, 2FA and OAuth that were left empty all end here.
 * One right password covers ten minutes, then the server asks again. The
 * request that asked goes once more by itself, see api/csrf-fetch.ts.
 */
export function ReauthDialog() {
  const { t } = useLanguage();
  const [open, setOpen] = React.useState(false);
  const [password, setPassword] = React.useState('');
  const [error, setError] = React.useState<string | null>(null);
  const [busy, setBusy] = React.useState(false);
  const answer = React.useRef<((ok: boolean) => void) | null>(null);

  React.useEffect(() => {
    setReauthAsker(
      () =>
        new Promise<boolean>((resolve) => {
          answer.current = resolve;
          setPassword('');
          setError(null);
          setOpen(true);
        })
    );
    return () => {
      setReauthAsker(null);
      answer.current?.(false);
      answer.current = null;
    };
  }, []);

  const finish = (ok: boolean) => {
    answer.current?.(ok);
    answer.current = null;
    setOpen(false);
    setPassword('');
  };

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      const res = await fetch('/status/api.php?action=reauth', {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ password }),
      });
      // Only the server's own yes opens the window. A hosting's page with a
      // 200 closed the dialog as if the password had been right.
      const data = (await res.json().catch(() => null)) as {
        success?: unknown;
        error?: string;
        message?: string;
      } | null;
      if (res.ok && data?.success === true) {
        finish(true);
        return;
      }
      setError(
        res.status === 400
          ? t('reauth.wrong', 'Nesprávné heslo.')
          : (data?.message ?? data?.error ?? t('reauth.failed', 'Heslo se nepodařilo ověřit.'))
      );
    } catch {
      setError(t('reauth.failed', 'Heslo se nepodařilo ověřit.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={(next) => !next && finish(false)}>
      <DialogContent holdsInput>
        <form onSubmit={submit}>
          <DialogHeader className="border-b border-border">
            <DialogTitle>{t('reauth.title', 'Potvrďte heslo')}</DialogTitle>
            <DialogDescription>
              {t(
                'reauth.body',
                'Tahle změna se týká přístupu k účtu nebo k datům. Heslo pak platí 10 minut i pro další takové změny.'
              )}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-3 px-5 py-4">
            {error && <ErrorState size="inline" message={error} />}
            <Input
              type="password"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              autoComplete="current-password"
              autoFocus
              aria-label={t('reauth.label', 'Vaše heslo')}
              placeholder={t('reauth.label', 'Vaše heslo')}
            />
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" size="sm" onClick={() => finish(false)}>
              {t('common.cancel', 'Zrušit')}
            </Button>
            <Button
              type="submit"
              variant="primary"
              size="sm"
              disabled={busy || password === ''}
              className="font-semibold"
            >
              {t('reauth.submit', 'Potvrdit')}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
