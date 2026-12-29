// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { TooltipProvider } from '@/components/ui/tooltip';

vi.mock('@/components/charts/metric-chart', () => ({ MetricChart: () => <div data-testid="chart" /> }));

import { AssetDetailPage } from './asset-detail';

/**
 * A failed action=events left the list empty, and the card then claimed that no
 * check had ever run. That is what an empty answer means, not a failed one.
 */
const SLOW = { timeout: 15_000 };
const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

const web = {
  id: 6,
  name: 'Web',
  type: 'web',
  target: 'https://example.test',
  status: 'up',
  category: 'Weby',
  assetId: 6,
  lastCheck: '2026-09-23T11:59:00Z',
  lastStatusChange: '2026-09-22T12:00:00Z',
  details: {},
};

let events: () => Response | Promise<Response> = () => json({ events: [] });
let insights: () => Response = () => json({});
let monitor: Record<string, unknown> = web;

beforeEach(() => {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = String(input);
      if (url.includes('action=monitors')) return Promise.resolve(json({ monitors: [monitor] }));
      if (url.includes('action=events')) return Promise.resolve(events());
      if (url.includes('action=monitor_insights')) return Promise.resolve(insights());
      return Promise.resolve(json({}));
    })
  );
  vi.stubGlobal(
    'matchMedia',
    vi.fn((query: string) => ({
      matches: false,
      media: query,
      addEventListener: () => {},
      removeEventListener: () => {},
    }))
  );
  vi.stubGlobal(
    'ResizeObserver',
    class {
      observe() {}
      unobserve() {}
      disconnect() {}
    }
  );
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  monitor = web;
});

function show() {
  render(
    <LanguageProvider>
      <TooltipProvider>
        <MemoryRouter initialEntries={['/infrastructure/6']}>
          <Routes>
            <Route path="/infrastructure/:id" element={<AssetDetailPage />} />
          </Routes>
        </MemoryRouter>
      </TooltipProvider>
    </LanguageProvider>
  );
}

describe('Detail: poslední kontroly', () => {
  it.each([
    ['refused', () => json({ error: 'database_unavailable' }, 500)],
    ['answered without a list', () => json({})],
  ])(
    'požadavek %s: řekne, že historie chybí',
    async (_name, answer) => {
      events = answer;
      show();
      expect(await screen.findByText('Historii kontrol se nepodařilo načíst.', undefined, SLOW)).toBeTruthy();
      expect(screen.queryByText('Zatím neproběhla žádná kontrola.')).toBeNull();
    },
    20_000
  );

  it('dokud se načítají, netvrdí se, že žádná kontrola neproběhla', async () => {
    let answer: (value: Response) => void = () => {};
    events = () => new Promise<Response>((resolve) => (answer = resolve));
    show();
    expect(await screen.findByText('Načítám protokol kontrol…', undefined, SLOW)).toBeTruthy();
    expect(screen.queryByText('Zatím neproběhla žádná kontrola.')).toBeNull();
    answer(json({ events: [] }));
    expect(await screen.findByText('Zatím neproběhla žádná kontrola.')).toBeTruthy();
  }, 20_000);

  it('prázdná odpověď opravdu znamená, že kontrola neproběhla', async () => {
    events = () => json({ events: [] });
    show();
    expect(await screen.findByText('Zatím neproběhla žádná kontrola.', undefined, SLOW)).toBeTruthy();
    expect(screen.queryByText('Historii kontrol se nepodařilo načíst.')).toBeNull();
  }, 20_000);
});

describe('Detail: poslední kontrola', () => {
  it('monitor bez jediné kontroly netvrdí „Před chvílí“', async () => {
    monitor = { ...web, lastCheck: null };
    show();
    expect(await screen.findByText('Zatím nebyl zkontrolován', undefined, SLOW)).toBeTruthy();
    expect(screen.queryByText('Před chvílí')).toBeNull();
  }, 20_000);
});

describe('Detail: záložka Události', () => {
  const verdict = (timeline: object[]) => () => json({ summary: 'Web běží.', tips: [], timeline });
  const outage = {
    type: 'status_changed_down',
    description: 'HTTP 502',
    at: '2026-09-23 11:00:00',
    atIso: '2026-09-23T11:00:00+02:00',
    relative: 'x',
  };
  const open = async () => {
    show();
    fireEvent.mouseDown(await screen.findByRole('tab', { name: /Události/ }, SLOW));
  };

  it('když se události nenačtou, řekne to a zkusí to znovu', async () => {
    insights = () => json({ error: 'database_unavailable' }, 500);
    await open();
    const alert = await screen.findByText('Poslední události se nepodařilo načíst.', undefined, SLOW);
    insights = verdict([outage]);
    fireEvent.click(within(alert.closest('[role="alert"]') as HTMLElement).getByRole('button'));
    expect(await screen.findByText('Výpadek služby', undefined, SLOW)).toBeTruthy();
    expect(screen.queryByText('Poslední události se nepodařilo načíst.')).toBeNull();
  }, 20_000);

  it('načtené události o ničem takovém nemluví', async () => {
    insights = verdict([outage]);
    await open();
    expect(await screen.findByText('Výpadek služby', undefined, SLOW)).toBeTruthy();
    expect(screen.queryByText('Poslední události se nepodařilo načíst.')).toBeNull();
  }, 20_000);
});
