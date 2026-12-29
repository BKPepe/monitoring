import * as React from 'react';
import { Link } from 'react-router';
import { KeyRound } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { ErrorState, LoadingState } from '@/components/ui/states';
import { GithubIcon, GoogleIcon } from '@/components/ui/brand-icons';
import { useLanguage } from '@/context/language-context';
import { OAUTH_LABELS, oauthLabel, oauthProblemText, oauthStartUrl, readOauthOutcome } from '@/lib/oauth';
import { SetupField, SetupNotice } from './setup-ui';
import { apiAnswer, apiBody } from '@/api/app-api';

interface LoginSession {
  /** Somebody is signed in here already. */
  signedIn: boolean;
  providers: string[];
  /** A sign-in passed its first step (password or OAuth) and waits for the 2FA code. */
  pending2fa: boolean;
  /** There is a privacy page to link. */
  privacy: boolean;
}

/**
 * What the login page needs from `action=session`. The server lists the
 * configured OAuth providers (`oauthProviders`); a button for a provider
 * without a client ID only led to an error page (W2-12). A server that does
 * not send the list yet keeps the one button it always had. `pending2fa`
 * says a sign-in waits for its code - an OAuth sign-in lands here for it.
 */
async function askSession(): Promise<LoginSession> {
  const data = await apiAnswer(await fetch('/status/api.php?action=session', { credentials: 'include' }));
  const { authenticated, oauthProviders: list, pending2fa, privacy } = data as Record<string, unknown>;
  return {
    signedIn: authenticated === true,
    providers: Array.isArray(list)
      ? list.filter((p): p is string => typeof p === 'string' && oauthLabel(p) !== null)
      : ['github'],
    pending2fa: pending2fa === true,
    privacy: privacy === true,
  };
}

/** The answer (null until there is one), why there is none, and another try. */
function useLoginSession() {
  const [session, setSession] = React.useState<LoginSession | null>(null);
  const [failed, setFailed] = React.useState<string | null>(null);
  const ask = React.useCallback(() => {
    askSession().then(
      (answer) => {
        setSession(answer);
        setFailed(null);
      },
      (err: unknown) => setFailed(err instanceof Error ? err.message : String(err))
    );
  }, []);
  React.useEffect(ask, [ask]);

  // A browser opened with ten tabs of the app has ten sign-in pages, and the
  // first sign-in covers them all. Nothing else is taken from this answer: a
  // form being filled in here must not turn into another step.
  React.useEffect(() => {
    const look = () => {
      if (document.visibilityState !== 'visible') return;
      askSession().then(
        (answer) => {
          if (answer.signedIn) setSession(answer);
        },
        () => {}
      );
    };
    document.addEventListener('visibilitychange', look);
    return () => document.removeEventListener('visibilitychange', look);
  }, []);
  return { session, failed, ask };
}

/**
 * Why the server refused a sign-in, in the language of the page. Its own
 * sentence is in English and stands in only for a code this page does not know.
 */
function refusalText(
  data: { code?: string; message?: string; retryMins?: number },
  t: ReturnType<typeof useLanguage>['t']
): string {
  switch (data.code) {
    case 'bad_credentials':
      return t('setup.refused_credentials', 'Nesprávné uživatelské jméno nebo heslo.');
    case 'bad_code':
      return t(
        'setup.refused_code',
        'Kód nesedí. Zadejte ten, který aplikace ukazuje právě teď, nebo záložní kód, který jste ještě nepoužili.'
      );
    case 'totp_used':
      return t(
        'setup.refused_used',
        'Tenhle kód už jednou přihlásil a podruhé neplatí. Počkejte na další, aplikace ho ukáže do půl minuty.'
      );
    case 'locked':
      return t(
        'setup.refused_locked',
        { n: data.retryMins ?? 15 },
        `Příliš mnoho neúspěšných pokusů. Zkuste to znovu za ${data.retryMins ?? 15} min.`
      );
    case 'no_pending':
      return t('setup.refused_no_pending', 'Přihlášení už na kód nečeká. Začněte prosím znovu jménem a heslem.');
    default:
      return data.message || t('setup.login_failed', 'Přihlášení selhalo. Zkontrolujte své přihlašovací údaje.');
  }
}

/** The sign-in form with 2FA, the forgotten-password request and the configured OAuth providers. */
export function LoginForm() {
  const { t } = useLanguage();
  // Empty, not 'admin': the repo is public and a prefilled name is half of a
  // known default login (W1-H2).
  const [username, setUsername] = React.useState('');
  const [password, setPassword] = React.useState('');
  const [totpCode, setTotpCode] = React.useState('');
  const [require2FA, setRequire2FA] = React.useState(false);
  const [loading, setLoading] = React.useState(false);
  // An OAuth round trip that did not sign in comes back here and says why.
  const [error, setError] = React.useState(() => {
    const outcome = readOauthOutcome(window.location.search);
    return outcome?.problem ? oauthProblemText(outcome.problem, outcome.provider, t) : '';
  });
  const [success, setSuccess] = React.useState('');
  /** How many recovery codes are left after one of them signed in. */
  const [codesLeft, setCodesLeft] = React.useState<number | null>(null);
  // A refused invitation leads here for a new link (pages/set-password.tsx).
  const [showForgot, setShowForgot] = React.useState(() => new URLSearchParams(window.location.search).has('forgot'));
  const [otherWay, setOtherWay] = React.useState(false);
  // The shell sends a tab here whose sign-in has ended (app-shell.tsx).
  const [ended] = React.useState(() => new URLSearchParams(window.location.search).has('ended'));
  const { session, failed, ask } = useLoginSession();
  const codeOnly = session?.pending2fa && !otherWay;

  // Back, a bookmark or another tab: there is nothing to sign in to. The number
  // of recovery codes waits to be read, so it does not leave by itself.
  const goOn = session?.signedIn === true && codesLeft === null;
  React.useEffect(() => {
    if (goOn) leave();
  }, [goOn]);

  const signedIn = () => {
    setSuccess(t('setup.login_success', 'Přihlášení úspěšné! Přesměrovávám na dashboard...'));
    setTimeout(leave, 800);
  };

  const signIn = async (action: 'login' | 'login_2fa', body: Record<string, string>) => {
    setLoading(true);
    setError('');
    setSuccess('');
    try {
      const res = await fetch(`/status/api.php?action=${action}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'include',
        body: JSON.stringify(body),
      });
      const data = await apiBody(res);
      if (res.ok && data.requires2fa) {
        setRequire2FA(true);
        setError(
          t(
            'setup.totp_required_error',
            'Účet má aktivní 2FA. Zadejte šestimístný kód z autentikační aplikace (Google/Microsoft Authenticator) a klikněte na Přihlásit znovu.'
          )
        );
        return;
      }
      if (!res.ok || !data.success) {
        // A used code never passes again, so the field waits for the next one.
        // When nothing waits for a code, the name and the password are asked for.
        if (data.code === 'totp_used' || data.code === 'no_pending') setTotpCode('');
        if (data.code === 'no_pending') setOtherWay(true);
        throw new Error(refusalText(data, t));
      }
      // A code that works once is gone and only the server knows how many are
      // left, so this is read before the page goes on.
      if (typeof data.recoveryCodesRemaining === 'number') setCodesLeft(data.recoveryCodesRemaining);
      else signedIn();
    } catch (err) {
      setError(
        err instanceof Error && err.message
          ? err.message
          : t('setup.login_failed', 'Přihlášení selhalo. Zkontrolujte své přihlašovací údaje.')
      );
    } finally {
      setLoading(false);
    }
  };

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    void signIn('login', { username, password, totp_code: totpCode });
  };

  // The code alone, for a sign-in the session already holds.
  const submitCode = (e: React.FormEvent) => {
    e.preventDefault();
    void signIn('login_2fa', { totp_code: totpCode });
  };

  // No numeric keypad: a recovery code (xxxxx-xxxxx) has letters.
  const codeField = (
    <SetupField
      label={t('setup.totp_code_label', 'Ověřovací kód 2FA')}
      autoFocus
      autoComplete="one-time-code"
      value={totpCode}
      onChange={(e) => setTotpCode(e.target.value.replace(/\s+/g, ''))}
      placeholder="123456"
      maxLength={11}
      className="[&_input]:text-center [&_input]:text-lg [&_input]:font-bold [&_input]:tracking-[0.2em]"
      hint={t('setup.totp_hint', 'Zadejte aktuální 6místný kód vygenerovaný v mobilní aplikaci.')}
    />
  );

  if (codesLeft !== null) {
    return (
      <div className="space-y-4">
        <SetupNotice tone={codesLeft === 0 ? 'warning' : 'info'}>
          <p>{t('setup.recovery_used', 'Přihlásili jste se záložním kódem, podruhé už platit nebude.')}</p>
          <p>
            {t('totp.remaining', { n: codesLeft }, `Zbývá ${codesLeft} záložních kódů.`)}
            {codesLeft === 0 && ' ' + t('totp.remaining_zero', 'Bez nich vás ztráta telefonu odřízne od účtu.')}
          </p>
        </SetupNotice>
        <Button asChild variant="primary" size="lg" className="w-full">
          <a href={bk_after_login_target()}>{t('setup.go_on', 'Pokračovat')}</a>
        </Button>
        {/* New codes are made there. */}
        <Button asChild variant="outline" className="w-full">
          <a href="/app/profile">{t('profile.title', 'Můj účet')}</a>
        </Button>
      </div>
    );
  }

  // The form waits for the answer: it may be the step with the code, or nothing at all.
  if (goOn || (session === null && failed === null)) {
    return <LoadingState label={t('common.loading', 'Načítám…')} />;
  }

  if (codeOnly) {
    return (
      <div className="space-y-4">
        <p className="text-muted-foreground text-sm">
          {t(
            'setup.pending_2fa_hint',
            'Přihlášení čeká na kód dvoufázového ověření. Zadejte kód z autentikační aplikace, nebo jeden ze záložních kódů.'
          )}
        </p>
        {error && <SetupNotice tone="error">{error}</SetupNotice>}
        {success && <SetupNotice tone="success">{success}</SetupNotice>}
        <form onSubmit={submitCode} className="space-y-4">
          {codeField}
          <Button type="submit" variant="primary" size="lg" disabled={loading || !totpCode} className="w-full">
            {loading
              ? t('setup.verifying', 'Ověřuji údaje...')
              : t('setup.confirm_2fa', 'Potvrdit 2FA kód a přihlásit se')}
          </Button>
        </form>
        <button
          type="button"
          onClick={() => {
            setOtherWay(true);
            setTotpCode('');
            setError('');
          }}
          className="text-link w-full text-center text-xs underline-offset-4 hover:underline"
        >
          {t('setup.pending_2fa_other', 'Přihlásit se jinak')}
        </button>
      </div>
    );
  }

  return (
    <div className="space-y-4">
      <p className="text-muted-foreground text-sm">
        {t('setup.login_subtitle', 'Přihlášení správce do monitorovacího systému')}
      </p>
      {ended && !error && !success && (
        <SetupNotice tone="info">
          {t('setup.ended', 'Přihlášení mezitím skončilo. Přihlaste se prosím znovu.')}
        </SetupNotice>
      )}
      {/* A sign-in may be waiting for its code and the providers are not known. The password still works. */}
      {failed !== null && (
        <ErrorState
          tone="warning"
          message={t('install.status_failed', { error: failed }, `Stav serveru se nepodařilo zjistit (${failed}).`)}
          onRetry={ask}
        />
      )}
      {error && <SetupNotice tone="error">{error}</SetupNotice>}
      {success && <SetupNotice tone="success">{success}</SetupNotice>}

      <form onSubmit={handleSubmit} className="space-y-4">
        <SetupField
          label={t('users.field_username', 'Uživatelské jméno')}
          required
          autoComplete="username"
          value={username}
          onChange={(e) => setUsername(e.target.value)}
          placeholder={t('setup.username_placeholder', 'Např. admin')}
        />
        <SetupField
          label={t('users.field_password', 'Heslo')}
          type="password"
          required
          autoComplete="current-password"
          value={password}
          onChange={(e) => setPassword(e.target.value)}
          placeholder={t('setup.password_placeholder', 'Zadejte heslo')}
          aside={
            <button
              type="button"
              onClick={() => setShowForgot(true)}
              className="text-link text-xs underline-offset-4 hover:underline"
            >
              {t('setup.forgot_password', 'Zapomenuté heslo?')}
            </button>
          }
        />
        {(require2FA || totpCode) && codeField}
        <Button type="submit" variant="primary" size="lg" disabled={loading} className="w-full">
          {loading
            ? t('setup.verifying', 'Ověřuji údaje...')
            : require2FA
              ? t('setup.confirm_2fa', 'Potvrdit 2FA kód a přihlásit se')
              : t('btn.login', 'Přihlásit se')}
        </Button>
      </form>

      {session !== null && session.providers.length > 0 && (
        <div className="border-border space-y-2 border-t pt-4">
          <p className="text-muted-foreground text-center text-xs">
            {t('setup.oauth_or', 'Nebo se přihlaste jedním kliknutím:')}
          </p>
          {session.providers.map((key) => {
            const Icon = key === 'github' ? GithubIcon : key === 'google' ? GoogleIcon : KeyRound;
            return (
              <Button key={key} asChild variant="outline" className="w-full">
                <a href={oauthStartUrl(key, nextPage())}>
                  <Icon className="size-4" />
                  {t('setup.oauth_with', { provider: OAUTH_LABELS[key] }, `Přihlásit se přes ${OAUTH_LABELS[key]}`)}
                </a>
              </Button>
            );
          })}
        </div>
      )}

      {showForgot && <ForgotPassword />}

      {session?.privacy && (
        <p className="text-center text-xs">
          <Link
            to="/privacy"
            className="text-muted-foreground hover:text-foreground inline-flex items-center transition-colors max-sm:min-h-11"
          >
            {t('privacy.title', 'Ochrana soukromí')}
          </Link>
        </p>
      )}
    </div>
  );
}

function ForgotPassword() {
  const { t } = useLanguage();
  const [email, setEmail] = React.useState('');
  const [msg, setMsg] = React.useState('');
  const [error, setError] = React.useState('');
  const [loading, setLoading] = React.useState(false);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!email) return;
    setLoading(true);
    setMsg('');
    setError('');
    // Only a 2xx means the server took the request. It used to report success
    // on a 500 and even on a dead network, so nobody knew to try again. The
    // success text stays generic: the server never says whether the account
    // exists, and this page must not either.
    const res = await fetch('/status/api.php?action=forgot_password', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ email }),
    }).catch(() => null);
    if (res && res.ok) {
      setMsg(
        t(
          'setup.forgot_processed',
          { email },
          `Žádost o reset hesla pro ${email} byla zpracována. Pokud účet existuje, obdržíte e-mail s instrukcemi.`
        )
      );
    } else {
      setError(
        res
          ? t(
              'setup.forgot_failed_http',
              { status: res.status },
              `Žádost o obnovu hesla se nepodařilo odeslat (HTTP ${res.status}). Zkuste to prosím znovu.`
            )
          : t(
              'setup.forgot_failed_network',
              'Žádost o obnovu hesla se nepodařilo odeslat - server je nedostupný. Zkuste to prosím znovu.'
            )
      );
    }
    setLoading(false);
  };

  return (
    <div className="border-border space-y-2 border-t pt-4">
      <h2 className="text-sm font-semibold">{t('setup.forgot_title', 'Obnovení zapomenutého hesla')}</h2>
      {error && <SetupNotice tone="error">{error}</SetupNotice>}
      {msg ? (
        <p className="text-muted-foreground text-sm">{msg}</p>
      ) : (
        <form onSubmit={submit} className="flex gap-2">
          {/* It opens under the buttons, on a phone below the screen: the focus brings it into view. */}
          <input
            type="email"
            required
            autoFocus
            autoComplete="email"
            aria-label={t('setup.forgot_email_placeholder', 'Váš e-mail')}
            placeholder={t('setup.forgot_email_placeholder', 'Váš e-mail')}
            value={email}
            onChange={(e) => setEmail(e.target.value)}
            className="bg-secondary/60 border-input h-9 min-w-0 flex-1 rounded-md border px-3 text-sm max-sm:h-11 max-sm:text-base"
          />
          <Button type="submit" disabled={loading} className="max-sm:h-11">
            {loading ? '…' : t('setup.forgot_submit', 'Odeslat')}
          </Button>
        </form>
      )}
    </div>
  );
}

/**
 * The app page the visitor was sent here from (the shell's login guard adds
 * ?next=), or null. Only a path inside the app is followed - an absolute or
 * protocol-relative URL in the query would turn the login page into an open
 * redirect. bk_oauth_next() on the server holds a sign-in through a provider
 * to the same rule.
 */
function nextPage(): string | null {
  const next = new URLSearchParams(window.location.search).get('next') ?? '';
  if (!/^\/(?!\/)[\x21-\x5b\x5d-\x7e]*$/.test(next) || next.includes('://')) return null;
  // The browser resolves "/../", and its encoded forms too, so that would lead out of /app.
  return /^[^?#]*\/(\.|%2e){1,2}([/?#]|$)/i.test(next) ? null : next;
}

/** Where a successful login goes: the page asked for, otherwise the dashboard. */
function bk_after_login_target(): string {
  return '/app' + (nextPage() ?? '/');
}

/** replace(), so Back leads to the page before the sign-in and not to its form. */
function leave(): void {
  window.location.replace(bk_after_login_target());
}
