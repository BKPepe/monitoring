// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { AskDialog } from '@/components/ask-dialog';
import { LanguageProvider } from '@/context/language-context';
import { TooltipProvider } from '@/components/ui/tooltip';

const role = vi.hoisted(() => ({ isAdmin: true }));
vi.mock('@/api/use-session', async (original) => {
  const real = await original<typeof import('@/api/use-session')>();
  return { ...real, useSession: () => ({ ...real.useSession(), isAdmin: role.isAdmin }) };
});

import { AssetDetailPage } from './asset-detail';

/**
 * A service and the server it runs on. The page of the service says where it
 * runs, that its server is down when it is, and what to do about an outage.
 * The page of the server lists what runs on it.
 */
const json = (body: unknown) =>
  ({
    ok: true,
    status: 200,
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  }) as Response;
const ago = (mins: number) => new Date(Date.now() - mins * 60_000).toISOString();

const base = {
  status: 'up',
  category: 'Hlasové servery',
  assetId: 4,
  assetName: 'Stroj',
  lastCheck: ago(1),
  lastStatusChange: ago(9000),
  responseMs: null,
  cpu: null,
  ram: null,
  hdd: null,
  uptimeSeconds: null,
  agentLastSeen: null,
  os: null,
  details: {},
};
const web01 = (over: object = {}) => ({
  id: 4,
  name: 'web01',
  type: 'vps',
  state: 'up',
  since: null,
  heardAt: ago(3),
  ...over,
});
const machine = { ...base, id: 4, name: 'web01', type: 'vps', target: 'web01', server: null, details: { ports: [22] } };
const voice = { ...base, id: 9, name: 'Hlas', type: 'teamspeak', target: 'ts.example.test', server: web01() };

const RUNS = 'Server web01 běží, ale tahle služba neodpovídá. Je potřeba se na ni podívat přímo na serveru.';
const OUT = 'Server web01 má výpadek, a s ním i tahle služba. Nejdřív je potřeba zprovoznit server.';

/** `advice` is the sentence the server sends with the page's verdict. */
function show(id: number, monitors: unknown[], advice: string | null = null) {
  const fetchMock = vi.fn((input: RequestInfo | URL) => {
    const url = String(input);
    if (url.includes('action=monitors')) return Promise.resolve(json({ monitors }));
    if (url.includes('action=monitor_insights')) return Promise.resolve(json({ summary: 'Souhrn.', advice }));
    if (url.includes('action=metric_series_batch')) return Promise.resolve(json({ series: [] }));
    if (url.includes('action=service_restart')) {
      return Promise.resolve(
        json({ agent: { monitorId: 4, name: 'web01', seenAt: ago(3) }, services: [], rule: null, restarts: [] })
      );
    }
    if (url.includes('action=events')) {
      return Promise.resolve(
        json({ events: [], statusChange: { status: 'unknown', errorMsg: 'Agent se neozývá', fromStatus: 'up' } })
      );
    }
    return Promise.resolve(json({}));
  });
  vi.stubGlobal('fetch', fetchMock);
  render(
    <LanguageProvider>
      <TooltipProvider>
        <MemoryRouter initialEntries={[`/infrastructure/${id}`]}>
          <Routes>
            <Route path="/infrastructure/:id" element={<AssetDetailPage />} />
          </Routes>
        </MemoryRouter>
        <AskDialog />
      </TooltipProvider>
    </LanguageProvider>
  );
  const calls = (action: string) =>
    fetchMock.mock.calls.filter(([url]) => String(url).includes(`action=${action}`)).length;
  return { calls, asked: (action: string) => calls(action) > 0 };
}

/** The first render pays for loading the page module, under a full parallel run that is over a second. */
const SLOW = { timeout: 5000 };
const line = async () => (await screen.findByText(/^Na serveru/, undefined, SLOW)).closest('p') as HTMLElement;
const lastChange = () => screen.getByText('Poslední změna stavu').parentElement as HTMLElement;

beforeEach(() => {
  role.isAdmin = true;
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
});

describe('stránka služby', () => {
  it('hned pod názvem je server, na kterém běží, a v cestě stojí místo kategorie', async () => {
    show(9, [machine, voice]);
    const where = await line();
    expect(where.textContent).toBe('Na serveru web01 ozval se před 3 min');
    expect(within(where).getByRole('link', { name: 'web01' }).getAttribute('href')).toBe('/infrastructure/4');
    const path = screen.getByRole('navigation', { name: 'Umístění' });
    expect(within(path).getByRole('link', { name: 'web01' }).getAttribute('href')).toBe('/infrastructure/4');
    expect(path.textContent).not.toContain('Hlasové servery');
    // Up, so there is nothing to do and no way to a restart.
    expect(screen.queryByRole('link', { name: 'Jak to povolit' })).toBeNull();
  });

  it('spadla sama: rada, kde ji spustit, a cesta k povolení restartu na tom serveru', async () => {
    show(9, [machine, { ...voice, status: 'down', lastStatusChange: ago(5), advice: 'runs' }], RUNS);
    expect((await line()).textContent).toContain('ozval se před 3 min');
    expect(await screen.findByText(RUNS)).toBeTruthy();
    const allow = await screen.findByRole('link', { name: 'Jak to povolit' });
    expect(allow.getAttribute('href')).toBe('/infrastructure?edit=4&tab=advanced');
    expect(document.body.textContent).not.toContain('má výpadek');
  });

  it('při výpadku je nahoře, co se děje a co s tím, jinak naměřené hodnoty', async () => {
    const follows = (first: string, then: string) =>
      Boolean(
        screen.getByText(first).compareDocumentPosition(screen.getByText(then)) & Node.DOCUMENT_POSITION_FOLLOWING
      );
    show(9, [machine, { ...voice, status: 'down', sinceStatusChangeSeconds: 300, advice: 'runs' }], RUNS);
    await line();
    expect(follows('Souhrn stavu', 'Výpadek trvá')).toBe(true);
    cleanup();
    show(9, [machine, { ...voice, sinceStatusChangeSeconds: 300 }]);
    await line();
    expect(follows('Online nepřetržitě', 'Souhrn stavu')).toBe(true);
  });

  it('neví se, co je dole: žádná cesta k restartu, který by třeba nepomohl', async () => {
    const text = 'Server web01 se od začátku výpadku neozval.';
    const quiet = web01({ state: 'quiet', heardAt: ago(20) });
    const silent = { ...voice, status: 'down', lastStatusChange: ago(5), server: quiet, advice: 'unheard' };
    const { asked } = show(9, [machine, silent], text);
    expect((await line()).textContent).toContain('neozval se už 20 min');
    expect(await screen.findByText(text)).toBeTruthy();
    await vi.waitFor(() => expect(asked('service_restart')).toBe(true));
    await act(async () => {});
    expect(screen.queryByRole('link', { name: 'Jak to povolit' })).toBeNull();
  });

  it('jen něco jiného na serveru odpovídá: restart se nabídne, dokud nemlčí i agent', async () => {
    const page = async (advice: string, state: string) => {
      const service = { ...voice, status: 'down', lastStatusChange: ago(5), server: web01({ state }), advice };
      const { asked } = show(9, [machine, service], `Rada: ${advice}.`);
      expect(await screen.findByText(`Rada: ${advice}.`, undefined, SLOW)).toBeTruthy();
      await act(async () => {});
      const says = (await line()).textContent;
      expect(screen.queryByRole('link', { name: 'Jak to povolit' })).toBeNull();
      const offered = asked('service_restart');
      cleanup();
      return [offered, says];
    };
    expect(await page('likely', 'up')).toEqual([true, 'Na serveru web01 ozval se před 3 min']);
    expect(await page('agent', 'agent_silent')).toEqual([
      false,
      'Na serveru web01 něco na něm odpovídá, ale jeho agent mlčí',
    ]);
  });

  it('na adresu se hosting nedostane: místo restartu ji jde předat agentovi a stránka se načte znovu', async () => {
    const lost = { ...voice, target: 'donald', status: 'down', lastStatusChange: ago(5), advice: 'reach' };
    const { asked, calls } = show(9, [machine, lost], 'Hosting se na adresu téhle služby nedostane.');
    const convert = await screen.findByRole('button', { name: 'Převést na kontrolu agentem' }, SLOW);
    await act(async () => {});
    expect(asked('service_restart')).toBe(false);
    const loaded = calls('monitors');
    fireEvent.click(convert);
    const question = within(await screen.findByRole('alertdialog'));
    expect(question.getByLabelText<HTMLInputElement>(/Název procesu/).value).toBe('ts3server');
    expect(asked('convert_to_agent_check')).toBe(false);
    fireEvent.click(question.getByRole('button', { name: 'Převést na kontrolu agentem' }));
    await waitFor(() => expect(calls('monitors')).toBeGreaterThan(loaded));
    expect(asked('convert_to_agent_check')).toBe(true);
    cleanup();
    // Only an administrator may change what a monitor watches.
    role.isAdmin = false;
    show(9, [machine, lost], 'Hosting se na adresu téhle služby nedostane.');
    expect(await screen.findByText(/^Hosting se na adresu/, undefined, SLOW)).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Převést na kontrolu agentem' })).toBeNull();
  });

  it('agent ji na serveru vidí: restart jde, ale stránka k němu nenavádí', async () => {
    const closed = { ...voice, status: 'down', lastStatusChange: ago(5), advice: 'closed' };
    const { asked } = show(9, [machine, closed], 'Jen neodpovídá zvenku.');
    expect(await screen.findByText('Jen neodpovídá zvenku.', undefined, SLOW)).toBeTruthy();
    await waitFor(() => expect(asked('service_restart')).toBe(true));
    await act(async () => {});
    expect(screen.queryByRole('link', { name: 'Jak to povolit' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Převést na kontrolu agentem' })).toBeNull();
  });

  it('dole je celý server: důvod, co s tím, a žádné restartování služby', async () => {
    const down = web01({ state: 'down', since: ago(120), heardAt: ago(170) });
    const fallen = { ...voice, status: 'down', statusKey: 'down', lastStatusChange: ago(120), downWithServer: true };
    const { asked } = show(
      9,
      [
        { ...machine, status: 'down' },
        { ...fallen, server: down, advice: 'out' },
      ],
      OUT
    );
    expect((await line()).textContent).toContain('má výpadek už 2 h');
    expect(await screen.findByText(OUT)).toBeTruthy();
    // Its own checks saw the agent go silent last. What happened is the outage of the server.
    expect(lastChange().textContent).toContain('Má výpadek web01');
    expect(lastChange().textContent).not.toContain('Agent se neozývá');
    expect(asked('hosting_link')).toBe(true);
    expect(asked('service_restart')).toBe(false);
  });

  it('kdo server nevidí, dozví se o jeho výpadku beze jména', async () => {
    role.isAdmin = false;
    const text = 'Server má výpadek, a s ním i tahle služba. Nejdřív je potřeba zprovoznit server.';
    show(9, [{ ...voice, status: 'down', downWithServer: true, server: null, advice: 'out' }], text);
    expect(await screen.findByText(text, undefined, SLOW)).toBeTruthy();
    expect(lastChange().textContent).toContain('Má výpadek server, na kterém běží');
    expect(screen.queryByText(/^Na serveru/)).toBeNull();
  });

  it('dole nejsou porty, které patří serveru, ale co dalšího je na stejném zařízení', async () => {
    show(9, [machine, voice]);
    await line();
    expect(screen.queryByText('Nalezené služby a porty')).toBeNull();
    expect(screen.queryByText('Na stejném zařízení')).toBeNull();
    cleanup();
    show(9, [machine, voice, { ...voice, id: 10, name: 'Broker', type: 'agent_service' }]);
    await line();
    const others = screen.getByRole('list', { name: 'Na stejném zařízení' });
    expect(within(others).getAllByRole('link')).toHaveLength(1);
    expect(
      within(others)
        .getByRole('link', { name: /Broker/ })
        .getAttribute('href')
    ).toBe('/infrastructure/10');
  });
});

describe('stránka serveru', () => {
  it('nahoře vypíše, co na něm běží, napřed co je dole, a porty zůstanou vidět', async () => {
    show(4, [
      machine,
      voice,
      { ...voice, id: 10, name: 'Broker', type: 'agent_service', status: 'down', sinceStatusChangeSeconds: 600 },
      { ...voice, id: 11, name: 'Cizí služba', server: web01({ id: 77, name: 'jiný' }) },
    ]);
    const services = await screen.findByRole('list', { name: 'Služby na tomto serveru' }, SLOW);
    const links = within(services).getAllByRole('link');
    expect(links.map((a) => a.getAttribute('href'))).toEqual(['/infrastructure/10', '/infrastructure/9']);
    expect(links[0].textContent).toBe('Broker · Služba pod agentemVýpadek10 min');
    expect(links[1].textContent).toBe('Hlas · TeamSpeak server');
    expect(within(links[1]).getByRole('img', { name: 'Online' })).toBeTruthy();
    expect(screen.getByText('Naslouchající porty')).toBeTruthy();
    // It runs on no other.
    expect(screen.queryByText(/^Na serveru/)).toBeNull();
  });

  it('procesor a paměť procesů mají desetinnou čárku v přehledu i v záložce', async () => {
    const details = {
      ...machine.details,
      top_cpu_processes: [{ name: 'mariadbd', cpu: 18.4, ram_mb: 24.3 }],
      top_ram_processes: [],
      ts3_process: { pid: 812, cpu: 2.4, ram_mb: 48.3 },
    };
    show(4, [{ ...machine, details }]);
    expect(await screen.findByText('24,3 MB', undefined, SLOW)).toBeTruthy();
    fireEvent.mouseDown(screen.getByRole('tab', { name: /^Procesy/ }));
    expect((await screen.findByText(/^PID 812/)).textContent).toBe('PID 812 · CPU 2,4 % · RAM 48,3 MB');
    // A card on a phone, a row of the table elsewhere.
    expect(screen.getByText('RAM 24,3 MB')).toBeTruthy();
    expect(screen.getByRole('cell', { name: '24,3 MB' })).toBeTruthy();
  });

  it('restart nabídne, jen když je na něm komu ho říct', async () => {
    const page = async (advice: string) => {
      const { asked } = show(4, [{ ...machine, status: 'down', advice }], `Rada: ${advice}.`);
      expect(await screen.findByText(`Rada: ${advice}.`, undefined, SLOW)).toBeTruthy();
      const offered = asked('service_restart');
      cleanup();
      return offered;
    };
    expect([await page('process'), await page('agent'), await page('silent')]).toEqual([true, false, false]);
  });

  it('údržba z tlačítka i z nabídky na telefonu se ptá na jeho služby, i když je server TeamSpeak s agentem', async () => {
    const process = { ...voice, id: 10, name: 'Proces', type: 'agent_service', server: web01({ name: 'Donald' }) };
    const donald = { ...machine, name: 'Donald', type: 'teamspeak', isServer: true };
    const window = { maintenance: true, maintenanceStart: ago(60), maintenanceEnd: ago(-60) };
    const asks = async (title: string) => {
      const buttons = await screen.findAllByRole('button', { name: title }, SLOW);
      expect(buttons).toHaveLength(1);
      fireEvent.click(buttons[0]);
      const dialog = within(await screen.findByRole('dialog', { name: title }));
      const said = dialog.getByRole('group', { name: 'Služby na tomto serveru' }).textContent;
      fireEvent.click(dialog.getByRole('button', { name: 'Zrušit' }));
      fireEvent.click(screen.getByRole('button', { name: 'Akce zařízení' }));
      fireEvent.click(screen.getByRole('menuitem', { name: title }));
      const again = within(await screen.findByRole('dialog', { name: title }));
      expect(again.getByRole('group', { name: 'Služby na tomto serveru' }).textContent).toBe(said);
      return said;
    };
    show(4, [donald, process]);
    expect(await asks('Zapnout údržbu')).toContain('Proces · Služba pod agentem');
    expect(screen.queryByText(/^Údržba do/)).toBeNull();
    cleanup();
    show(4, [
      { ...donald, status: 'maintenance', ...window },
      { ...process, status: 'maintenance', ...window },
    ]);
    expect(await asks('Ukončit údržbu')).toMatch(/Proces · .+ – .+/);
    expect(screen.getByText(/^Údržba do (\d+\. \d+\. )?\d+:\d\d$/)).toBeTruthy();
    cleanup();
    // One that somebody has to end has no more to say than the state itself.
    show(4, [{ ...donald, status: 'maintenance', ...window, maintenanceEnd: null }]);
    await screen.findByRole('button', { name: 'Ukončit údržbu' }, SLOW);
    expect(screen.getAllByText('Údržba')).toHaveLength(1);
  });

  it('bez služeb žádný prázdný seznam', async () => {
    show(4, [machine]);
    await screen.findByText('Naslouchající porty', undefined, SLOW);
    expect(screen.queryByText('Služby na tomto serveru')).toBeNull();
  });
});
