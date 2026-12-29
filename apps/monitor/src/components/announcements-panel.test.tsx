// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { appApi } from '@/api/app-api';
import { ShellProvider, useShellUnsaved } from '@/components/layout/shell-context';
import { LanguageProvider } from '@/context/language-context';
import type { Announcement } from '@/lib/announcements';
import { setAsker, type Question } from '@/lib/ask';
import { AnnouncementForm, AnnouncementList } from './announcements-panel';

// Not a whole minute: the field drops the seconds, and "1 hodina" has to stay an hour.
const NOW = new Date('2026-12-26T20:15:37').getTime();
const local = (value: string) => new Date(value).toISOString();
const RUNNING: Announcement = {
  id: 7,
  message: 'V neděli stěhujeme server.',
  messageEn: 'We are moving on Sunday.',
  kind: 'warning',
  createdAtIso: local('2026-12-26T19:00'),
  endsAtIso: local('2026-12-28T12:00'),
  createdBy: 'admin',
};

beforeEach(() => {
  vi.spyOn(Date, 'now').mockReturnValue(NOW);
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
});
afterEach(() => {
  cleanup();
  setAsker(null);
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe('Formulář oznámení', () => {
  const open = (editing: Announcement | null = null) => {
    const save = vi.spyOn(appApi, 'saveAnnouncement').mockResolvedValue({ success: true, id: 1 });
    const onSaved = vi.fn();
    render(<AnnouncementForm editing={editing} onSaved={onSaved} onCancel={() => {}} />, { wrapper: LanguageProvider });
    return { save, onSaved };
  };
  const field = (name: string) => screen.getByLabelText(name) as HTMLInputElement;
  const press = (name: string) => fireEvent.click(screen.getByRole('button', { name }));

  it('konec má předem vyplněný na zítra a jde změnit jedním kliknutím', () => {
    open();
    expect(field('Kdy samo skončí').value).toBe('2026-12-27T20:15');
    expect(screen.getByText('Zmizí 27. 12. 20:15, za 1 den.')).toBeTruthy();
    press('1 hodina');
    expect(screen.getByText('Zmizí 21:15, za 1 hodinu.')).toBeTruthy();
    press('Do půlnoci');
    expect(field('Kdy samo skončí').value).toBe('2026-12-27T00:00');
    press('Týden');
    expect(field('Kdy samo skončí').value).toBe('2027-01-02T20:15');
  });

  it('pošle text a konec jako okamžik se zónou', async () => {
    const { save, onSaved } = open();
    expect(screen.getByRole('button', { name: 'Zveřejnit' })).toHaveProperty('disabled', true);
    fireEvent.change(field('Text oznámení'), { target: { value: '  Večer může být web pomalý. ' } });
    press('Upozornění');
    press('Do půlnoci');
    press('Zveřejnit');
    await waitFor(() => expect(onSaved).toHaveBeenCalled());
    expect(save).toHaveBeenCalledWith({
      message: 'Večer může být web pomalý.',
      messageEn: '',
      kind: 'warning',
      endsAt: local('2026-12-27T00:00'),
    });
  });

  it('co je v něm změněné, o tom ví celá aplikace', () => {
    const Unsaved = () => <output>{useShellUnsaved() ? 'rozepsané' : 'nic'}</output>;
    render(
      <ShellProvider>
        <AnnouncementForm editing={RUNNING} onSaved={() => {}} onCancel={() => {}} />
        <Unsaved />
      </ShellProvider>,
      { wrapper: LanguageProvider }
    );
    const unsaved = () => screen.getByRole('status').textContent;
    expect(unsaved()).toBe('nic');
    press('1 hodina');
    expect(unsaved()).toBe('rozepsané');
    fireEvent.change(field('Kdy samo skončí'), { target: { value: '2026-12-28T12:00' } });
    expect(unsaved()).toBe('nic');
    fireEvent.change(field('Text oznámení'), { target: { value: 'V sobotu stěhujeme server.' } });
    expect(unsaved()).toBe('rozepsané');
  });

  it('konec v minulosti nepustí dál a řekne proč', () => {
    const { save } = open();
    fireEvent.change(field('Text oznámení'), { target: { value: 'Text' } });
    fireEvent.change(field('Kdy samo skončí'), { target: { value: '2026-12-26T20:14' } });
    expect(screen.getByText('Konec musí být v budoucnosti.')).toBeTruthy();
    press('Zveřejnit');
    expect(save).not.toHaveBeenCalled();
  });

  it('úprava začne tím, co platí, a chybu serveru ukáže', async () => {
    const { save, onSaved } = open(RUNNING);
    save.mockRejectedValue(new Error('Oznámení mezitím skončilo. Vytvořte nové.'));
    expect(field('Text oznámení').value).toBe(RUNNING.message);
    expect(field('Anglicky (nepovinné)').value).toBe(RUNNING.messageEn);
    expect(field('Kdy samo skončí').value).toBe('2026-12-28T12:00');
    expect(screen.getByRole('button', { name: 'Upozornění' }).getAttribute('aria-pressed')).toBe('true');
    press('Uložit změny');
    expect(await screen.findByText('Oznámení mezitím skončilo. Vytvořte nové.')).toBeTruthy();
    expect(save.mock.calls[0][0]).toMatchObject({ id: 7, endsAt: RUNNING.endsAtIso });
    expect(onSaved).not.toHaveBeenCalled();
  });
});

describe('Běžící oznámení', () => {
  const list = (onEdit?: (a: Announcement) => void) => {
    const end = vi.spyOn(appApi, 'endAnnouncement').mockResolvedValue({ success: true });
    const onEnded = vi.fn();
    render(<AnnouncementList items={[RUNNING]} now={NOW} onEdit={onEdit} onEnded={onEnded} />, {
      wrapper: LanguageProvider,
    });
    return { end, onEnded };
  };

  it('řekne obě znění, konec i autora, a ukončí až po potvrzení', async () => {
    const asked: Question[] = [];
    let answer: string | null = null;
    setAsker((question) => {
      asked.push(question);
      return Promise.resolve(answer);
    });
    const onEdit = vi.fn();
    const { end, onEnded } = list(onEdit);
    const row = within(screen.getByRole('region', { name: /Oznámení na stavové stránce/ }));
    expect(row.getByText(RUNNING.message)).toBeTruthy();
    expect(row.getByText('We are moving on Sunday.')).toBeTruthy();
    expect(row.getByText('Skončí 28. 12. 12:00, za 1 den 16 hodin · napsal účet admin')).toBeTruthy();
    fireEvent.click(row.getByRole('button', { name: 'Upravit' }));
    expect(onEdit).toHaveBeenCalledWith(RUNNING);

    fireEvent.click(row.getByRole('button', { name: 'Ukončit teď' }));
    await waitFor(() => expect(asked).toHaveLength(1));
    expect(end).not.toHaveBeenCalled();
    answer = '';
    fireEvent.click(row.getByRole('button', { name: 'Ukončit teď' }));
    await waitFor(() => expect(onEnded).toHaveBeenCalled());
    expect(end).toHaveBeenCalledWith(7);
  });

  it('kdo není správce, ho jen čte', () => {
    list();
    expect(screen.getByText(RUNNING.message)).toBeTruthy();
    expect(screen.queryByRole('button')).toBeNull();
  });
});
