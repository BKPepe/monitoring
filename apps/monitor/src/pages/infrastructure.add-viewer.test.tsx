// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { TooltipProvider } from '@/components/ui/tooltip';
import { InfrastructurePage } from './infrastructure';

/**
 * The dashboard's first-run link (?add=1) and an old link to a monitor's form
 * (?edit=) open it only for an admin, nobody else could save it, and an empty
 * list tells nobody else to add one. Its own file: the session is a
 * module-level cache, and the admin cases in infrastructure.list.test.tsx
 * would leak into this one.
 */
const json = (body: unknown) =>
  ({
    ok: true,
    status: 200,
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  }) as Response;

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  window.history.pushState({}, '', '/');
});

const SHOP = {
  id: 1,
  name: 'E-shop',
  type: 'web',
  target: '',
  status: 'up',
  category: null,
  lastCheck: '2026-09-23 10:00:00',
};

function renderFor(monitors: object[], query = '') {
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = String(input);
      if (url.includes('action=session'))
        return Promise.resolve(
          json({
            authenticated: true,
            user: { id: 2, username: 'v', email: 'v@x.test', role: 'viewer' },
            csrfToken: 't',
            loginUrl: '',
          })
        );
      return Promise.resolve(json(url.includes('action=monitors') ? { monitors } : {}));
    })
  );
  window.history.pushState({}, '', `/infrastructure${query}`);
  render(
    <LanguageProvider>
      <TooltipProvider>
        <MemoryRouter initialEntries={[`/infrastructure${query}`]}>
          <InfrastructurePage />
        </MemoryRouter>
      </TooltipProvider>
    </LanguageProvider>
  );
}

describe('Infrastruktura u čtenáře', () => {
  it('prázdný seznam neradí přidat monitor, řekne, kdo o něm rozhoduje', async () => {
    renderFor([]);
    await screen.findByText('Které monitory uvidíte, nastaví správce.', {}, { timeout: 3000 });
    expect(screen.queryByText(/Přidejte web/)).toBeNull();
    expect(screen.queryByRole('button', { name: /Přidat nový monitor/ })).toBeNull();
  });

  it.each(['?add=1', '?edit=1'])('formulář neotevře ani odkaz (W1-5 conv-12): %s', async (query) => {
    renderFor([SHOP], query);
    await screen.findByRole('link', { name: /E-shop/ }, { timeout: 3000 });
    // The form of ?edit= opens a moment after the list (infrastructure.tsx).
    await new Promise((resolve) => setTimeout(resolve, 300));
    expect(screen.queryByRole('dialog')).toBeNull();
  });
});
