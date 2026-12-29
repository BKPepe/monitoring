import { experimental_AstroContainer as AstroContainer } from 'astro/container';
import { afterEach, describe, expect, it, vi } from 'vitest';

// The owner fills these in as repository variables, and one that is not set
// reaches the build as an empty string.
const NOBODY = { SITE_OPERATOR: '', SITE_CONTACT: '', SITE_ANALYTICS_TOKEN: '' };
const OPERATOR = { ...NOBODY, SITE_OPERATOR: 'Jan Novák', SITE_CONTACT: 'jan@example.com' };
const COUNTED = { ...OPERATOR, SITE_ANALYTICS_TOKEN: 'not-a-real-token' };

const NOTHING_FROM_OUTSIDE = /no third-party requests|nothing from third parties|(nenačítá od|požadavky na) třetí/i;

function fill(env: typeof NOBODY) {
  vi.resetModules();
  for (const [name, value] of Object.entries(env)) vi.stubEnv(name, value);
}

async function policy(env: typeof NOBODY) {
  fill(env);
  const { default: config } = await import('../../astro.config.mjs');
  const csp = config.security?.csp;
  if (typeof csp !== 'object') throw new Error('the site has no CSP');
  return {
    script: (csp.scriptDirective?.resources ?? []).map(String),
    connect: (csp.directives ?? []).find((d) => d.startsWith('connect-src')),
  };
}

async function words(env: typeof NOBODY) {
  fill(env);
  const { dicts } = await import('../i18n');
  return { en: JSON.stringify(dicts.en), cs: JSON.stringify(dicts.cs) };
}

type Page = Parameters<AstroContainer['renderToString']>[0];

async function rendered(page: Page, path: string) {
  const container = await AstroContainer.create();
  return container.renderToString(page, {
    partial: false,
    request: new Request(`https://monitoring.bloodkings.eu${path}`),
  });
}

/** The whole page as a visitor gets it, or null while the site has none. */
async function privacyPage(env: typeof NOBODY, lang: 'en' | 'cs') {
  fill(env);
  const page = lang === 'en' ? await import('../pages/[privacy].astro') : await import('../pages/cs/[privacy].astro');
  if (page.getStaticPaths().length === 0) return null;
  return rendered(page.default, lang === 'en' ? '/privacy/' : '/cs/privacy/');
}

/** The documentation, the one page that says where the data go. */
async function docsPages(env: typeof NOBODY) {
  fill(env);
  return {
    en: await rendered((await import('../pages/docs.astro')).default, '/docs/'),
    cs: await rendered((await import('../pages/cs/docs.astro')).default, '/cs/docs/'),
  };
}

afterEach(() => {
  vi.unstubAllEnvs();
  vi.resetModules();
});

describe('co na webu vyplňuje jen provozovatel', () => {
  it('bez jména a kontaktu stránka o soukromí není, ani když je jen jedno z nich', async () => {
    expect(await privacyPage(NOBODY, 'en')).toBeNull();
    expect(await privacyPage({ ...NOBODY, SITE_OPERATOR: 'Jan Novák' }, 'cs')).toBeNull();
    expect(await privacyPage({ ...NOBODY, SITE_CONTACT: 'jan@example.com' }, 'cs')).toBeNull();
  });

  it('s nimi je stránka v obou jazycích, jmenuje je a patička na ni odkazuje', async () => {
    for (const [lang, path] of [
      ['en', '/privacy/'],
      ['cs', '/cs/privacy/'],
    ] as const) {
      const html = await privacyPage(OPERATOR, lang);
      expect(html).toContain('Jan Novák');
      expect(html).toContain('href="mailto:jan@example.com"');
      expect(html).toContain(`href="${path}"`);
    }
  });

  // A contact can be a web form as well, and mailto:https://... leads nowhere.
  it('kontakt, který je adresa webu, je obyčejný odkaz', async () => {
    const html = await privacyPage({ ...OPERATOR, SITE_CONTACT: 'https://example.com/contact' }, 'en');
    expect(html).toContain('href="https://example.com/contact"');
    expect(html).not.toContain('mailto:');
  });
});

describe('počítadlo návštěv', () => {
  it('bez tokenu není ve stránce, v CSP ani v textu o soukromí', async () => {
    expect(await policy(OPERATOR)).toEqual({ script: [], connect: "connect-src 'self' https://api.bloodkings.eu" });
    expect(await privacyPage(OPERATOR, 'en')).not.toMatch(/cloudflareinsights|Web Analytics/);
    expect(await privacyPage(OPERATOR, 'cs')).not.toMatch(/cloudflareinsights|Web Analytics/);
  });

  it('s tokenem ho CSP pustí a vlastní skripty webu taky', async () => {
    expect(await policy(COUNTED)).toEqual({
      script: ["'self'", 'https://static.cloudflareinsights.com/beacon.min.js'],
      connect: "connect-src 'self' https://api.bloodkings.eu https://cloudflareinsights.com",
    });
  });

  it('s tokenem je ve stránce jednou, mimo Rocket Loader, a stránka o něm píše', async () => {
    for (const lang of ['en', 'cs'] as const) {
      const html = (await privacyPage(COUNTED, lang)) ?? '';
      const tags = html.match(/<script\b[^>]*cloudflareinsights[^>]*>/g) ?? [];
      expect(tags).toHaveLength(1);
      const [tag = ''] = tags;
      expect(tag).toContain('data-cfasync="false"');
      const beacon = /data-cf-beacon="([^"]*)"/.exec(tag)?.[1].replace(/&(quot|#34);/g, '"') ?? '';
      expect(JSON.parse(beacon)).toEqual({ token: 'not-a-real-token' });
      expect(html).toContain('Cloudflare Web Analytics');
    }
  });

  it('že web nic nenačítá odjinud, tvrdí jen bez něj', async () => {
    const without = await words(OPERATOR);
    expect(without.en).toMatch(NOTHING_FROM_OUTSIDE);
    expect(without.cs).toMatch(NOTHING_FROM_OUTSIDE);
    const counted = await words(COUNTED);
    expect(counted.en).not.toMatch(NOTHING_FROM_OUTSIDE);
    expect(counted.cs).not.toMatch(NOTHING_FROM_OUTSIDE);
    expect(counted.en).toContain('visit counter of Cloudflare');
    expect(counted.cs).toContain('počítadlo návštěv od Cloudflare');
  });

  it('a dokumentace to opravdu ukáže', async () => {
    const without = await docsPages(OPERATOR);
    expect(without.en).toMatch(NOTHING_FROM_OUTSIDE);
    expect(without.cs).toMatch(NOTHING_FROM_OUTSIDE);
    const counted = await docsPages(COUNTED);
    expect(counted.en).toContain('visit counter of Cloudflare');
    expect(counted.cs).toContain('počítadlo návštěv od Cloudflare');
  });

  it('celý úryvek z Cloudflaru místo tokenu web nesestaví', async () => {
    fill({ ...COUNTED, SITE_ANALYTICS_TOKEN: `data-cf-beacon='{"token": "not-a-real-token"}'` });
    await expect(import('./site-facts.js')).rejects.toThrow(/token alone/);
  });

  it('bez stránky, která ho jmenuje, se web nesestaví', async () => {
    fill({ ...NOBODY, SITE_ANALYTICS_TOKEN: 'not-a-real-token' });
    await expect(import('./site-facts.js')).rejects.toThrow(/privacy page/);
  });
});
