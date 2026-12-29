// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { ProcessCulprits } from './process-culprits';

const ran = (name: string) => ({
  enabled: true,
  pruned: false,
  from: '10:00',
  to: '10:20',
  samples: [{ at: '10:05', name, pid: 7, cpuPct: 81.3, ramMb: 12.6 }],
});
const show = (at: number | null) => (
  <LanguageProvider>
    <ProcessCulprits monitorId={6} kind="cpu" at={at} />
  </LanguageProvider>
);

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Co v tu chvíli běželo', () => {
  it('selhaný dotaz to řekne a jde ho zopakovat', async () => {
    let answer = new Response('', { status: 500 });
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => answer)
    );
    render(show(1000));
    expect((await screen.findByRole('alert')).textContent).toContain('Nepodařilo se načíst.');
    answer = new Response(JSON.stringify(ran('mysqld')));
    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
    expect(await screen.findByText('mysqld')).toBeTruthy();
    expect(screen.getByText('81,3 %')).toBeTruthy();
    expect(screen.getByText('12,6 MB')).toBeTruthy();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('u jiného okamžiku nestojí procesy toho předchozího', async () => {
    const answers: ((body: Response) => void)[] = [];
    vi.stubGlobal(
      'fetch',
      vi.fn(() => new Promise((done) => answers.push(done)))
    );
    const { rerender } = render(show(1000));
    await act(async () => answers[0](new Response(JSON.stringify(ran('mysqld')))));
    expect(screen.getByText('mysqld')).toBeTruthy();
    rerender(show(2000));
    expect(screen.queryByText('mysqld')).toBeNull();
    expect(screen.getByText('Hledám, co běželo…')).toBeTruthy();
    await act(async () => answers[1](new Response(JSON.stringify(ran('php-fpm')))));
    expect(screen.getByText('php-fpm')).toBeTruthy();
    rerender(show(null));
    expect(screen.queryByText('php-fpm')).toBeNull();
  });
});
