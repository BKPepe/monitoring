// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { Footer } from '@/components/layout/footer';
import { SubscribePanel } from '@/components/public/subscribe-panel';
import { PrivacyPage } from './privacy';
import { privacyText, type PrivacyNotice } from './privacy-text';
import { PublicStatusPage } from './public-status';
import { LoginForm } from './setup-login';

/**
 * The privacy page says who answers for the data and for how long it is kept.
 *
 * The numbers here are not the real ones on purpose: a limit written into a
 * sentence by hand would keep saying the old one after the clean-up changed.
 */
const NOTICE: PrivacyNotice = {
  operator: 'Jana Nováková, Brno',
  contact: 'soukromi@example.com',
  policyUrl: null,
  keeps: {
    signupIpHours: 3,
    unconfirmedDays: 5,
    logAddressDays: 21,
    logDays: 201,
    auditDays: 61,
    measurementDays: 41,
    programDays: 11,
    speedtestDays: 407,
    diskDays: 733,
    eventDays: 401,
  },
};

const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

let stored: Record<string, string> = {};
beforeEach(() => {
  stored = {};
  vi.stubGlobal('__APP_VERSION__', '0.0.0-test');
  vi.stubGlobal('localStorage', { getItem: (key: string) => stored[key] ?? null, setItem: () => {} });
  vi.stubGlobal(
    'matchMedia',
    vi.fn(() => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} }))
  );
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

function answer(...responses: Response[]) {
  const queue = [...responses];
  vi.stubGlobal(
    'fetch',
    vi.fn(() => Promise.resolve(queue.length > 1 ? (queue.shift() as Response) : queue[0]))
  );
}

function mount(ui: React.ReactElement) {
  return render(
    <LanguageProvider>
      <MemoryRouter>{ui}</MemoryRouter>
    </LanguageProvider>
  );
}

const text = () => (document.body.textContent ?? '').replaceAll('\u00a0', ' ');
const privacyLink = () => screen.queryByRole('link', { name: 'Ochrana soukromí' });

describe('Stránka o soukromí', () => {
  it('uvede provozovatele, kontakt a lhůty, které poslal server', async () => {
    answer(json({ siteTitle: 'Stav sítě', privacy: NOTICE }));
    mount(<PrivacyPage />);

    expect(await screen.findByText('Jana Nováková, Brno')).toBeTruthy();
    expect(screen.getByRole('link', { name: 'soukromi@example.com' }).getAttribute('href')).toBe(
      'mailto:soukromi@example.com'
    );
    for (const limit of [
      '3 hodiny.',
      'se smaže po 5 dnech.',
      'Celá adresa 21 dní',
      'se smaže po 201 dnech.',
      '61 dní, i po smazání účtu.',
      '201 dní, i po smazání účtu.',
      'Měření: 41 dní.',
      'Názvy programů: 11 dní.',
      's oběma adresami: 401 dní.',
    ]) {
      expect(text()).toContain(limit);
    }
    // A number of the running app that got into a sentence by hand.
    for (const real of ['1 hodin', '7 dn', '30 dn', '180 dn', '90 dn', '365 dn'])
      expect(text()).not.toMatch(new RegExp(`\\b${real}`));
    expect(screen.queryByRole('link', { name: 'Úplné zásady provozovatele' })).toBeNull();
    await waitFor(() => expect(document.title).toBe('Ochrana soukromí | Stav sítě'));
  });

  it('kontakt může být stránka s formulářem a vlastní zásady dostanou odkaz', async () => {
    answer(
      json({
        privacy: { ...NOTICE, contact: 'https://example.com/kontakt', policyUrl: 'https://example.com/zasady' },
      })
    );
    mount(<PrivacyPage />);

    const contact = await screen.findByRole('link', { name: 'https://example.com/kontakt' });
    expect(contact.getAttribute('href')).toBe('https://example.com/kontakt');
    expect(screen.getByRole('link', { name: 'Úplné zásady provozovatele' }).getAttribute('href')).toBe(
      'https://example.com/zasady'
    );
  });

  it('bez provozovatele nic neslibuje', async () => {
    answer(json({ siteTitle: 'Stav sítě', privacy: null }));
    mount(<PrivacyPage />);

    expect(await screen.findByText('Provozovatel tuto stránku zatím nevyplnil.')).toBeTruthy();
    expect(text()).not.toContain('Vaše práva');
  });

  it.each([
    ['chyba serveru', json({}, 500)],
    [
      'HTML místo odpovědi',
      {
        ok: true,
        status: 200,
        json: () => Promise.reject(new SyntaxError('Unexpected token <')),
      } as unknown as Response,
    ],
  ])('%s je chyba s tlačítkem, ne „nevyplněno“', async (_name, failure) => {
    answer(failure, json({ privacy: NOTICE }));
    mount(<PrivacyPage />);

    const retry = await screen.findByRole('button', { name: 'Zkusit znovu' });
    expect(text()).not.toContain('zatím nevyplnil');
    fireEvent.click(retry);
    expect(await screen.findByText('Jana Nováková, Brno')).toBeTruthy();
  });

  it('s vypnutou historií programů neslibuje žádné dny', () => {
    const words = JSON.stringify(privacyText('cs', { ...NOTICE.keeps, programDays: 0 }));
    expect(words).toContain('Názvy programů: do dalšího hlášení agenta.');
  });

  it('lhůtu, kterou starší server neposlal, vynechá', () => {
    const { speedtestDays, diskDays, ...older } = NOTICE.keeps;
    const lines = (keeps: PrivacyNotice['keeps']) =>
      privacyText('cs', keeps)
        .sections.find((s) => s.id === 'devices')!
        .items![0].howLong.replaceAll('\u00a0', ' ')
        .split('\n');
    expect(lines(NOTICE.keeps).filter((line) => !lines(older).includes(line))).toEqual([
      `Testy rychlosti: ${speedtestDays} dní.`,
      `Stav disků po dnech: ${diskDays} dní.`,
    ]);
    expect(lines(older).join()).not.toContain('undefined');
  });

  it('řekne, kde jméno účtu zůstane i po jeho smazání', () => {
    // api.php writes it into the messages of an incident and into an announcement,
    // cron.php deletes the announcement eventDays after its end.
    const said = (lang: 'cs' | 'en') =>
      privacyText(lang, NOTICE.keeps)
        .sections.find((s) => s.id === 'account')!
        .items![0].howLong.replaceAll('\u00a0', ' ');
    expect(said('cs')).toMatch(/výpadků, které jste převzali, uzavřeli nebo k nim něco napsali/);
    expect(said('cs')).toMatch(/401 dní po skončení i u oznámení/);
    expect(said('en')).toMatch(/outages you took over, closed or wrote about/);
    // The limit stands before the announcements, at the end it would read as one for all three.
    expect(said('en')).toMatch(/muted and, for 401 days after their end, with the announcements you published\.$/);
  });

  it('obě jazykové verze popisují totéž', () => {
    const shape = (lang: 'cs' | 'en') =>
      privacyText(lang, NOTICE.keeps).sections.map((s) => [
        s.id,
        s.text?.length ?? 0,
        s.items?.map((item) => item.howLong.split('\n').length) ?? [],
        s.list?.length ?? 0,
        s.after?.length ?? 0,
        s.link?.href ?? null,
      ]);
    expect(shape('en')).toEqual(shape('cs'));

    // Every limit the server sends is on the page, in both languages.
    for (const lang of ['cs', 'en'] as const) {
      const words = JSON.stringify(privacyText(lang, NOTICE.keeps)).replaceAll('\u00a0', ' ');
      for (const n of Object.values(NOTICE.keeps)) expect(words).toMatch(new RegExp(`\\b${n} `));
    }
  });
});

describe('Odkazy na stránku o soukromí', () => {
  it('formulář odběru ji odkáže, jen když je vyplněná', () => {
    answer(json({}));
    const { unmount } = mount(<SubscribePanel rssHref="/status/rss.php" />);
    expect(privacyLink()).toBeNull();
    unmount();
    mount(<SubscribePanel rssHref="/status/rss.php" privacy />);
    expect(privacyLink()?.getAttribute('href')).toBe('/privacy');
  });

  it.each([
    ['vyplněná', NOTICE, 2],
    ['prázdná', null, 0],
  ])('veřejná stránka ji odkáže u odběru a v patičce (%s)', async (_name, privacy, links) => {
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) =>
        Promise.resolve(
          String(input).includes('action=ui_config')
            ? json({ siteTitle: 'Stav sítě', privacy })
            : json({ monitors: [] })
        )
      )
    );
    mount(<PublicStatusPage />);
    // The title comes with the same answer.
    await screen.findAllByText(/Stav sítě/);
    expect(screen.queryAllByRole('link', { name: 'Ochrana soukromí' })).toHaveLength(links);
  });

  it('patička aplikace také', () => {
    answer(json({}));
    const { unmount } = mount(<Footer version="0.0.0-test" />);
    expect(privacyLink()).toBeNull();
    unmount();
    mount(<Footer version="0.0.0-test" privacy />);
    expect(privacyLink()?.getAttribute('href')).toBe('/privacy');
  });

  it.each([
    [true, '/privacy'],
    [false, null],
    [undefined, null],
  ])('přihlášení podle action=session (privacy: %s)', async (privacy, href) => {
    answer(json({ authenticated: false, oauthProviders: ['github'], privacy }));
    mount(<LoginForm />);
    // The provider button comes with the same answer, so the link had its chance.
    await screen.findByRole('link', { name: /GitHub/ });
    expect(privacyLink()?.getAttribute('href') ?? null).toBe(href);
  });
});
