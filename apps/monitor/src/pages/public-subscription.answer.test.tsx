// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { SubscribePanel } from '@/components/public/subscribe-panel';
import { SubscribeConfirmPage } from './subscribe-confirm';
import { UnsubscribePage } from './unsubscribe';

/**
 * A step of the public subscription is done only when api.php says so.
 *
 * All three screens read the answer with `.json().catch(() => ({}))`. A
 * hosting's own page with HTTP 200 (maintenance, a web server error) then had
 * no `error`, and the visitor read "unsubscribed" or "confirmed" while nothing
 * had changed. Found in an outside review in December 2026.
 */
const html = () =>
  ({
    ok: true,
    status: 200,
    json: () => Promise.reject(new SyntaxError('Unexpected token <')),
  }) as unknown as Response;
const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

function answer(res: Response) {
  const fetchMock = vi.fn((_input: RequestInfo | URL, _init?: RequestInit) => Promise.resolve(res));
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

function renderAt(path: string, ui: React.ReactElement) {
  return render(
    <LanguageProvider>
      <MemoryRouter initialEntries={[path]}>{ui}</MemoryRouter>
    </LanguageProvider>
  );
}

describe('Veřejný odběr: úspěch jen s odpovědí API', () => {
  it('odhlášení s HTML stránkou místo odpovědi hlásí chybu, ne zrušený odběr', async () => {
    answer(html());
    renderAt('/unsubscribe?token=abc', <UnsubscribePage />);
    fireEvent.click(screen.getByRole('button', { name: 'Odhlásit odběr' }));

    expect(await screen.findByText(/Server neposlal čitelnou odpověď/)).toBeTruthy();
    expect(screen.queryByText(/Odběr je zrušený/)).toBeNull();
    expect(screen.getByRole('button', { name: 'Odhlásit odběr' })).toBeTruthy();
  });

  it('potvrzení s HTML stránkou místo odpovědi hlásí chybu, ne potvrzený odběr', async () => {
    answer(html());
    renderAt('/subscribe-confirm?token=abc', <SubscribeConfirmPage />);
    fireEvent.click(screen.getByRole('button', { name: 'Potvrdit odběr' }));

    expect(await screen.findByText(/Server neposlal čitelnou odpověď/)).toBeTruthy();
    expect(screen.queryByText(/Odběr je potvrzený/)).toBeNull();
  });

  it('přihlášení k odběru s HTML stránkou nechá formulář a ukáže chybu', async () => {
    answer(html());
    renderAt('/public', <SubscribePanel rssHref="/status/rss.php" />);
    fireEvent.change(screen.getByRole('textbox'), { target: { value: 'test@example.invalid' } });
    fireEvent.click(screen.getByRole('button', { name: 'Odebírat' }));

    expect(await screen.findByText(/Server neposlal čitelnou odpověď/)).toBeTruthy();
    expect(screen.queryByText(/Žádost jsme přijali/)).toBeNull();
  });

  it('výslovné success: true odhlášení dokončí', async () => {
    const fetchMock = answer(json({ success: true }));
    renderAt('/unsubscribe?token=abc', <UnsubscribePage />);
    fireEvent.click(screen.getByRole('button', { name: 'Odhlásit odběr' }));

    expect(await screen.findByText(/Odběr je zrušený/)).toBeTruthy();
    expect(String(fetchMock.mock.calls[0][0])).toBe('/status/api.php?action=public_unsubscribe');
  });
});
