import * as React from 'react';
import { Link } from 'react-router';
import { appApi } from '@/api/app-api';
import { Rss } from 'lucide-react';
import { ErrorState } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';

/**
 * How a visitor without an account hears about the next outage: e-mail with
 * double opt-in, or the RSS feed of the same events.
 */
export function SubscribePanel({
  rssHref,
  privacy = false,
}: {
  rssHref: string;
  /** There is a privacy page to link, right where the address is asked for. */
  privacy?: boolean;
}) {
  const { t, lang } = useLanguage();
  const [email, setEmail] = React.useState('');
  const [state, setState] = React.useState<'idle' | 'busy' | 'done'>('idle');
  const [error, setError] = React.useState<string | null>(null);
  const hintId = React.useId();
  const headingId = React.useId();

  return (
    <section aria-labelledby={headingId} className="grid gap-x-12 gap-y-4 lg:grid-cols-2 print:hidden">
      <div className="space-y-1.5">
        <h2 id={headingId} className="public-display text-2xl leading-tight font-semibold">
          {t('pubsub.box_title', 'Upozornění na výpadky e-mailem')}
        </h2>
        <p id={hintId} className="text-muted-foreground max-w-[60ch] text-sm">
          {t(
            'pubsub.box_hint',
            'Upozorníme vás na výpadky a obnovení služeb. Odkaz pro odhlášení najdete v\u00a0každém upozornění.'
          )}
          {privacy && (
            <>
              {' '}
              {/* On a phone a line of its own, a finger high. */}
              <Link
                to="/privacy"
                className="text-link underline underline-offset-2 max-sm:flex max-sm:min-h-11 max-sm:w-fit max-sm:items-center"
              >
                {t('privacy.title', 'Ochrana soukromí')}
              </Link>
            </>
          )}
        </p>
      </div>
      <div className="space-y-2.5">
        {state === 'done' ? (
          // One message for every outcome. The server deliberately no longer
          // reports whether a mail went out: only a not-yet-subscribed address
          // triggers a send, so any delivery signal would tell an anonymous
          // caller who is already subscribed. This wording stays true whether
          // the address is new, already confirmed, or within the resend
          // cooldown - it promises nothing that did not happen.
          <p className="text-up text-xs font-medium" role="status">
            {t(
              'pubsub.box_check_inbox',
              'Žádost jsme přijali. Pokud vám přijde e-mail, otevřete odkaz a na stránce potvrďte odběr.'
            )}
          </p>
        ) : (
          <form
            className="flex flex-wrap gap-2"
            onSubmit={async (e) => {
              e.preventDefault();
              setState('busy');
              setError(null);
              try {
                await appApi.publicSubscription('public_subscribe', { email, lang });
                setState('done');
              } catch (err) {
                setState('idle');
                setError(err instanceof Error ? err.message : t('pubsub.failed', 'Odběr se nepodařilo založit.'));
              }
            }}
          >
            <input
              type="email"
              required
              autoComplete="email"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              placeholder={t('pubsub.box_placeholder', 'vas@email.cz')}
              aria-label={t('pubsub.box_title', 'Upozornění na výpadky e-mailem')}
              aria-describedby={hintId}
              className="bg-inset focus-visible:ring-ring h-11 min-w-0 flex-1 rounded-md border border-input px-3 text-base focus-visible:ring-2 focus-visible:outline-none"
            />
            <button
              type="submit"
              disabled={state === 'busy'}
              className="bg-foreground text-background hover:bg-foreground/85 focus-visible:ring-ring h-11 shrink-0 rounded-md px-5 text-sm font-semibold transition-colors focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none disabled:opacity-60"
            >
              {state === 'busy' ? t('pubsub.box_sending', 'Odesílám…') : t('pubsub.box_subscribe', 'Odebírat')}
            </button>
          </form>
        )}
        {error && <ErrorState size="inline" message={error} />}
        <a
          href={rssHref}
          className="text-muted-foreground hover:text-foreground focus-visible:ring-ring inline-flex min-h-11 items-center gap-1.5 rounded-sm text-sm font-medium underline-offset-4 transition-colors hover:underline focus-visible:ring-2 focus-visible:outline-none"
        >
          <Rss aria-hidden="true" className="size-3.5" />
          {t('public.rss', 'RSS kanál výpadků')}
        </a>
      </div>
    </section>
  );
}
