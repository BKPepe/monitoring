// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, renderHook, waitFor } from '@testing-library/react';
import { useShellCounts } from './use-shell-counts';

const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

function serve(incidents: () => Response) {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) =>
      Promise.resolve(String(input).includes('action=incidents') ? incidents() : json({}))
    )
  );
}

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('odznak incidentů počítá jako stránka incidentů', () => {
  it('ohlášený incident bez výpadku odznak ukáže', async () => {
    serve(() => json({ incidents: [], manualIncidents: [{ id: 7, status: 'investigating' }] }));
    const { result } = renderHook(() => useShellCounts());
    await waitFor(() => expect(result.current.incidentsState).toBe('ok'));
    expect(result.current.openIncidents).toBe(1);
  });

  it('odpověď bez seznamu záznamů je selhání, ne nula', async () => {
    serve(() => json({ incidents: [] }));
    const { result } = renderHook(() => useShellCounts());
    await waitFor(() => expect(result.current.incidentsState).toBe('failed'));
  });
});

describe('dvě obnovení po sobě', () => {
  /** Answers of action=incidents, in the order they were asked for. */
  let answer: ((r: Response) => Promise<void>)[];
  const open = (n: number) =>
    json({ incidents: [], manualIncidents: Array.from({ length: n }, (_, id) => ({ id, status: 'investigating' })) });
  async function askTwice() {
    answer = [];
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) =>
        String(input).includes('action=incidents')
          ? new Promise<Response>((resolve) => answer.push((r) => act(async () => resolve(r))))
          : Promise.resolve(json({}))
      )
    );
    const { result } = renderHook(() => useShellCounts());
    act(() => void result.current.refresh());
    await waitFor(() => expect(answer).toHaveLength(2));
    return result;
  }

  it.each([
    ['číslo', () => open(2)],
    ['selhání', () => json({}, 500)],
  ])('starší odpověď, která přijde až po novější, nic nepřepíše: %s', async (_name, late) => {
    const shown = await askTwice();
    await answer[1](open(0));
    await answer[0](late());
    expect([shown.current.openIncidents, shown.current.incidentsState]).toEqual([0, 'ok']);
  });

  it('pomalá odpověď platí, i když se už ptá další dotaz', async () => {
    const shown = await askTwice();
    await answer[0](open(2));
    expect(shown.current.openIncidents).toBe(2);
    await answer[1](open(1));
    expect(shown.current.openIncidents).toBe(1);
  });
});
