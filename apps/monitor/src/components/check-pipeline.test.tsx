// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { CheckPipeline } from './check-pipeline';

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

function renderStages(tls: Record<string, unknown>) {
  const stages = { tcp: { ok: true, time_ms: 9 }, tls: { ok: true, time_ms: 14, ...tls } };
  vi.stubGlobal(
    'fetch',
    vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ stages }) } as Response))
  );
  render(
    <LanguageProvider>
      <CheckPipeline monitorId={4} />
    </LanguageProvider>
  );
}

it('čas kontroly je v pásmu návštěvníka, ne se serverovým posunem', async () => {
  const at = new Date(2026, 11, 27, 9, 12, 3);
  vi.stubGlobal(
    'fetch',
    vi.fn(() =>
      Promise.resolve({
        ok: true,
        status: 200,
        json: () => Promise.resolve({ stages: { tcp: { ok: true, time_ms: 9 } }, checkedAt: at.toISOString() }),
      } as Response)
    )
  );
  render(
    <LanguageProvider>
      <CheckPipeline monitorId={4} />
    </LanguageProvider>
  );
  expect(await screen.findByText('2026-12-27 09:12')).toBeTruthy();
});

describe('Rozpad kontroly: certifikát', () => {
  it('u TLS řekne, co je na certifikátu špatně a na kterém serveru', async () => {
    renderStages({ state: 'name', host: 'www.example.cz' });
    expect(await screen.findByText('Certifikát: Je vystavený na jiné jméno (www.example.cz)')).toBeTruthy();
  });

  it.each(['ok', 'off', null])('stav %s nic nepřidá', async (state) => {
    renderStages({ state, host: null });
    expect(await screen.findByText('TLS handshake')).toBeTruthy();
    expect(screen.queryByText(/^Certifikát:/)).toBeNull();
  });
});
