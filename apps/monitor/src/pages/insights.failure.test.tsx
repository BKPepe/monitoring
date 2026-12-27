// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { InsightsPage } from './insights';

/**
 * The common check of set A covers /app/insights too: a failed feed is loud,
 * with a retry, and never reads as "nothing to act on" (W1-A, W2-8).
 */
const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

const FAILED = 'Zjištění se nepodařilo načíst. Nevíme, jestli je vše v pořádku.';

function renderPage() {
  return render(
    <LanguageProvider>
      <MemoryRouter>
        <InsightsPage />
      </MemoryRouter>
    </LanguageProvider>
  );
}

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

/** An open page kept its "nothing to do" beside a bell that counted. */
describe('Otevřená Upozornění se ptají každou minutu', () => {
  const found = {
    key: 'router:6:wifi_noise',
    source: 'router',
    kind: 'wifi_noise',
    severity: 'warning',
    monitorId: 6,
    monitorName: 'Turris',
    monitorType: 'openwrt',
    title: 'Rušení na 2,4 GHz',
    detail: null,
    action: null,
    since: null,
    rec: { key: 'wifi_noise', command: null },
  };
  const answer = (findings: unknown[]) => ({
    findings,
    total: findings.length,
    offset: 0,
    counts: { critical: 0, warning: findings.length, info: 0 },
    devices: [],
    monitorsChecked: 3,
    muted: [],
    canMute: true,
    sourceErrors: [],
    insightsCachedAt: null,
    generatedAt: '2026-09-23T10:00:00+02:00',
  });
  const minute = () => act(() => vi.advanceTimersByTimeAsync(60_000).then(() => {}));

  it('nový nález přijde sám, a pod otevřeným oknem se nic nemění', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    let now = json(answer([]));
    const fetchMock = vi.fn((_input: RequestInfo | URL) => Promise.resolve(now));
    vi.stubGlobal('fetch', fetchMock);
    try {
      renderPage();
      expect(await screen.findByText('Nic k řešení - žádné zjištění.')).toBeTruthy();
      now = json(answer([found]));
      await minute();
      expect(await screen.findByText('Rušení na 2,4 GHz')).toBeTruthy();
      expect(screen.queryByText('Nic k řešení - žádné zjištění.')).toBeNull();

      // A failed answer would replace the list, and the reason half written in the dialog with it.
      fireEvent.click(screen.getByRole('button', { name: /Ztlumit/ }));
      const reason = await screen.findByRole<HTMLInputElement>('textbox');
      fireEvent.change(reason, { target: { value: 'soused' } });
      now = json({ error: 'findings_unavailable' }, 500);
      await minute();
      expect(fetchMock).toHaveBeenCalledTimes(2);
      expect(screen.getByRole<HTMLInputElement>('textbox').value).toBe('soused');
    } finally {
      vi.useRealTimers();
    }
  });
});

describe('Zjištění: selhání není „vše v pořádku“ (W1-A, W2-8)', () => {
  it('findings vrací 500: chyba s opakováním, žádné „nic k řešení“; opakování načte seznam', async () => {
    let up = false;
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) =>
        Promise.resolve(
          String(input).includes('action=findings') && up
            ? json({
                findings: [],
                total: 0,
                offset: 0,
                counts: { critical: 0, warning: 0, info: 0 },
                devices: [],
                monitorsChecked: 3,
                muted: [],
                canMute: false,
                sourceErrors: [],
                insightsCachedAt: null,
                generatedAt: '2026-09-23T10:00:00+02:00',
              })
            : json({ error: 'findings_unavailable', message: 'x' }, 500)
        )
      )
    );
    renderPage();

    const error = await screen.findByText(FAILED);
    expect(screen.queryByText(/Nic k řešení/)).toBeNull();

    up = true;
    fireEvent.click(
      within(error.closest('[role="alert"]') as HTMLElement).getByRole('button', { name: 'Zkusit znovu' })
    );
    expect(await screen.findByText('Nic k řešení - žádné zjištění.')).toBeTruthy();
    expect(screen.queryByText(FAILED)).toBeNull();
  });
});
