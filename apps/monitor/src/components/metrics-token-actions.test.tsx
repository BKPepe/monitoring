// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { MetricsTokenActions } from './metrics-token-actions';

/**
 * W2-7: the Prometheus token moved to Settings → Integrace. A working token
 * is replaced only after a confirmation, and the new address is shown once.
 */
const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

function renderActions(configured: boolean, onGenerated = vi.fn()) {
  render(
    <LanguageProvider>
      <MetricsTokenActions configured={configured} onGenerated={onGenerated} />
    </LanguageProvider>
  );
  return onGenerated;
}

describe('Prometheus token v Nastavení (W2-7)', () => {
  it('nastavený token se nahradí až po potvrzení; nová adresa je vidět jednou', async () => {
    const fetchMock = vi.fn(async () => json({ success: true, metricsToken: 'abcd1234' }));
    vi.stubGlobal('fetch', fetchMock);
    const onGenerated = renderActions(true);

    fireEvent.click(screen.getByRole('button', { name: 'Vygenerovat nový token' }));
    expect(fetchMock).not.toHaveBeenCalled();
    expect(screen.getByText(/Starý token přestane platit hned/)).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: 'Vygenerovat nový' }));
    expect(await screen.findByText(/status\/metrics\.php\?token=abcd1234$/)).toBeTruthy();
    expect(String((fetchMock.mock.calls[0] as unknown[])[0])).toContain('action=generate_metrics_token');
    expect(onGenerated).toHaveBeenCalledWith('abcd1234');
  });

  // "Kopírovat URL metrik" saved everything typed in the settings, and the
  // form loaded again took the address away before anybody had it.
  it('žádné z tlačítek neuloží formulář, ve kterém stojí', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => json({ success: true, metricsToken: 'abcd1234' }))
    );
    vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText: vi.fn(async () => {}) } });
    const submit = vi.fn((e: React.FormEvent) => e.preventDefault());
    render(
      <LanguageProvider>
        <form onSubmit={submit}>
          <MetricsTokenActions configured onGenerated={vi.fn()} />
        </form>
      </LanguageProvider>
    );
    const press = (name: string) => fireEvent.click(screen.getByRole('button', { name }));
    press('Vygenerovat nový token');
    press('Zrušit');
    press('Vygenerovat nový token');
    press('Vygenerovat nový');
    await screen.findByText(/token=abcd1234$/);
    press('Kopírovat URL metrik');
    expect(await screen.findByRole('button', { name: 'Zkopírováno!' })).toBeTruthy();
    expect(submit).not.toHaveBeenCalled();
  });

  it('bez tokenu se aktivuje jedním klikem; chyba serveru se řekne', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => json({ error: 'Přístup odepřen — vyžadována role administrátora.' }, 403))
    );
    const onGenerated = renderActions(false);

    fireEvent.click(screen.getByRole('button', { name: 'Aktivovat Prometheus token (1-klik)' }));
    expect(await screen.findByText('Přístup odepřen — vyžadována role administrátora.')).toBeTruthy();
    expect(onGenerated).not.toHaveBeenCalled();
  });
});
