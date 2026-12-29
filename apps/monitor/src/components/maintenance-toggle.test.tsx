// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { appApi, type ApiMonitor } from '@/api/app-api';
import { fieldStamp } from '@/lib/local-stamp';
import { maintenanceState } from '@/lib/maintenance';
import { MaintenanceToggle } from './maintenance-toggle';

vi.mock('@/api/use-session', () => ({ useSession: () => ({ isAdmin: true }) }));

/** A window as the list sends it: minutes from now, with the zone. */
const at = (mins: number) => new Date(Date.now() + mins * 60_000).toISOString();
const row = (id: number, name: string, over: Partial<ApiMonitor> = {}) =>
  ({ id, name, type: 'web', status: 'up', maintenance: false, isPublic: false, ...over }) as ApiMonitor;
const server = (over: Partial<ApiMonitor> = {}) => row(7, 'web01', { type: 'vps', ...over });

let startSpy: ReturnType<typeof vi.spyOn>;
let endSpy: ReturnType<typeof vi.spyOn>;
beforeEach(() => {
  startSpy = vi.spyOn(appApi, 'startMaintenance').mockResolvedValue([]);
  endSpy = vi.spyOn(appApi, 'endMaintenance').mockResolvedValue({ success: true });
});
afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

const press = (monitor: ApiMonitor, services: ApiMonitor[] = [], onChanged?: () => void) => {
  render(
    <LanguageProvider>
      <MaintenanceToggle
        monitor={monitor}
        state={maintenanceState(monitor, Date.now())}
        services={services}
        onChanged={onChanged}
      />
    </LanguageProvider>
  );
  fireEvent.click(screen.getByRole('button'));
};
const question = (name = 'Zapnout údržbu') => screen.findByRole('dialog', { name });
const answer = async (button: string, title?: string) => {
  fireEvent.click(within(await question(title)).getByRole('button', { name: button }));
};
const describeIt = (value: string) => fireEvent.change(screen.getByLabelText(/^Popis údržby/), { target: { value } });
const boxes = () =>
  screen
    .queryAllByRole('checkbox')
    .map((box) => [(box.closest('label') as HTMLElement).textContent, (box as HTMLInputElement).checked]);

/**
 * Maintenance silences a monitor, so a question the admin backed out of must
 * not start one. Only its button does, with or without a description.
 */
describe('MaintenanceToggle', () => {
  it('does nothing when the question is cancelled', async () => {
    const changed = vi.fn();
    press(server(), [], changed);
    await question();
    describeIt('Výměna disku');
    await answer('Zrušit');
    await new Promise((r) => setTimeout(r, 0));
    expect(startSpy).not.toHaveBeenCalled();
    expect(changed).not.toHaveBeenCalled();
    expect((screen.getByRole('button') as HTMLButtonElement).disabled).toBe(false);
  });

  it('starts with the description typed', async () => {
    const changed = vi.fn();
    press(server(), [], changed);
    await question();
    describeIt(' Výměna disku ');
    await answer('Zapnout údržbu');
    await waitFor(() => expect(changed).toHaveBeenCalled());
    expect(startSpy).toHaveBeenCalledWith(7, 'Výměna disku', null, []);
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('starts without a description, and lasts until somebody ends it', async () => {
    press(server());
    await question();
    expect(screen.getByText('Trvá, dokud ji neukončíte.')).toBeTruthy();
    expect(boxes()).toEqual([]);
    await answer('Zapnout údržbu');
    await waitFor(() => expect(startSpy).toHaveBeenCalledWith(7, '', null, []));
  });

  it('ends without asking anything', async () => {
    const changed = vi.fn();
    press(server({ maintenance: true, maintenanceStart: at(-30) }), [row(8, 'Hlas')], changed);
    await waitFor(() => expect(changed).toHaveBeenCalled());
    expect(endSpy).toHaveBeenCalledWith([7]);
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('says why it could not end', async () => {
    endSpy.mockRejectedValue(new Error('Údržbu se nepodařilo přepnout.'));
    press(server({ maintenance: true, maintenanceStart: at(-30) }));
    expect(await screen.findByText('Údržbu se nepodařilo přepnout.')).toBeTruthy();
    expect((screen.getByRole('button') as HTMLButtonElement).disabled).toBe(false);
  });
});

describe('the end of a maintenance', () => {
  it('is one click away and goes out as a moment', async () => {
    press(server());
    await question();
    const before = Date.now();
    fireEvent.click(screen.getByRole('button', { name: '2 hodiny' }));
    expect(screen.getByText(/^Skončí .+, za 2 hodiny$/)).toBeTruthy();
    await answer('Zapnout údržbu');
    await waitFor(() => expect(startSpy).toHaveBeenCalled());
    const ends = startSpy.mock.calls[0][2] as Date;
    // The field holds whole minutes.
    expect(ends.getTime() - before).toBeGreaterThan(118 * 60_000);
    expect(ends.getTime() - before).toBeLessThanOrEqual(120 * 60_000);
  });

  it('can be taken back', async () => {
    press(server());
    await question();
    fireEvent.click(screen.getByRole('button', { name: '1 hodina' }));
    fireEvent.click(screen.getByRole('button', { name: 'Bez konce' }));
    expect(screen.getByText('Trvá, dokud ji neukončíte.')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Bez konce' })).toBeNull();
    await answer('Zapnout údržbu');
    await waitFor(() => expect(startSpy).toHaveBeenCalledWith(7, '', null, []));
  });

  it('that has passed cannot be sent', async () => {
    press(server());
    await question();
    fireEvent.change(screen.getByLabelText('Konec (nepovinné)'), {
      target: { value: fieldStamp(new Date(Date.now() - 3_600_000)) },
    });
    expect(screen.getByText('Konec musí být v budoucnosti.')).toBeTruthy();
    const go = within(await question()).getByRole('button', { name: 'Zapnout údržbu' }) as HTMLButtonElement;
    expect(go.disabled).toBe(true);
  });

  it('goes to the server with its zone', async () => {
    vi.restoreAllMocks();
    const fetchMock = vi.fn((_url: RequestInfo | URL, _init?: RequestInit) =>
      Promise.resolve(new Response(JSON.stringify({ csrfToken: 't', success: true, kept: [9] })))
    );
    vi.stubGlobal('fetch', fetchMock);
    try {
      await appApi.getSession();
      const ends = new Date('2030-01-02T03:04:00+05:45');
      expect(await appApi.startMaintenance(7, 'Výměna disku', ends, [8, 9])).toEqual([9]);
      const sent = fetchMock.mock.calls.find(([url]) => String(url).includes('toggle_maintenance'));
      expect(JSON.parse(String(sent?.[1]?.body))).toEqual({
        monitor_ids: [7],
        services: [8, 9],
        maintenance: true,
        description: 'Výměna disku',
        maintenance_end: '2030-01-01T21:19:00.000Z',
      });
    } finally {
      vi.unstubAllGlobals();
    }
  });
});

describe('the services of a server', () => {
  const services = () => [
    row(8, 'Hlas', { type: 'teamspeak' }),
    row(9, 'Portál', { isPublic: true }),
    row(10, 'Stará služba', { status: 'paused' }),
    row(11, 'Minecraft', { maintenance: true, maintenanceStart: at(-60), maintenanceEnd: at(60) }),
    row(12, 'Broker', { maintenance: true, maintenanceStart: at(1500), maintenanceEnd: null }),
  ];

  it('go into maintenance with it, except the ones taken out', async () => {
    press(server(), services());
    const window = await question();
    expect(within(window).getByRole('group', { name: 'Služby na tomto serveru' })).toBeTruthy();
    // A paused one is not watched, and one with a window of its own is no choice.
    expect(boxes()).toEqual([
      ['Hlas · TeamSpeak server', true],
      ['Portál · Web (HTTP/S)', true],
    ]);
    fireEvent.click(screen.getByRole('checkbox', { name: /Portál/ }));
    await answer('Zapnout údržbu');
    await waitFor(() => expect(startSpy).toHaveBeenCalledWith(7, '', null, [8]));
  });

  it('that have a maintenance of their own keep it, and one that has not begun still reports', async () => {
    press(server(), services());
    await question();
    expect(screen.getByText(/^Minecraft: údržbu už má \(.+ – .+\), ta zůstane beze změny\.$/)).toBeTruthy();
    expect(
      screen.getByText(
        /^Broker: údržba je naplánovaná \(od .+, bez konce\) a zůstane beze změny\. Dokud nezačne, výpadky se hlásí\.$/
      )
    ).toBeTruthy();
  });

  it('decide who reads the description', async () => {
    press(server(), services());
    await question();
    expect(screen.getByText('Návštěvníci stavové stránky ho uvidí u: Portál')).toBeTruthy();
    fireEvent.click(screen.getByRole('checkbox', { name: /Portál/ }));
    expect(screen.getByText('Na stavové stránce vidět nebude.')).toBeTruthy();
    cleanup();
    press(server({ isPublic: true }), services());
    await question();
    expect(screen.getByText('Uvidí ho i návštěvníci stavové stránky.')).toBeTruthy();
  });

  it('whose maintenance was planned meanwhile are named', async () => {
    startSpy.mockResolvedValue([9]);
    press(server(), services());
    await question();
    await answer('Zapnout údržbu');
    expect(await screen.findByText('Vlastní údržba zůstala: Portál')).toBeTruthy();
  });

  it('leave the question open when the server refuses', async () => {
    startSpy.mockRejectedValue(new Error('Monitor je archivovaný a nejde upravovat.'));
    press(server(), services());
    await question();
    describeIt('Výměna disku');
    await answer('Zapnout údržbu');
    expect(await screen.findByText('Monitor je archivovaný a nejde upravovat.')).toBeTruthy();
    expect((screen.getByLabelText(/^Popis údržby/) as HTMLInputElement).value).toBe('Výměna disku');
    const go = within(await question()).getByRole('button', { name: 'Zapnout údržbu' }) as HTMLButtonElement;
    expect(go.disabled).toBe(false);
  });

  it('are asked about at its end, those that began with it are ticked', async () => {
    // As the server sends them: seconds and its own zone. The form has saved
    // web01 since, so its window begins at the whole minute.
    const own = { maintenance: true, maintenanceStart: '2026-12-01T22:00:00+01:00' };
    press(server({ maintenance: true, maintenanceStart: '2026-12-02T10:00:00+01:00' }), [
      row(8, 'Hlas', { maintenance: true, maintenanceStart: '2026-12-02T10:00:37+01:00' }),
      row(9, 'Portál', own),
      row(10, 'Broker'),
    ]);
    await question('Ukončit údržbu');
    expect(endSpy).not.toHaveBeenCalled();
    expect(boxes().map(([text, on]) => [String(text).split(' · ')[0], on])).toEqual([
      ['Hlas', true],
      ['Portál', false],
    ]);
    expect(String(boxes()[1][0])).toMatch(/od .+, bez konce$/);
    await answer('Ukončit údržbu', 'Ukončit údržbu');
    await waitFor(() => expect(endSpy).toHaveBeenCalledWith([7, 8]));
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('can end with it or stay, as ticked', async () => {
    const window = { maintenance: true, maintenanceStart: at(-60) };
    press(server(window), [row(8, 'Hlas', window), row(9, 'Portál', { ...window, maintenanceStart: at(-600) })]);
    await question('Ukončit údržbu');
    fireEvent.click(screen.getByRole('checkbox', { name: /Hlas/ }));
    fireEvent.click(screen.getByRole('checkbox', { name: /Portál/ }));
    await answer('Ukončit údržbu', 'Ukončit údržbu');
    await waitFor(() => expect(endSpy).toHaveBeenCalledWith([7, 9]));
  });
});
