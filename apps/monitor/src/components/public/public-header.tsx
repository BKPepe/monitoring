import { LogIn, Moon, Sun } from 'lucide-react';
import { Link } from 'react-router';
import { useLanguage } from '@/context/language-context';
import { BRAND_ICON } from '@/lib/brand';
import { useTheme } from '@/lib/use-theme';
import { cn } from '@/lib/utils';

function useThemeSwitch() {
  const { t } = useLanguage();
  const { theme, toggle } = useTheme();
  const label =
    theme === 'dark'
      ? t('header.switch_light', 'Přepnout na světlý motiv')
      : t('header.switch_dark', 'Přepnout na tmavý motiv');
  return { theme, toggle, label };
}

/** The theme switch of a phone, in words at the end of the page. The icon is the theme it leads to. */
export function PublicThemeLink() {
  const { theme, toggle, label } = useThemeSwitch();
  const Icon = theme === 'dark' ? Sun : Moon;
  return (
    <button
      type="button"
      onClick={toggle}
      className="text-muted-foreground hover:text-foreground focus-visible:ring-ring inline-flex min-h-11 items-center gap-1.5 rounded-sm text-xs transition-colors focus-visible:ring-2 focus-visible:outline-none sm:hidden"
    >
      <Icon aria-hidden="true" className="size-3.5 shrink-0" />
      {label}
    </button>
  );
}

/**
 * The slim bar of the public page: the brand, the way into the app, the
 * language and the theme. The private app's sidebar and bell stay out (the
 * page is deliberately outside AppShell). The brand is a name, not a heading,
 * because the page's one h1 is the page title in the verdict below.
 *
 * On a phone the theme is at the end of the page (PublicThemeLink). Beside it
 * there was room for one language only, and nobody could tell whether "EN" was
 * the language of the page or the one to switch to (outside review, 12/2026).
 *
 * The sign-in is a plain link to the app: nothing else led there, and an
 * administrator who opened the public page had to know the address. Somebody
 * signed in already lands on the overview.
 */
export function PublicHeader({
  siteTitle,
  logoUrl,
  portalUrl,
}: {
  /** null while ui_config is on the way: the name is left empty rather than guessed. */
  siteTitle: string | null;
  logoUrl: string;
  portalUrl: string;
}) {
  const { t, lang, setLang } = useLanguage();
  const { theme, toggle, label: themeLabel } = useThemeSwitch();

  const brand = (
    <>
      {logoUrl ? (
        <span className="bg-inset grid size-9 shrink-0 place-items-center rounded-xl border border-border">
          <img src={logoUrl} alt="" aria-hidden="true" className="size-6 object-contain" />
        </span>
      ) : (
        <img src={BRAND_ICON} alt="" aria-hidden="true" className="size-9 shrink-0" />
      )}
      {/* Two lines on a phone rather than a name cut in half. */}
      <span className="min-w-0 text-sm leading-tight font-semibold text-balance max-sm:line-clamp-2 sm:truncate sm:text-base">
        {siteTitle}
      </span>
    </>
  );

  return (
    <header className="bg-background/80 sticky top-0 z-30 border-b border-border backdrop-blur-md print:static">
      <div className="mx-auto flex h-14 max-w-6xl items-center gap-3 px-4 sm:h-16 sm:px-6">
        {portalUrl ? (
          <a
            href={portalUrl}
            className="focus-visible:ring-ring flex min-w-0 items-center gap-2.5 rounded-lg focus-visible:ring-2 focus-visible:outline-none"
          >
            {brand}
          </a>
        ) : (
          <div className="flex min-w-0 items-center gap-2.5">{brand}</div>
        )}
        <div className="ml-auto flex shrink-0 items-center gap-2">
          <Link
            to="/"
            title={t('btn.login', 'Přihlásit se')}
            className="text-muted-foreground hover:text-foreground focus-visible:ring-ring inline-flex h-11 min-w-11 items-center justify-center rounded-lg px-2 text-sm font-medium transition-colors focus-visible:ring-2 focus-visible:outline-none sm:h-9"
          >
            {/* A phone has room for the icon only, the words stay for a reader. */}
            <LogIn aria-hidden="true" className="size-5 sm:hidden" />
            <span className="max-sm:sr-only">{t('btn.login', 'Přihlásit se')}</span>
          </Link>
          {/* CS / EN: the pressed one is said out loud, not only painted. */}
          <div
            role="group"
            aria-label={t('sidebar.language', 'Jazyk')}
            className="bg-inset flex rounded-lg border border-border p-0.5"
          >
            {(['cs', 'en'] as const).map((code) => (
              <button
                key={code}
                type="button"
                lang={code}
                onClick={() => setLang(code)}
                aria-pressed={lang === code}
                title={code === 'cs' ? 'Čeština' : 'English'}
                className={cn(
                  // 40 px tall in a 44 px group on a phone (touch); the compact 28 px from sm up.
                  'focus-visible:ring-ring figure grid h-10 min-w-10 place-items-center rounded-md px-1.5 text-2xs font-semibold uppercase transition-colors focus-visible:ring-2 focus-visible:outline-none sm:h-7 sm:min-w-8',
                  lang === code ? 'bg-raised text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground'
                )}
              >
                {code.toUpperCase()}
              </button>
            ))}
          </div>
          <button
            type="button"
            onClick={toggle}
            aria-label={themeLabel}
            title={themeLabel}
            className="text-muted-foreground hover:bg-raised hover:text-foreground focus-visible:ring-ring grid size-9 shrink-0 place-items-center rounded-lg border border-border transition-colors focus-visible:ring-2 focus-visible:outline-none max-sm:hidden"
          >
            {theme === 'dark' ? (
              <Moon aria-hidden="true" className="size-4" />
            ) : (
              <Sun aria-hidden="true" className="size-4" />
            )}
          </button>
        </div>
      </div>
    </header>
  );
}
