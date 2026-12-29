// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { RegionsPanel } from './regions-panel';

/**
 * One failed check among 20 001 is 99.995 %; toFixed(2) printed the place's
 * success rate as "100.00 %" beside "1 selhání".
 */
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Měřicí místa: úspěšnost s jediným selháním', () => {
  it('jedna selhaná kontrola z 20 001 je 99.99 %, ne 100.00 %', async () => {
    const region = {
      location: 'Praha',
      checks: 20001,
      upChecks: 20000,
      downChecks: 1,
      successRate: (20000 / 20001) * 100,
      avgResponseMs: 120,
      monitors: 1,
      lastSeen: null,
    };
    vi.stubGlobal(
      'fetch',
      vi.fn(() =>
        Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ regions: [region] }) } as Response)
      )
    );
    render(
      <LanguageProvider>
        <RegionsPanel />
      </LanguageProvider>
    );

    expect(await screen.findByText('99,99 %')).toBeTruthy();
    expect(screen.queryByText('100,00 %')).toBeNull();
  });

  it('odpověď bez seznamu míst je chyba s opakováním, ne věčné načítání', async () => {
    let body: unknown = {};
    vi.stubGlobal(
      'fetch',
      vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) } as Response))
    );
    render(
      <LanguageProvider>
        <RegionsPanel />
      </LanguageProvider>
    );
    expect(await screen.findByText('Přehled měřicích míst se nepodařilo načíst.')).toBeTruthy();
    expect(screen.queryByText('Načítám…')).toBeNull();
    body = { regions: [] };
    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
    expect(await screen.findByText('Za posledních 7 dní neproběhla žádná kontrola.')).toBeTruthy();
  });

  it('chyba z minula zmizí, jakmile další odpověď projde', async () => {
    let ok = false;
    vi.stubGlobal(
      'fetch',
      vi.fn(() =>
        Promise.resolve({ ok, status: ok ? 200 : 500, json: () => Promise.resolve({ regions: [] }) } as Response)
      )
    );
    const at = (refreshKey: number) => (
      <LanguageProvider>
        <RegionsPanel refreshKey={refreshKey} />
      </LanguageProvider>
    );
    const { rerender } = render(at(0));
    expect(await screen.findByText('Přehled měřicích míst se nepodařilo načíst.')).toBeTruthy();
    ok = true;
    rerender(at(1));
    expect(await screen.findByText('Za posledních 7 dní neproběhla žádná kontrola.')).toBeTruthy();
    expect(screen.queryByText('Přehled měřicích míst se nepodařilo načíst.')).toBeNull();
  });
});

/** The chart of a response holds the checks from the hosting, the other places stand under it. */
describe('Měřicí místa jednoho monitoru', () => {
  const place = (location: string, avgResponseMs: number) => ({
    location,
    checks: 10,
    upChecks: 10,
    downChecks: 0,
    successRate: 100,
    avgResponseMs,
    monitors: 1,
    lastSeen: null,
  });
  const open = (answer: { status: number; body: unknown }) => {
    const fetched = vi.fn((url: string) =>
      Promise.resolve(new Response(JSON.stringify(answer.body), { status: url ? answer.status : 404 }))
    );
    vi.stubGlobal('fetch', fetched);
    const { container } = render(
      <LanguageProvider>
        <RegionsPanel monitorId={7} />
      </LanguageProvider>
    );
    return { fetched, container };
  };

  it('ukáže každé místo s jeho odezvou a zeptá se jen na tenhle monitor', async () => {
    const { fetched } = open({
      status: 200,
      body: { monitorId: 7, regions: [place('Praha, CZ', 45), place('Tokio, JP', 300)] },
    });
    expect(await screen.findByText('300 ms')).toBeTruthy();
    expect(screen.getByText('45 ms')).toBeTruthy();
    expect(screen.getByText(/^Graf a čísla nahoře jsou z místa, kde běží monitoring\./)).toBeTruthy();
    expect(screen.queryByText(/1 monitor/)).toBeNull();
    expect(fetched.mock.calls.map(([url]) => url)).toEqual(['/status/api.php?action=regions&days=7&monitor_id=7']);
  });

  it.each([
    ['s jediným místem není co srovnávat', { monitorId: 7, regions: [place('Praha, CZ', 45)] }],
    ['starší server odpoví místy všech monitorů', { regions: [place('Praha, CZ', 45), place('Tokio, JP', 300)] }],
  ])('%s, takže tam panel není', async (_, body) => {
    const { fetched, container } = open({ status: 200, body });
    await vi.waitFor(() => expect(fetched).toHaveBeenCalled());
    await new Promise((done) => setTimeout(done, 0));
    expect(container.textContent).toBe('');
  });

  it('nenačtená místa se neztratí mlčky', async () => {
    open({ status: 500, body: {} });
    expect(await screen.findByText('Přehled měřicích míst se nepodařilo načíst.')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Zkusit znovu' })).toBeTruthy();
  });
});
