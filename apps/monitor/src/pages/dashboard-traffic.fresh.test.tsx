// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import DashboardTraffic from './dashboard-traffic';

/**
 * "Odezva WAN" sat next to "Aktuální" without its freshness check: a
 * router silent for hours still showed its last gateway echo as now (R66).
 */
vi.mock('@/components/charts/metric-chart', () => ({ MetricChart: () => null }));

function renderWith(lastSampleAgoMin: number) {
  const nowS = Math.floor(Date.now() / 1000);
  const points = [3, 2, 1, 0].map((i) => [nowS - (lastSampleAgoMin + i) * 60, 1200]);
  vi.stubGlobal(
    'fetch',
    vi.fn(() =>
      Promise.resolve({
        ok: true,
        status: 200,
        json: () => Promise.resolve({ points, label: 'Provoz', unit: 'KB/s' }),
      } as Response)
    )
  );
  return render(
    <LanguageProvider>
      <DashboardTraffic source={{ id: 7, name: 'Router', metric: 'net' }} gatewayLatencyMs={12} />
    </LanguageProvider>
  );
}

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Odezva WAN jen z čerstvého měření (R66)', () => {
  it('čerstvý provoz: odezva se ukáže', async () => {
    renderWith(0);
    expect(await screen.findByText('12')).toBeTruthy();
  });

  it('router mlčí dvě hodiny: odezva ne, jako u aktuální hodnoty', async () => {
    renderWith(120);
    expect((await screen.findAllByText('bez čerstvého měření')).length).toBe(2);
    expect(screen.queryByText('12')).toBeNull();
  });

  it('pár minut staré měření řekne čas, jako živé se netváří', async () => {
    renderWith(6);
    expect(await screen.findByText(/^naměřeno v \d+:\d\d$/)).toBeTruthy();
    expect(screen.queryByText('Živě')).toBeNull();
    expect(screen.queryByText('bez čerstvého měření')).toBeNull();
  });
});

/** The card asked once: three minutes later it said "no fresh sample" about a router that was fine. */
describe('Otevřená karta se ptá znovu', () => {
  let answer: () => Promise<Response>;
  /** 800 KB/s reads 6,6 Mbit/s, 900 reads 7,4 and 700 reads 5,7. */
  const series = (kbps: number) => {
    const nowS = Math.floor(Date.now() / 1000);
    const points = [3, 2, 1, 0].map((i) => [nowS - i * 60, kbps]);
    return {
      ok: true,
      status: 200,
      json: () => Promise.resolve({ points, label: 'Provoz', unit: 'KB/s' }),
    } as Response;
  };
  const failed = { ok: false, status: 500, json: () => Promise.resolve({ error: 'x' }) } as Response;
  const asked = () => vi.mocked(fetch).mock.calls.map(([url]) => /period=(\w+)/.exec(String(url))?.[1]);
  const at = (minuteKey: number, historyKey: number) => (
    <LanguageProvider>
      <DashboardTraffic
        source={{ id: 7, name: 'Router', metric: 'net' }}
        gatewayLatencyMs={12}
        minuteKey={minuteKey}
        historyKey={historyKey}
      />
    </LanguageProvider>
  );
  const open = async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(() => answer())
    );
    answer = () => Promise.resolve(series(800));
    const page = render(at(0, 0));
    await screen.findAllByText('6,6');
    return page;
  };

  it('den každou minutu, a starý průběh zůstane, dokud nepřijde nový', async () => {
    const { rerender, container } = await open();
    let arrive: (r: Response) => void = () => {};
    answer = () => new Promise((resolve) => (arrive = resolve));
    rerender(at(1, 0));
    expect(asked()).toEqual(['24h', '24h']);
    expect(container.querySelector('[aria-busy]')).toBeNull();
    expect(screen.getAllByText('6,6').length).toBeGreaterThan(0);
    await act(async () => arrive(series(900)));
    expect((await screen.findAllByText('7,4')).length).toBeGreaterThan(0);
    expect(screen.queryByText('6,6')).toBeNull();
  });

  it('týden jen s desetiminutovým klíčem', async () => {
    const { rerender } = await open();
    fireEvent.click(screen.getAllByRole('button', { name: '7d' })[0]);
    await waitFor(() => expect(asked()).toEqual(['24h', '7d']));
    rerender(at(1, 0));
    expect(asked()).toEqual(['24h', '7d']);
    rerender(at(1, 1));
    expect(asked()).toEqual(['24h', '7d', '7d']);
  });

  it('nepovedené obnovení nechá, co je na stránce, první selhání řekne a dá zkusit znovu', async () => {
    const { rerender } = await open();
    answer = () => Promise.resolve(failed);
    rerender(at(1, 0));
    await act(() => new Promise((resolve) => setTimeout(resolve, 0)));
    expect(screen.getAllByText('6,6').length).toBeGreaterThan(0);
    expect(screen.queryByRole('alert')).toBeNull();

    cleanup();
    render(at(0, 0));
    expect((await screen.findByRole('alert')).textContent).toContain('Průběh se nepodařilo načíst');
    answer = () => Promise.resolve(series(700));
    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
    expect((await screen.findAllByText('5,7')).length).toBeGreaterThan(0);
  });
});
