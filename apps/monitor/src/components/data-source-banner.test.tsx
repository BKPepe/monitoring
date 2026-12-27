// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { DataSourceBanner } from './data-source-banner';

afterEach(cleanup);

describe('DataSourceBanner', () => {
  it('řekne důvod z požadavku stránky a dá zkusit znovu, bez chyby mlčí', () => {
    const reload = vi.fn();
    const at = (error: Error | null) => (
      <LanguageProvider>
        <DataSourceBanner error={error} reload={reload} />
      </LanguageProvider>
    );
    const { rerender } = render(at(new Error('HTTP 500')));
    const banner = screen.getByRole('alert');
    expect(banner.textContent).toContain('Stav infrastruktury se nepodařilo načíst');
    expect(banner.textContent).toContain('HTTP 500');
    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
    expect(reload).toHaveBeenCalledOnce();

    rerender(at(null));
    expect(screen.queryByRole('alert')).toBeNull();
  });
});
