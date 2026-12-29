// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { TooltipProvider } from '@/components/ui/tooltip';
import { ReportsPage } from './reports';

/**
 * The report of a calendar month. The server is in January 2027 and knows the
 * days since November 2026. The browser's clock is years ahead: which months
 * there are is not for it to say.
 */
const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

const DAYS: Record<string, [string, string, number]> = {
  '2026-11': ['2026-11-01', '2026-11-30', 30],
  '2026-12': ['2026-12-01', '2026-12-31', 31],
  '2027-01': ['2027-01-01', '2027-01-09', 9],
};

const row = (extra: Record<string, unknown> = {}) => ({
  id: 3,
  name: 'E-shop',
  target: 'https://shop.example.test',
  type: 'web',
  currentStatus: 'down',
  uptimePercent: 99.2,
  outageMinutes: 40,
  totalChecks: 900,
  measuredMinutes: 43_080,
  budgetMinutes: 43,
  incidentCount: 1,
  since: '2026-08-01',
  approxDays: 0,
  lastOutage: null,
  mttrSec: null,
  p50Ms: 80,
  p95Ms: 120,
  p99Ms: 300,
  lastStatusChange: null,
  ...extra,
});

let asked: string[];
let monitors: Record<string, unknown>[];
let refuse: string | null;
let months: Record<string, string>;
let strips: (month: string | null) => Promise<Response>;

const report = (url: URL) => {
  const month = url.searchParams.get('month');
  const days = Number(url.searchParams.get('days'));
  const [from, to, length] = month
    ? DAYS[month]
    : [days === 30 ? '2026-12-11' : days === 90 ? '2026-10-12' : '2026-01-10', '2027-01-09', days];
  return {
    slaGoal: 99.9,
    overallUptime: 99.2,
    totalOutageMinutes: 40,
    overallMttrSec: null,
    days: length,
    month,
    windowStart: from,
    windowEnd: to,
    since: from,
    percentileDays: month && month !== '2027-01' ? 0 : Math.min(length, 30),
    siteTitle: 'Hlídač',
    monitors,
    ...months,
  };
};

const day = (date: string) => ({ date, day: date, status: 'up', uptimePct: 100 });

beforeEach(() => {
  asked = [];
  monitors = [row()];
  refuse = null;
  months = { firstMonth: '2026-11', currentMonth: '2027-01' };
  strips = (month) => Promise.resolve(json({ series: { 3: month ? [day('a')] : [day('a'), day('b')] } }));
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date(2031, 5, 15, 12, 0));
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = new URL(String(input), 'http://localhost');
      const action = url.searchParams.get('action');
      if (action === 'sla_report' || action === 'daily_uptime') {
        const period = url.searchParams.get('month') ?? url.searchParams.get('days');
        asked.push(`${action} ${period}`);
        if (action === 'daily_uptime') return strips(url.searchParams.get('month'));
        if (period === refuse) return Promise.resolve(json({ error: 'x', message: 'Databáze neodpovídá.' }, 500));
        return Promise.resolve(json(report(url)));
      }
      return Promise.resolve(json({ authenticated: false }));
    })
  );
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

const open = async () => {
  render(
    <LanguageProvider>
      <TooltipProvider>
        <MemoryRouter>
          <ReportsPage />
        </MemoryRouter>
      </TooltipProvider>
    </LanguageProvider>
  );
  await screen.findByRole('button', { name: 'E-shop' });
};

const picker = () => screen.getByRole<HTMLSelectElement>('combobox', { name: 'Kalendářní měsíc' });
const pick = async (month: string) => {
  fireEvent.change(picker(), { target: { value: month } });
  await screen.findByRole('button', { name: 'E-shop' });
};
const detail = () => document.getElementById('sla-detail-3') as HTMLElement;
const text = (node: Element | null = document.body) => (node?.textContent ?? '').replace(/\s/g, ' ');

describe('Výkaz za kalendářní měsíc', () => {
  it('nabídne měsíce, které zná server, běžící první', async () => {
    await open();
    expect([...picker().options].map((o) => [o.value, o.text])).toEqual([
      ['', 'Měsíc…'],
      ['2027-01', 'leden 2027'],
      ['2026-12', 'prosinec 2026'],
      ['2026-11', 'listopad 2026'],
    ]);
  });

  it('starší server měsíce neposílá, výběr tu není', async () => {
    months = {};
    await open();
    expect(screen.queryByRole('combobox')).toBeNull();
  });

  it('uzavřený měsíc: věty, dny i tisk jsou jeho a nic z dneška', async () => {
    await open();
    await pick('2026-12');
    expect(asked.slice(-2).sort()).toEqual(['daily_uptime 2026-12', 'sla_report 2026-12']);
    expect(screen.queryByRole('button', { pressed: true })).toBeNull();
    expect(text()).toContain('Za prosinec 2026, nejhorší nahoře.');
    expect(screen.getByText('Celkový výpadek (prosinec 2026)')).toBeTruthy();
    expect(screen.getByRole('columnheader', { name: 'Prosinec 2026' })).toBeTruthy();
    expect(text()).toContain('Období: prosinec 2026 (1. 12. 2026 – 31. 12. 2026)');
    expect(screen.getByTestId('reports-closed')).toBeTruthy();
    expect(text(detail())).toContain('Změřený čas29 d 22 h z 31 d');
    expect(text(detail())).not.toMatch(/Aktuální stav|Percentilové/);
    expect(text(detail())).toContain('Za prosinec 2026 není zapsaný žádný potvrzený výpadek.');
    expect(text()).not.toContain('posledních 30 dní');
  });

  it('běžící měsíc je „do dneška“, se stavem i percentily', async () => {
    await open();
    await pick('2027-01');
    expect(text()).toContain('Za leden 2027 do dneška, nejhorší nahoře.');
    expect(screen.queryByTestId('reports-closed')).toBeNull();
    expect(text(detail())).toContain('Aktuální stav');
    expect(text(detail())).toMatch(/Percentilové rozložení latence \(p50 \/ p95 \/ p99\)p50/);
  });

  it('zpátky na 30 dní jedním klepnutím, výběr měsíce se vyprázdní', async () => {
    await open();
    await pick('2026-11');
    fireEvent.click(screen.getByRole('button', { name: '30 dní' }));
    await waitFor(() => expect(asked.slice(-2).sort()).toEqual(['daily_uptime 30', 'sla_report 30']));
    await screen.findByRole('button', { name: 'E-shop' });
    expect(picker().value).toBe('');
    expect(screen.getByRole('button', { name: '30 dní' }).getAttribute('aria-pressed')).toBe('true');
    expect(text()).toContain('Za posledních 30 dní, nejhorší nahoře.');
  });

  it('klepnutí na období, které už je zvolené, stránku nezasekne', async () => {
    await open();
    fireEvent.click(screen.getByRole('button', { name: '30 dní' }));
    expect(screen.queryByText(/Načítám SLA metriky/)).toBeNull();
    expect(screen.getByRole('button', { name: 'E-shop' })).toBeTruthy();
  });

  it('měsíc se nepodařilo sestavit: chyba ho pojmenuje a výběr zůstane', async () => {
    await open();
    refuse = '2026-11';
    fireEvent.change(picker(), { target: { value: '2026-11' } });
    const error = await screen.findByText(/SLA výkaz za období listopad 2026 se nepodařilo sestavit/);
    expect(error.textContent).toContain('Databáze neodpovídá.');
    expect(picker().value).toBe('2026-11');
    refuse = null;
    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
    expect(await screen.findByRole('button', { name: 'E-shop' })).toBeTruthy();
    expect(asked.at(-1)).toMatch(/2026-11$/);
  });

  it('pod měsícem nezůstanou denní pásy minulého období', async () => {
    await open();
    await waitFor(() => expect(document.querySelectorAll('[data-sla-row] [data-day-status]')).toHaveLength(2));
    let deliver: (r: Response) => void = () => {};
    strips = () => new Promise((resolve) => (deliver = resolve));
    await pick('2026-12');
    expect(document.querySelectorAll('[data-sla-row] [data-day-status]')).toHaveLength(0);
    deliver(json({ series: { 3: [day('a')] } }));
    await waitFor(() => expect(document.querySelectorAll('[data-sla-row] [data-day-status]')).toHaveLength(1));
  });
});

describe('Výkaz: čeho se čísla týkají', () => {
  it('monitor přidaný uprostřed měsíce říká, od kdy se měří', async () => {
    monitors = [row(), row({ id: 4, name: 'Nový', since: '2026-12-20' })];
    await open();
    await pick('2026-12');
    expect(text(document.querySelector('[data-sla-row="4"]'))).toContain('měří se od 20. 12. 2026');
    expect(text(document.querySelector('[data-sla-row="3"]'))).not.toContain('měří se od');
  });

  it('kvartál řekne, že percentily jsou jen za posledních 30 dní, a dny bez časů přizná', async () => {
    await open();
    expect(text(detail())).not.toContain('· posledních');
    expect(screen.queryByTestId('reports-approx')).toBeNull();
    monitors = [row({ approxDays: 12 })];
    fireEvent.click(screen.getByRole('button', { name: 'Kvartál' }));
    await screen.findByTestId('reports-approx');
    expect(text(detail())).toContain('(p50 / p95 / p99) · posledních 30 dní');
  });
});

describe('Výkaz: export CSV za období', () => {
  const save = async () => {
    const blobs: Blob[] = [];
    URL.createObjectURL = vi.fn((b: Blob) => {
      blobs.push(b);
      return 'blob:csv';
    });
    URL.revokeObjectURL = vi.fn();
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
    fireEvent.click(screen.getByRole('button', { name: /Exportovat CSV/ }));
    const body = await new Promise<string>((resolve) => {
      const reader = new FileReader();
      reader.onload = () => resolve(String(reader.result));
      reader.readAsText(blobs[0]);
    });
    const link = click.mock.instances[0] as unknown as HTMLAnchorElement;
    return { name: link.getAttribute('download'), line: body.split('\n')[1] };
  };

  it('okno se jmenuje po svých dnech a nese dnešní stav', async () => {
    await open();
    const { name, line } = await save();
    expect(name).toBe('SLA_Hlidac_2026-12-11_2027-01-09.csv');
    expect(line).toContain(',web,down,99.200,');
  });

  it('uzavřený měsíc se jmenuje po sobě a dnešní stav nemá', async () => {
    await open();
    await pick('2026-12');
    const { name, line } = await save();
    expect(name).toBe('SLA_Hlidac_2026-12.csv');
    expect(line).toContain(',web,,99.200,');
    expect(within(detail()).queryByText('Aktuální stav')).toBeNull();
  });
});
