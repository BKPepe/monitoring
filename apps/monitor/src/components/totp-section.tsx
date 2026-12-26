import * as React from 'react';
import { ShieldCheck, ShieldOff } from 'lucide-react';
import { Panel } from '@/components/ui/panel';
import { Pill } from '@/components/ui/pill';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { useLanguage } from '@/context/language-context';
import { ErrorState } from '@/components/ui/states';
import { apiBody } from '@/api/app-api';

/**
 * Two-factor enrollment for the logged-in user.
 *
 * The only place that sets two-factor up. Two steps: the secret lives only in
 * the server session until the user proves with a code that the QR really
 * scanned; nothing touches the database before that, so an account cannot be
 * locked by an unverified secret.
 *
 * The QR is drawn client-side (the `qrcode` package, lazy-loaded) - the
 * secret never leaves for any third-party service.
 */
export function TotpSection({
  enabled,
  recoveryRemaining,
  onChanged,
}: {
  enabled: boolean | null;
  /** Unused recovery codes left; null = unknown (e.g. 2FA off). */
  recoveryRemaining?: number | null;
  onChanged: () => void;
}) {
  const { t } = useLanguage();
  const [phase, setPhase] = React.useState<'idle' | 'setup' | 'disable' | 'codes' | 'regen'>('idle');
  const [recoveryCodes, setRecoveryCodes] = React.useState<string[]>([]);
  const [codesCopied, setCodesCopied] = React.useState(false);
  const [qrDataUrl, setQrDataUrl] = React.useState<string | null>(null);
  const [secret, setSecret] = React.useState('');
  const [code, setCode] = React.useState('');
  const [password, setPassword] = React.useState('');
  const [error, setError] = React.useState<string | null>(null);
  const [busy, setBusy] = React.useState(false);

  const post = async (action: string, body: Record<string, string>) => {
    const res = await fetch(`/status/api.php?action=${action}`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    });
    const data = await apiBody(res);
    if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
    return data;
  };

  const startSetup = async () => {
    setBusy(true);
    setError(null);
    try {
      const data = await post('totp_setup', {});
      setSecret(data.secret ?? '');
      // Lazy import: the QR library loads only when someone actually enrolls.
      const QRCode = await import('qrcode');
      setQrDataUrl(await QRCode.toDataURL(data.otpauthUri, { width: 192, margin: 1 }));
      setPhase('setup');
    } catch (e) {
      setError(e instanceof Error ? e.message : t('totp.failed', 'Operace se nepodařila.'));
    } finally {
      setBusy(false);
    }
  };

  const confirm = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      const res = await post('totp_confirm', { code, password });
      setCode('');
      setPassword('');
      setQrDataUrl(null);
      // Recovery codes come with enabling 2FA and are shown exactly once -
      // the server keeps only hashes, so there is no "show again" later.
      setRecoveryCodes(Array.isArray(res.recoveryCodes) ? res.recoveryCodes : []);
      setPhase('codes');
      onChanged();
    } catch (err) {
      setError(err instanceof Error ? err.message : t('totp.failed', 'Operace se nepodařila.'));
    } finally {
      setBusy(false);
    }
  };

  const disable = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await post('totp_disable', { password });
      setPhase('idle');
      setPassword('');
      onChanged();
    } catch (err) {
      setError(err instanceof Error ? err.message : t('totp.failed', 'Operace se nepodařila.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Panel
      icon={enabled ? ShieldCheck : ShieldOff}
      title={t('totp.title', 'Dvoufázové ověření (2FA)')}
      chip={
        enabled !== null ? (
          <Pill tone={enabled ? 'up' : 'neutral'} dot={enabled}>
            {enabled ? t('totp.on', 'Zapnuto') : t('totp.off', 'Vypnuto')}
          </Pill>
        ) : undefined
      }
      bodyClassName="space-y-3"
    >
      {error && <ErrorState size="inline" message={error} />}

      {phase === 'idle' && enabled === false && (
        <div className="space-y-2">
          <p className="text-muted-foreground text-xs">
            {t('totp.hint', 'Přihlášení bude kromě hesla chtít i 6místný kód z autentikační aplikace.')}
          </p>
          <Button size="sm" onClick={startSetup} disabled={busy}>
            {busy ? t('totp.working', 'Pracuji…') : t('totp.enable', 'Zapnout 2FA')}
          </Button>
        </div>
      )}

      {phase === 'idle' && enabled === true && (
        <div className="space-y-2">
          {typeof recoveryRemaining === 'number' && (
            <p
              className={recoveryRemaining === 0 ? 'text-down text-xs font-semibold' : 'text-muted-foreground text-xs'}
            >
              {t('totp.remaining', { n: recoveryRemaining }, `Zbývá ${recoveryRemaining} záložních kódů.`)}
              {recoveryRemaining === 0 &&
                ' ' + t('totp.remaining_zero', 'Bez nich vás ztráta telefonu odřízne od účtu.')}
            </p>
          )}
          <div className="flex flex-wrap gap-2">
            <Button size="sm" variant="outline" onClick={() => setPhase('regen')}>
              {t('totp.regen', 'Vygenerovat nové kódy')}
            </Button>
            <Button size="sm" variant="outline" onClick={() => setPhase('disable')}>
              {t('totp.disable', 'Vypnout 2FA')}
            </Button>
          </div>
        </div>
      )}

      {phase === 'setup' && (
        <form onSubmit={confirm} className="space-y-3">
          <p className="text-muted-foreground text-xs">
            {t('totp.scan', 'Naskenujte kód v aplikaci (Google/Microsoft Authenticator, Aegis…) a potvrďte kódem.')}
          </p>
          {qrDataUrl && (
            <img
              src={qrDataUrl}
              alt={t('totp.qr_alt', 'QR kód pro autentikační aplikaci')}
              className="mx-auto rounded-md bg-white p-2"
            />
          )}
          {/* The secret as text for anyone who cannot scan - same as legacy. */}
          <p className="text-muted-foreground text-center font-mono text-xs tracking-wider select-all">{secret}</p>
          <Input
            value={code}
            onChange={(e) => setCode(e.target.value)}
            placeholder="123 456"
            inputMode="numeric"
            autoComplete="one-time-code"
            aria-label={t('totp.code_label', 'Kód z aplikace')}
            className="text-center font-mono"
          />
          {/* Password required on purpose: a stolen session must not be able
              to put its own authenticator on the account. */}
          <p className="text-muted-foreground text-xs">{t('totp.enable_hint', 'Zapnutí vyžaduje aktuální heslo.')}</p>
          <Input
            type="password"
            value={password}
            onChange={(e) => setPassword(e.target.value)}
            autoComplete="current-password"
            aria-label={t('profile.old_password', 'Stávající heslo')}
          />
          <p className="text-muted-foreground text-2xs">
            {t(
              'reauth.optional_hint',
              'Pole můžete nechat prázdné. Když bude heslo potřeba, aplikace se na něj zeptá.'
            )}
          </p>
          <div className="flex gap-2">
            <Button type="submit" size="sm" disabled={busy || code.trim().length < 6}>
              {t('totp.confirm', 'Potvrdit a zapnout')}
            </Button>
            <Button
              type="button"
              size="sm"
              variant="ghost"
              onClick={() => {
                setPassword('');
                setPhase('idle');
              }}
            >
              {t('common.cancel', 'Zrušit')}
            </Button>
          </div>
        </form>
      )}

      {phase === 'codes' && (
        <div className="space-y-3">
          <p className="text-warning text-xs font-semibold">
            {t(
              'totp.codes_hint',
              'Uložte si záložní kódy - zobrazí se jen teď. Každý funguje jednou a nahradí kód z aplikace, když přijdete o telefon.'
            )}
          </p>
          <div className="bg-secondary/40 grid grid-cols-2 gap-1.5 rounded-md border border-border p-3 font-mono text-sm select-all sm:grid-cols-5">
            {recoveryCodes.map((c) => (
              <span key={c} className="tabular-nums">
                {c}
              </span>
            ))}
          </div>
          <div className="flex gap-2">
            <Button
              size="sm"
              variant="outline"
              onClick={() => {
                navigator.clipboard?.writeText(recoveryCodes.join('\n')).then(
                  () => setCodesCopied(true),
                  () => {}
                );
              }}
            >
              {codesCopied ? t('totp.codes_copied', 'Zkopírováno') : t('totp.codes_copy', 'Zkopírovat kódy')}
            </Button>
            <Button
              size="sm"
              onClick={() => {
                setRecoveryCodes([]);
                setCodesCopied(false);
                setPhase('idle');
              }}
            >
              {t('totp.codes_done', 'Mám je uložené')}
            </Button>
          </div>
        </div>
      )}

      {phase === 'regen' && (
        <form
          onSubmit={async (e) => {
            e.preventDefault();
            setBusy(true);
            setError(null);
            try {
              const res = await post('totp_recovery_regenerate', { password });
              setPassword('');
              setRecoveryCodes(Array.isArray(res.recoveryCodes) ? res.recoveryCodes : []);
              setPhase('codes');
              onChanged();
            } catch (err) {
              setError(err instanceof Error ? err.message : t('totp.failed', 'Operace se nepodařila.'));
            } finally {
              setBusy(false);
            }
          }}
          className="space-y-3"
        >
          {/* A new set invalidates the old one - hence the password, a stolen
              session must not be able to mint sign-in codes. */}
          <p className="text-muted-foreground text-xs">
            {t('totp.regen_hint', 'Nová sada zneplatní všechny staré kódy. Vyžaduje aktuální heslo.')}
          </p>
          <Input
            type="password"
            value={password}
            onChange={(e) => setPassword(e.target.value)}
            autoComplete="current-password"
            aria-label={t('profile.old_password', 'Stávající heslo')}
          />
          <p className="text-muted-foreground text-2xs">
            {t(
              'reauth.optional_hint',
              'Pole můžete nechat prázdné. Když bude heslo potřeba, aplikace se na něj zeptá.'
            )}
          </p>
          <div className="flex gap-2">
            <Button type="submit" size="sm" disabled={busy}>
              {t('totp.regen', 'Vygenerovat nové kódy')}
            </Button>
            <Button type="button" size="sm" variant="ghost" onClick={() => setPhase('idle')}>
              {t('common.cancel', 'Zrušit')}
            </Button>
          </div>
        </form>
      )}

      {phase === 'disable' && (
        <form onSubmit={disable} className="space-y-3">
          {/* Password required on purpose: a stolen session must not be able
              to switch 2FA off quietly. */}
          <p className="text-muted-foreground text-xs">{t('totp.disable_hint', 'Vypnutí vyžaduje aktuální heslo.')}</p>
          <Input
            type="password"
            value={password}
            onChange={(e) => setPassword(e.target.value)}
            autoComplete="current-password"
            aria-label={t('profile.old_password', 'Stávající heslo')}
          />
          <p className="text-muted-foreground text-2xs">
            {t(
              'reauth.optional_hint',
              'Pole můžete nechat prázdné. Když bude heslo potřeba, aplikace se na něj zeptá.'
            )}
          </p>
          <div className="flex gap-2">
            <Button type="submit" size="sm" variant="destructive" disabled={busy}>
              {t('totp.disable', 'Vypnout 2FA')}
            </Button>
            <Button type="button" size="sm" variant="ghost" onClick={() => setPhase('idle')}>
              {t('common.cancel', 'Zrušit')}
            </Button>
          </div>
        </form>
      )}
    </Panel>
  );
}
