import * as React from 'react';
import { Link } from 'react-router';
import { ArrowLeft } from 'lucide-react';
import { apiBody } from '@/api/app-api';
import { PublicHeader, PublicThemeLink } from '@/components/public/public-header';
import { Panel } from '@/components/ui/panel';
import { EmptyState, ErrorState, LoadingState } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';
import { applyAccent } from '@/lib/accent-color';
import { versionCommitUrl } from '@/lib/version';
import { privacyText, type PrivacyItem, type PrivacyNotice, type PrivacySection } from './privacy-text';

/** The parts of ui_config this page prints. */
interface PrivacyConfig {
  siteTitle?: string;
  customLogoUrl?: string;
  portalUrl?: string;
  accentColor?: string | null;
  privacy?: PrivacyNotice | null;
}

const linkCls = 'text-link break-words underline-offset-4 hover:underline';
// A link alone on its line gets a finger's height on a phone.
const ownLineLinkCls = `${linkCls} max-sm:inline-flex max-sm:min-h-11 max-sm:items-center`;

/**
 * What the app stores about people, for how long, and who answers for it.
 *
 * Public, outside the AppShell, like the status page and the subscription
 * links that lead here. The operator and the contact come from the settings.
 * Without them there is nobody to name, so nothing links here and the page
 * says that instead of describing data nobody is responsible for.
 */
export function PrivacyPage() {
  const { t } = useLanguage();
  const [config, setConfig] = React.useState<PrivacyConfig | null>(null);
  const [failed, setFailed] = React.useState(false);

  const load = React.useCallback(() => {
    fetch('/status/api.php?action=ui_config')
      .then(async (res) => {
        if (!res.ok) throw new Error(String(res.status));
        return (await apiBody(res)) as PrivacyConfig;
      })
      .then((answer) => {
        applyAccent(answer.accentColor);
        setConfig(answer);
        setFailed(false);
      })
      .catch(() => setFailed(true));
  }, []);
  React.useEffect(load, [load]);

  const title = t('privacy.title', 'Ochrana soukromí');
  const notice = config?.privacy ?? null;

  return (
    <div className="bg-background text-foreground min-h-screen">
      <title>{config?.siteTitle ? `${title} | ${config.siteTitle}` : title}</title>
      <PublicHeader
        siteTitle={config?.siteTitle ?? null}
        logoUrl={config?.customLogoUrl ?? ''}
        portalUrl={config?.portalUrl ?? ''}
      />
      <main className="mx-auto max-w-3xl space-y-4 px-4 pt-4 pb-10 sm:space-y-5 sm:px-6 sm:pt-6">
        <Link
          to="/public"
          className="text-muted-foreground hover:text-foreground focus-visible:ring-ring -ml-2 inline-flex h-9 items-center gap-1.5 rounded-lg px-2 text-sm transition-colors focus-visible:ring-2 focus-visible:outline-none max-sm:h-11"
        >
          <ArrowLeft aria-hidden="true" className="size-4" />
          {t('public.title', 'Stav služeb')}
        </Link>
        {notice ? (
          <Notice notice={notice} title={title} />
        ) : (
          <>
            <h1 className="text-2xl font-bold tracking-tight">{title}</h1>
            {failed ? (
              <ErrorState message={t('routes.load_failed_title', 'Stránku se nepodařilo načíst')} onRetry={load} />
            ) : config ? (
              <EmptyState boxed title={t('privacy.missing', 'Provozovatel tuto stránku zatím nevyplnil.')} />
            ) : (
              <LoadingState label={t('shell.loading_page', 'Načítám stránku…')} />
            )}
          </>
        )}
        <PublicThemeLink />
      </main>
    </div>
  );
}

function Notice({ notice, title }: { notice: PrivacyNotice; title: string }) {
  const { lang } = useLanguage();
  const text = privacyText(lang, notice.keeps);
  const isMail = !/^https?:\/\//i.test(notice.contact);
  return (
    <>
      <div className="space-y-2 pb-1">
        <h1 className="text-2xl font-bold tracking-tight">{title}</h1>
        <p className="text-muted-foreground text-sm leading-relaxed">{text.lead}</p>
      </div>

      <Panel title={text.who.title} bodyClassName="space-y-3 text-sm leading-relaxed">
        <dl className="space-y-2">
          <Row label={text.who.operator}>
            <span className="font-medium break-words">{notice.operator}</span>
          </Row>
          <Row label={text.who.contact}>
            <a href={isMail ? `mailto:${notice.contact}` : notice.contact} className={ownLineLinkCls}>
              {notice.contact}
            </a>
          </Row>
        </dl>
        <p>{text.who.text}</p>
        {notice.policyUrl && (
          <p>
            <a href={notice.policyUrl} className={ownLineLinkCls}>
              {text.who.policy}
            </a>
          </p>
        )}
      </Panel>

      {text.sections.map((section) => (
        <Section key={section.id} section={section} labels={text} />
      ))}

      <p className="text-muted-foreground text-xs">
        {text.version}{' '}
        <a href={versionCommitUrl(__APP_VERSION__)} className={linkCls}>
          v{__APP_VERSION__}
        </a>
      </p>
    </>
  );
}

type Labels = { why: string; ground: string; howLong: string };

function Section({ section, labels }: { section: PrivacySection; labels: Labels }) {
  return (
    <Panel title={section.title} bodyClassName="space-y-3 text-sm leading-relaxed">
      {section.text?.map((p) => (
        <p key={p}>{p}</p>
      ))}
      {section.items && (
        <ul className="divide-y divide-border border-t border-border">
          {section.items.map((item) => (
            <li key={item.what} className="space-y-2 py-4 last:pb-0">
              <Item item={item} labels={labels} />
            </li>
          ))}
        </ul>
      )}
      {section.list && (
        <ul className="list-disc space-y-1.5 pl-5">
          {section.list.map((entry) => (
            <li key={entry}>{entry}</li>
          ))}
        </ul>
      )}
      {section.after?.map((p) => (
        <p key={p}>{p}</p>
      ))}
      {section.link && (
        <p>
          <a href={section.link.href} className={ownLineLinkCls}>
            {section.link.label}
          </a>
        </p>
      )}
    </Panel>
  );
}

function Item({ item, labels }: { item: PrivacyItem; labels: Labels }) {
  return (
    <>
      <p className="font-medium">{item.what}</p>
      <dl className="space-y-2 sm:space-y-1.5">
        <Row label={labels.why}>{item.why}</Row>
        <Row label={labels.ground}>{item.ground}</Row>
        <Row label={labels.howLong}>{item.howLong}</Row>
      </dl>
    </>
  );
}

/** A label and its value: side by side, on a phone one under the other. */
function Row({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="gap-x-4 sm:grid sm:grid-cols-[7.5rem_minmax(0,1fr)]">
      <dt className="text-muted-foreground max-sm:text-xs">{label}</dt>
      <dd className="min-w-0 whitespace-pre-line">{children}</dd>
    </div>
  );
}
