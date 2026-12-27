// @vitest-environment jsdom
import * as React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { setCsrfToken, type ApiMonitor } from '@/api/app-api';
import { LanguageProvider } from '@/context/language-context';
import { TooltipProvider } from '@/components/ui/tooltip';
import { AskDialog } from '@/components/ask-dialog';
import { MonitorEditDialog, type MonitorEditTab } from './monitor-edit-dialog';

/**
 * The monitor editor on its own: it fills the form once from the monitor it
 * opened with, saves through lib/monitor-form, and tells the page what
 * happened. The page tests (infrastructure.*.test.tsx) cover opening it.
 */
const json = (body: unknown, status = 200) =>
  ({
    ok: status >= 200 && status < 300,
    status,
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  }) as Response;

function monitor(extra: Partial<ApiMonitor>): ApiMonitor {
  return {
    id: 6,
    name: 'TS',
    type: 'teamspeak',
    target: 'ts.example.test',
    status: 'up',
    category: null,
    assetId: 42,
    assetName: 'TS',
    lastCheck: null,
    lastStatusChange: null,
    responseMs: null,
    cpu: null,
    ram: null,
    hdd: null,
    uptimeSeconds: null,
    agentLastSeen: null,
    hostname: null,
    os: null,
    ...extra,
  };
}

function stubApi(newId = 7) {
  const saves: Record<string, unknown>[] = [];
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      if (String(input).includes('action=save_monitor')) {
        saves.push(JSON.parse(String(init?.body)));
        return Promise.resolve(json({ success: true, id: newId }));
      }
      return Promise.resolve(json({}));
    })
  );
  return saves;
}

function renderDialog(props: {
  monitor: ApiMonitor | null;
  monitors?: ApiMonitor[];
  tab?: MonitorEditTab;
  isAdmin?: boolean;
}) {
  const calls = { close: vi.fn(), changed: vi.fn(), archived: vi.fn(), tab: vi.fn() };
  function Harness() {
    // The page holds the tab; the harness does the same.
    const [tab, setTab] = React.useState<MonitorEditTab>(props.tab ?? 'general');
    return (
      <MonitorEditDialog
        monitor={props.monitor}
        monitors={props.monitors ?? (props.monitor ? [props.monitor] : [])}
        presets={[{ id: 3, name: 'Hlasové servery', serviceType: null }]}
        isAdmin={props.isAdmin ?? true}
        tab={tab}
        onTabChange={(next) => {
          calls.tab(next);
          setTab(next);
        }}
        onClose={calls.close}
        onChanged={calls.changed}
        onArchived={calls.archived}
      />
    );
  }
  render(
    <LanguageProvider>
      <TooltipProvider>
        <MemoryRouter>
          <Harness />
          <AskDialog />
        </MemoryRouter>
      </TooltipProvider>
    </LanguageProvider>
  );
  return calls;
}

const save = () => fireEvent.click(screen.getByRole('button', { name: 'Uložit monitor a nastavení' }));
const SAVE_WAIT = { timeout: 3000 };

beforeEach(() => {
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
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

describe('Editor monitoru: okno údržby (R218)', () => {
  it('obrácené okno neuloží a řekne proč', async () => {
    const saves = stubApi();
    renderDialog({
      monitor: monitor({
        maintenance: true,
        maintenanceStart: '2026-11-12 10:00:00',
        maintenanceEnd: '2026-11-12 08:00:00',
      }),
    });
    save();
    expect(await screen.findByRole('alertdialog', { name: 'Konec údržby musí být později než začátek.' })).toBeTruthy();
    expect(saves).toEqual([]);
  });
});

describe('Editor monitoru: úprava', () => {
  it('uloží uložené hodnoty zpět, zařízení vezme z aktuálního seznamu a pak se zavře', async () => {
    const saves = stubApi();
    const mon = monitor({ sqUsername: 'qadmin', presetId: 3, ts3FiletransferPort: 30044 });
    // The list reloaded since the dialog opened: the device is read at save time.
    const calls = renderDialog({ monitor: mon, monitors: [{ ...mon, assetId: 43 }] });
    expect(screen.getByText('Úprava monitoru #6')).toBeTruthy();

    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    expect(saves[0]).toMatchObject({
      id: 6,
      type: 'teamspeak',
      target: 'ts.example.test',
      asset_id: 43,
      sq_username: 'qadmin',
      sq_password: null,
      ts3_filetransfer_port: 30044,
      preset_id: 3,
    });
    expect(calls.changed).toHaveBeenCalledTimes(1);
    expect(screen.getByText('Monitor byl úspěšně uložen!')).toBeTruthy();
    await waitFor(() => expect(calls.close).toHaveBeenCalledTimes(1), SAVE_WAIT);
  });

  it('TS3 z admin.php si hlasový port nechá a ServerQuery port zůstane portem (R344)', async () => {
    const saves = stubApi();
    renderDialog({ monitor: monitor({ target: 'ts.example.test:9988', port: 10011 }) });
    const voice = screen.getByLabelText('Hlasový port') as HTMLInputElement;
    expect(voice.value).toBe('9988');
    expect((screen.getByPlaceholderText('10011') as HTMLInputElement).value).toBe('10011');

    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    expect(saves[0]).toMatchObject({ target: 'ts.example.test', port: 10011, teamspeak_voice_port: 9988 });
  });

  it('změněný hlasový port se odešle', async () => {
    const saves = stubApi();
    renderDialog({ monitor: monitor({ target: 'ts.example.test:9988', port: 10011 }) });
    fireEvent.change(screen.getByLabelText('Hlasový port'), { target: { value: '9999' } });

    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    expect(saves[0]).toMatchObject({ target: 'ts.example.test', teamspeak_voice_port: 9999 });
  });

  it('heslo uložené na serveru ukáže nápovědu, neuložené jen tečky', () => {
    stubApi();
    renderDialog({ monitor: monitor({ sqPasswordSet: true }), tab: 'advanced' });
    const field = document.querySelector('input[type=password]') as HTMLInputElement;
    expect(field.placeholder).toMatch(/uloženo, necháte-li prázdné/);
    cleanup();

    renderDialog({ monitor: monitor({ sqPasswordSet: false }), tab: 'advanced' });
    expect((document.querySelector('input[type=password]') as HTMLInputElement).placeholder).toBe('••••••••');
  });

  it('přepnutí na Heartbeat začne na 60/5 a uloží se v sekundách', async () => {
    const saves = stubApi();
    renderDialog({ monitor: monitor({ type: 'web', target: 'https://example.test' }) });
    fireEvent.click(screen.getByRole('button', { name: /Heartbeat/ }));
    expect((screen.getByPlaceholderText('60') as HTMLInputElement).value).toBe('60');
    expect((screen.getByPlaceholderText('5') as HTMLInputElement).value).toBe('5');

    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    expect(saves[0]).toMatchObject({ type: 'heartbeat', heartbeat_interval: 3600, heartbeat_grace: 300 });
  });

  it('zaškrtnutá sekce dashboardu se odešle', async () => {
    const saves = stubApi();
    renderDialog({ monitor: monitor({ enabledMetrics: ['health_score'] }), tab: 'metrics' });
    fireEvent.click(screen.getByRole('checkbox', { name: /Licence a verze serveru/ }));
    fireEvent.click(screen.getByRole('checkbox', { name: /Skóre zdraví/ }));

    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    expect(saves[0].enabled_metrics).toStrictEqual(['license_version']);
  });
});

describe('Editor monitoru: na kterém serveru běží', () => {
  const web01 = { id: 1, name: 'web01', type: 'vps', state: 'up' as const, since: null, heardAt: null };
  const machine = monitor({ id: 1, name: 'web01', type: 'vps', assetId: 5, isServer: true });
  // An agent may report into a TeamSpeak's monitor. Then that one is the server.
  const donald = monitor({ id: 2, name: 'Donald', assetId: 6, isServer: true });
  const voice = monitor({ assetId: 42 });
  const site = monitor({ id: 3, name: 'Web', type: 'web', assetId: 7 });
  const field = () => screen.queryByLabelText('Na kterém serveru běží') as HTMLSelectElement | null;
  const pick = (value: string) => fireEvent.change(field()!, { target: { value } });
  const saved = async (mon: ApiMonitor, choose: () => void) => {
    const saves = stubApi();
    renderDialog({ monitor: mon, monitors: [machine, donald, site, mon] });
    choose();
    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    cleanup();
    return [saves[0].asset_id, saves[0].new_asset_name];
  };

  it('nabídne servery a monitor se zařadí pod vybraný', async () => {
    expect(
      await saved(voice, () => {
        expect(field()!.value).toBe('');
        expect([...field()!.options].map((o) => o.text)).toEqual(['Na žádném z nich', 'Donald', 'web01']);
        pick('5');
      })
    ).toEqual([5, undefined]);
  });

  it('kdo si to rozmyslí, nechá monitor na jeho zařízení', async () => {
    expect(
      await saved(voice, () => {
        pick('5');
        pick('');
      })
    ).toEqual([42, undefined]);
  });

  it('ukáže server, na kterém už je, a dá se z něj odejít na vlastní zařízení', async () => {
    const on = { ...voice, assetId: 5, server: web01 };
    expect(await saved(on, () => expect(field()!.value).toBe('5'))).toEqual([5, undefined]);
    expect(await saved(on, () => pick(''))).toEqual([null, 'TS']);
  });

  it('službu, kterou hlídá agent, nejde dát mimo server', () => {
    stubApi();
    const broker = monitor({ id: 9, name: 'Broker', type: 'agent_service', assetId: 5, server: web01 });
    renderDialog({ monitor: broker, monitors: [machine, donald, broker] });
    expect([...field()!.options].map((o) => o.disabled)).toEqual([true, false, false]);
    expect(screen.getByText('Službu hlídá agent na tom serveru.')).toBeTruthy();
  });

  it('server sám výběr nemá, Discord taky ne a bez serverů není z čeho vybírat', () => {
    stubApi();
    const shown = (mon: ApiMonitor, monitors: ApiMonitor[]) => {
      renderDialog({ monitor: mon, monitors });
      const there = field() !== null;
      cleanup();
      return there;
    };
    expect(shown(machine, [machine, donald])).toBe(false);
    expect(shown(donald, [machine, donald])).toBe(false);
    expect(shown(monitor({ type: 'discord' }), [machine, donald])).toBe(false);
    expect(shown(voice, [voice])).toBe(false);
    expect(shown(voice, [machine, voice])).toBe(true);
  });
});

describe('Editor monitoru: nový monitor', () => {
  it('začne prázdným formulářem a uloží výchozí hodnoty', async () => {
    const saves = stubApi();
    renderDialog({ monitor: null });
    expect(screen.getByText('Přidat nový monitor / zařízení')).toBeTruthy();
    fireEvent.change(screen.getByPlaceholderText(/^Např\./), { target: { value: 'E-shop' } });
    fireEvent.change(screen.getByPlaceholderText('https://bloodkings.eu'), {
      target: { value: 'https://example.test' },
    });

    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    expect(saves[0]).toMatchObject({
      id: 0,
      name: 'E-shop',
      type: 'web',
      asset_id: null,
      category: 'Webové Portály & API',
      sq_username: 'serveradmin',
      preset_id: null,
    });
  });

  it('TCP port (R105) jde založit jako v admin.php: cíl a port zvlášť', async () => {
    const saves = stubApi();
    renderDialog({ monitor: null });
    fireEvent.click(screen.getByRole('button', { name: /TCP port/ }));
    fireEvent.change(screen.getByPlaceholderText(/^Např\./), { target: { value: 'SSH' } });
    fireEvent.change(screen.getByPlaceholderText('server.domain.cz'), { target: { value: 'host.example.test' } });
    // The placeholder is what cron.php connects to when the port is empty.
    fireEvent.change(screen.getByPlaceholderText('80'), { target: { value: '22' } });

    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    expect(saves[0]).toMatchObject({ id: 0, name: 'SSH', type: 'port', target: 'host.example.test', port: 22 });
  });

  it('TS3: port zapsaný v cíli zůstane, prázdný hlasový port ho nepřepíše (R344)', async () => {
    const saves = stubApi();
    renderDialog({ monitor: null });
    fireEvent.click(screen.getByRole('button', { name: /TeamSpeak 3/ }));
    fireEvent.change(screen.getByPlaceholderText(/^Např\./), { target: { value: 'TS' } });
    fireEvent.change(screen.getByPlaceholderText('ts.domain.cz'), { target: { value: 'ts.example.test:9988' } });
    expect((screen.getByLabelText('Hlasový port') as HTMLInputElement).value).toBe('');

    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    expect(saves[0]).toMatchObject({ type: 'teamspeak', target: 'ts.example.test:9988', teamspeak_voice_port: null });
  });

  it('nový router zůstane otevřený na záložce agenta a další uložení upraví ten samý', async () => {
    const saves = stubApi(7);
    const calls = renderDialog({ monitor: null });
    fireEvent.click(screen.getByRole('button', { name: /OpenWrt Router/ }));
    fireEvent.change(screen.getByPlaceholderText(/^Např\./), { target: { value: 'Turris' } });

    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    expect(saves[0]).toMatchObject({ id: 0, type: 'openwrt' });
    await screen.findByText('Úprava monitoru #7');
    expect(calls.tab).toHaveBeenCalledWith('advanced');
    expect(calls.changed).toHaveBeenCalledTimes(1);
    expect(calls.close).not.toHaveBeenCalled();

    save();
    await waitFor(() => expect(saves).toHaveLength(2), SAVE_WAIT);
    expect(saves[1]).toMatchObject({ id: 7, name: 'Turris', type: 'openwrt' });
  });

  it('bez názvu nic neodešle', async () => {
    const saves = stubApi();
    renderDialog({ monitor: monitor({ name: '' }) });

    // The submit event itself: the browser's `required` check would stop a click first.
    fireEvent.submit(document.getElementById('monitor-settings-form') as HTMLFormElement);
    await screen.findByRole('alertdialog', { name: 'Zadejte název a cílovou adresu monitoru.' }, SAVE_WAIT);
    expect(saves).toHaveLength(0);
  });

  it('druhé stisknutí Uložit nezaloží druhý monitor', async () => {
    const saves: string[] = [];
    let answer: (res: Response) => void = () => {};
    vi.stubGlobal(
      'fetch',
      vi.fn((_input: RequestInfo | URL, init?: RequestInit) => {
        saves.push(String(init?.body));
        return new Promise<Response>((resolve) => (answer = resolve));
      })
    );
    renderDialog({ monitor: null });
    fireEvent.change(screen.getByPlaceholderText(/^Např\./), { target: { value: 'E-shop' } });
    fireEvent.change(screen.getByPlaceholderText('https://bloodkings.eu'), {
      target: { value: 'https://example.test' },
    });
    const form = document.getElementById('monitor-settings-form') as HTMLFormElement;

    // Two in one frame, before the button could be drawn as disabled.
    fireEvent.submit(form);
    fireEvent.submit(form);
    const button = (await screen.findByRole('button', { name: 'Ukládám…' })) as HTMLButtonElement;
    expect([saves.length, button.disabled]).toEqual([1, true]);

    // A refused save lets the button go again.
    answer(json({ error: 'Databáze teď neodpovídá.' }, 500));
    fireEvent.click(
      within(await screen.findByRole('alertdialog', { name: 'Databáze teď neodpovídá.' })).getByRole('button')
    );
    await waitFor(() => save());
    await waitFor(() => expect(saves).toHaveLength(2));
  });

  it('Zrušit zavře dialog bez uložení', () => {
    const saves = stubApi();
    const calls = renderDialog({ monitor: null });
    fireEvent.click(screen.getByRole('button', { name: 'Zrušit' }));
    expect(calls.close).toHaveBeenCalledTimes(1);
    expect(saves).toHaveLength(0);
  });
});

describe('Editor monitoru: služba, kterou hlídá agent', () => {
  // WireGuard taken over from a router: the agent sends its port and no process.
  const wireguard = { type: 'agent_service', name: 'WireGuard', target: '', port: 51820 };

  it('hlídaná jen podle portu se dá uložit a pole se jmenuje podle toho, co v něm je', async () => {
    const saves = stubApi();
    renderDialog({ monitor: monitor(wireguard) });
    const process = screen.getByLabelText('Název procesu') as HTMLInputElement;
    expect([process.value, process.required]).toEqual(['', false]);
    expect(screen.getByText(/Stačí vyplnit jedno z toho/)).toBeTruthy();

    fireEvent.change(screen.getByDisplayValue('WireGuard'), { target: { value: 'WireGuard doma' } });
    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    expect(saves[0]).toMatchObject({ name: 'WireGuard doma', type: 'agent_service', target: '', port: 51820 });
  });

  it('bez procesu i portu neuloží a řekne, co chybí', async () => {
    const saves = stubApi();
    renderDialog({ monitor: monitor({ ...wireguard, port: null }) });
    expect((screen.getByLabelText('Název procesu *') as HTMLInputElement).required).toBe(true);
    fireEvent.submit(document.getElementById('monitor-settings-form') as HTMLFormElement);
    await screen.findByRole('alertdialog', { name: /název procesu, nebo port služby/ }, SAVE_WAIT);
    expect(saves).toHaveLength(0);
  });
});

describe('Editor monitoru: co nejde vrátit, na to se zeptá', () => {
  beforeEach(() => setCsrfToken('token'));
  afterEach(() => setCsrfToken(null));

  const posts = () => {
    const sent: [string, unknown][] = [];
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
        const action = /action=(\w+)/.exec(String(input))?.[1] ?? '';
        if (init?.method === 'POST') sent.push([action, JSON.parse(String(init.body))]);
        return Promise.resolve(json({ success: true, incidentsClosed: 0 }));
      })
    );
    return sent;
  };
  const press = (name: string) => fireEvent.click(screen.getByRole('button', { name }));
  const asked = (name: string) => screen.findByRole('alertdialog', { name }, SAVE_WAIT);

  it('smaže monitor až po potvrzení, a Zrušit nechá úpravu otevřenou', async () => {
    const sent = posts();
    const calls = renderDialog({ monitor: monitor({}) });
    press('Smazat monitor');
    await asked('Opravdu smazat tento monitor včetně celé jeho historie měření?');
    press('Zrušit');
    await screen.findByText('Úprava monitoru #6');
    expect(sent).toEqual([]);
    expect(calls.close).not.toHaveBeenCalled();
    press('Smazat monitor');
    await asked('Opravdu smazat tento monitor včetně celé jeho historie měření?');
    press('Smazat monitor');
    await waitFor(() => expect(calls.close).toHaveBeenCalledTimes(1), SAVE_WAIT);
    expect(sent).toEqual([['delete_monitor', { id: 6 }]]);
  });

  it('historii smaže, až když je opsané jméno, a řekne, že je pryč', async () => {
    const sent = posts();
    const calls = renderDialog({ monitor: monitor({}) });
    press('Smazat historii měření');
    await asked('Smazat historii měření');
    expect((screen.getByRole('button', { name: 'Smazat historii měření' }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(screen.getByLabelText('Přesný název monitoru'), { target: { value: 'TS' } });
    press('Smazat historii měření');
    await asked('Historie smazána.');
    expect(sent).toEqual([['clear_monitor_history', { monitor_id: 6, confirm_name: 'TS' }]]);
    expect(calls.changed).toHaveBeenCalledTimes(1);
  });

  it('archivuje po potvrzení', async () => {
    const sent = posts();
    const calls = renderDialog({ monitor: monitor({}) });
    press('Archivovat');
    await asked('Archivovat tento monitor?');
    press('Archivovat');
    await waitFor(() => expect(calls.archived).toHaveBeenCalledTimes(1), SAVE_WAIT);
    expect(sent).toEqual([['archive_monitor', { id: 6 }]]);
  });
});

describe('Editor monitoru: každé pole má jméno', () => {
  // The labels stood above their fields and belonged to none of them: a click
  // did nothing and a screen reader announced only the placeholder.
  const nameless = () => ({
    labels: [...document.querySelectorAll('label')].filter((l) => !l.control).map((l) => l.textContent),
    fields: [...document.querySelectorAll<HTMLInputElement>('input, select, textarea')]
      .filter((f) => f.type !== 'hidden' && !f.labels?.length && !f.getAttribute('aria-label'))
      .map((f) => f.outerHTML.slice(0, 120)),
  });

  it.each(['web', 'port', 'minecraft', 'teamspeak', 'openwrt', 'vps', 'discord', 'heartbeat'])('typ %s', (type) => {
    stubApi();
    const tabs: MonitorEditTab[] = ['general', 'metrics', 'alerts', 'advanced'];
    let fields = 0;
    for (const tab of tabs) {
      renderDialog({ monitor: monitor({ type, maintenance: true, category: 'Nová' }), tab });
      expect({ tab, ...nameless() }).toEqual({ tab, labels: [], fields: [] });
      fields += document.querySelectorAll('input, select, textarea').length;
      cleanup();
    }
    expect(fields).toBeGreaterThan(10);
  });

  it('vybraný typ je poznat i bez barvy', () => {
    stubApi();
    renderDialog({ monitor: monitor({ type: 'web' }) });
    const types = within(screen.getByRole('group', { name: 'Typ monitoringu / služby' }));
    const pressed = types.getAllByRole('button', { pressed: true });
    expect(pressed.map((b) => b.textContent)).toEqual([expect.stringContaining('Web (HTTP/S)')]);
  });
});

const askedFor = (action: string) =>
  vi
    .mocked(fetch)
    .mock.calls.map(([url]) => String(url))
    .filter((url) => url.includes(action));

describe('Editor monitoru: služby na serveru', () => {
  const heading = () => screen.queryByRole('heading', { name: 'Restart služeb' });

  it.each([
    ['server', { type: 'vps' }, true],
    ['TeamSpeak s vlastním agentem', { type: 'teamspeak', agentLastSeen: 1_780_000_000 }, true],
    // Its device may have an agent. The section shows once that agent offers something.
    ['web bez agenta', { type: 'web', agentLastSeen: null }, false],
  ])('%s se zeptá na služby svého serveru', (_label, extra, shown) => {
    stubApi();
    const edited = monitor(extra);
    renderDialog({ monitor: edited, tab: 'advanced' });
    expect(askedFor('service_restart')).toEqual([
      expect.stringMatching(`action=service_restart&monitor_id=${edited.id}$`),
    ]);
    expect(heading() !== null).toBe(shown);
  });

  it.each([
    ['router', { monitor: monitor({ type: 'openwrt' }) }],
    ['nový monitor', { monitor: null }],
    ['účet bez role administrátora', { monitor: monitor({ type: 'vps' }), isAdmin: false }],
  ])('%s je nenabízí', (_label, props) => {
    stubApi();
    renderDialog({ ...props, tab: 'advanced' });
    expect([heading(), askedFor('service_restart')]).toEqual([null, []]);
  });
});

describe('Editor monitoru: upozornění na zpomalení', () => {
  const limit = () => screen.queryByRole('group', { name: 'Upozornit na zpomalení' });

  it.each(['web', 'port', 'dns', 'teamspeak', 'minecraft', 'discord', 'openwrt'])('%s ho nabízí', (type) => {
    stubApi();
    renderDialog({ monitor: monitor({ type }), tab: 'alerts' });
    // Whose response it is goes without saying everywhere but at a router.
    expect(limit()?.textContent?.includes('U routeru jde o odezvu jeho připojení (WAN)')).toBe(type === 'openwrt');
  });

  it.each(['agent_service', 'heartbeat'])('%s odezvu neměří, tak ho nenabízí', (type) => {
    stubApi();
    renderDialog({ monitor: monitor({ type }), tab: 'alerts' });
    expect(limit()).toBeNull();
  });

  it('server ho nenabízí a dřív uložený limit uložením zmizí', async () => {
    const saves = stubApi();
    renderDialog({ monitor: monitor({ type: 'vps', latencyThresholdMs: 250 }), tab: 'alerts' });
    expect(limit()).toBeNull();

    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    expect(saves[0]).toMatchObject({ type: 'vps', latency_threshold_ms: null });
  });
});

describe('Editor monitoru: sledované procesy', () => {
  // Only a server's own report decides its state. TeamSpeak is checked from
  // outside, and a process missing there is a finding, never an outage.
  it.each([
    ['vps', 'monitor bude označen jako DOWN'],
    ['teamspeak', 'monitor kvůli tomu DOWN nebude a zpráva nepřijde'],
  ])('%s řekne, co se stane, když proces nepoběží', (type, says) => {
    stubApi();
    renderDialog({ monitor: monitor({ type }), tab: 'advanced' });
    const field = screen.getByLabelText('Sledované procesy (čárkou oddělené)');
    expect(field.parentElement?.textContent).toContain(says);
  });
});

describe('Editor monitoru: automatický restart WAN', () => {
  const box = () => screen.queryByRole<HTMLInputElement>('checkbox', { name: /restartovat ji automaticky/ });
  const router = (extra: Partial<ApiMonitor>) =>
    monitor({ type: 'openwrt', target: '', remoteActionsEnabled: true, allowedActions: ['restart_wan'], ...extra });

  it('nabízí se jen s povolenou akcí Restartovat WAN', () => {
    stubApi();
    renderDialog({ monitor: router({ allowedActions: ['renew_dhcp'] }), tab: 'advanced' });
    expect(box()).toBeNull();
    fireEvent.click(screen.getByRole('checkbox', { name: /Restartovat WAN/ }));
    expect(box()?.checked).toBe(false);
    fireEvent.click(screen.getByRole('checkbox', { name: /vzdálené akce/ }));
    expect(box()).toBeNull();
  });

  it.each([
    ['vypnutý se zapne', false, 1],
    ['zapnutý se vypne', true, 0],
  ])('%s', async (_label, stored, sent) => {
    const saves = stubApi();
    renderDialog({ monitor: router({ restartWan: stored }), tab: 'advanced' });
    expect(box()?.checked).toBe(stored);
    fireEvent.click(box() as HTMLInputElement);

    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    expect(saves[0]).toMatchObject({ allowed_actions: ['restart_wan'], restart_wan: sent });
  });

  it('starší server, který ho nezná, ho ani nedostane', async () => {
    const saves = stubApi();
    renderDialog({ monitor: router({}), tab: 'advanced' });
    expect(box()?.checked).toBe(false);

    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    expect('restart_wan' in saves[0]).toBe(false);
  });
});

describe('Editor monitoru: ověřování certifikátu', () => {
  const box = () => screen.queryByRole<HTMLInputElement>('checkbox', { name: 'Ověřovat certifikát' });

  it('je jen u webu', () => {
    stubApi();
    renderDialog({ monitor: monitor({ type: 'port' }), tab: 'advanced' });
    expect(box()).toBeNull();
  });

  it.each([
    ['zapnuté se vypne', true, 0],
    ['vypnuté se zapne', false, 1],
  ])('%s', async (_label, stored, sent) => {
    const saves = stubApi();
    renderDialog({ monitor: monitor({ type: 'web', certCheck: stored }), tab: 'advanced' });
    expect(box()?.checked).toBe(stored);
    fireEvent.click(box() as HTMLInputElement);

    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    expect(saves[0]).toMatchObject({ type: 'web', cert_check: sent });
  });

  it('dokud na něj nikdo neklikne, neznámá hodnota se neposílá', async () => {
    const saves = stubApi();
    renderDialog({ monitor: monitor({ type: 'web' }), tab: 'advanced' });
    expect(box()?.checked).toBe(true);

    save();
    await waitFor(() => expect(saves).toHaveLength(1), SAVE_WAIT);
    expect('cert_check' in saves[0]).toBe(false);
  });
});

describe('Editor monitoru: panel hostingu', () => {
  const asked = () => askedFor('hosting_link');

  it.each(['vps', 'teamspeak', 'minecraft', 'port'])('typ %s se zeptá na panel svého zařízení', (type) => {
    stubApi();
    renderDialog({ monitor: monitor({ type }), tab: 'advanced' });
    expect(screen.getByRole('heading', { name: 'Panel hostingu' })).toBeTruthy();
    expect(asked()).toEqual([expect.stringMatching(/action=hosting_link&asset_id=42$/)]);
  });

  it.each([
    ['router', { monitor: monitor({ type: 'openwrt' }) }],
    ['web', { monitor: monitor({ type: 'web' }) }],
    ['nový monitor, který ještě zařízení nemá', { monitor: null }],
    ['monitor bez zařízení', { monitor: monitor({ type: 'vps', assetId: null }) }],
    ['účet bez role administrátora', { monitor: monitor({ type: 'vps' }), isAdmin: false }],
  ])('%s ho nenabízí', (_label, props) => {
    stubApi();
    renderDialog({ ...props, tab: 'advanced' });
    expect(screen.queryByRole('heading', { name: 'Panel hostingu' })).toBeNull();
    expect(asked()).toEqual([]);
  });
});
