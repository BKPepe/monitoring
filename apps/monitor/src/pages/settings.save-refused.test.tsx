// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { SettingsPage } from './settings';

/**
 * A refused save used to say so above the first panel, out of sight for
 * whoever pressed the button under the last one, and the labels of the fields
 * belonged to nothing. The session is mocked, as in the other settings tests.
 */
vi.mock('@/api/use-session', () => ({
  useSession: () => ({
    session: { authenticated: true, user: { id: 1, username: 'admin', role: 'admin' }, csrfToken: 't' },
    loading: false,
    isAdmin: true,
  }),
  useLogout: () => ({ logout: () => {}, pending: false, failed: false }),
}));

const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;
const html = (status: number) =>
  ({ ok: status === 200, status, json: () => Promise.reject(new SyntaxError("Unexpected token '<'")) }) as Response;

/** Settings from the server, and `answer` to a save. */
async function openSettings(answer: () => Response, settings: Record<string, string> = {}) {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = String(input);
      if (url.includes('action=get_settings')) return Promise.resolve(json({ settings, envLocked: [] }));
      if (url.includes('action=save_settings')) return Promise.resolve(answer());
      return Promise.resolve(json({}));
    })
  );
  render(
    <LanguageProvider>
      <MemoryRouter>
        <SettingsPage />
      </MemoryRouter>
    </LanguageProvider>
  );
  await screen.findByRole('button', { name: 'Uložit všechna nastavení' });
}

const save = () => fireEvent.click(screen.getByRole('button', { name: 'Uložit všechna nastavení' }));
const comesAfter = (a: Element, b: Element) => Boolean(a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING);

const scrolled = vi.fn();

beforeEach(() => {
  vi.stubGlobal(
    'matchMedia',
    vi.fn(() => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} }))
  );
  // jsdom has no layout, so it has no scrolling either.
  Element.prototype.scrollIntoView = scrolled;
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  scrolled.mockReset();
  delete (Element.prototype as Partial<Element>).scrollIntoView;
});

describe('Nastavení: odmítnuté uložení', () => {
  it('důvod stojí mezi posledním polem a tlačítkem a stránka na něj najede', async () => {
    const reason = 'Kontakt pro soukromí musí být e-mail nebo webová adresa (https://…).';
    await openSettings(() => json({ error: reason, invalidKeys: ['privacy_contact'] }, 400));
    fireEvent.click(screen.getByRole('button', { name: 'Vzhled' }));
    const contact = screen.getByLabelText('Kontakt: e-mail nebo adresa formuláře');
    fireEvent.change(contact, { target: { value: 'jana' } });
    save();

    const alert = await screen.findByRole('alert');
    expect(alert.textContent).toBe(reason);
    expect(comesAfter(contact, alert)).toBe(true);
    expect(comesAfter(alert, screen.getByRole('button', { name: 'Uložit všechna nastavení' }))).toBe(true);
    expect(scrolled).toHaveBeenCalledTimes(1);
    // What was typed stays there to be corrected.
    expect((contact as HTMLInputElement).value).toBe('jana');
  });

  it.each([
    [500, 'HTTP 500'],
    [200, 'Server neposlal čitelnou odpověď (HTTP 200).'],
  ])('stránka hostingu místo odpovědi (%i) není uložení ani chyba parseru', async (status, message) => {
    await openSettings(() => html(status));
    save();
    expect((await screen.findByRole('alert')).textContent).toBe(message);
    expect(screen.queryByRole('button', { name: 'Uloženo!' })).toBeNull();
  });
});

describe('Nastavení: popisky patří k polím', () => {
  /** Labels on screen that lead to no field. */
  const orphans = () =>
    [...document.querySelectorAll('label')].filter((label) => !label.control).map((label) => label.textContent);

  it.each(['Obecné', 'Integrace', 'Vzhled'])('záložka %s', async (tab) => {
    await openSettings(() => json({ success: true }));
    fireEvent.click(screen.getByRole('button', { name: tab }));
    expect(document.querySelectorAll('label').length).toBeGreaterThan(0);
    expect(orphans()).toEqual([]);
  });

  it('záložka Notifikace, každý kanál', async () => {
    await openSettings(() => json({ success: true }), { email_method: 'smtp', sms_gateway_type: 'twilio' });
    fireEvent.click(screen.getByRole('button', { name: 'Notifikace' }));
    const channels = () => [...document.querySelectorAll<HTMLElement>('li > * button[aria-expanded="false"]')];
    const names = channels().map((button) => button.textContent ?? '');
    expect(names.length).toBeGreaterThan(5);
    let seen = 0;
    for (const name of names) {
      const row = channels().find((button) => button.textContent === name);
      if (row) fireEvent.click(row);
      seen += document.querySelectorAll('label').length;
      expect({ name, orphans: orphans() }).toEqual({ name, orphans: [] });
    }
    expect(seen).toBeGreaterThan(names.length);
  });
});
