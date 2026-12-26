// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { appApi } from '@/api/app-api';
import { AskDialog } from './ask-dialog';
import { MaintenanceToggle } from './maintenance-toggle';

vi.mock('@/api/use-session', () => ({ useSession: () => ({ isAdmin: true }) }));

/**
 * Maintenance silences a monitor, so a question the admin backed out of must
 * not start one. Only its button does, with or without a description.
 */
describe('MaintenanceToggle', () => {
  let toggle: ReturnType<typeof vi.spyOn>;
  beforeEach(() => {
    toggle = vi.spyOn(appApi, 'toggleMaintenance').mockResolvedValue(undefined as never);
  });
  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  const press = (active: boolean, onChanged?: () => void) => {
    render(
      <LanguageProvider>
        <MaintenanceToggle monitorId={7} active={active} onChanged={onChanged} />
        <AskDialog />
      </LanguageProvider>
    );
    fireEvent.click(screen.getByRole('button'));
  };
  /** Answers the question, with a description or without. */
  const answer = async (button: string, description?: string) => {
    await screen.findByRole('alertdialog', { name: 'Zapnout údržbu' });
    if (description) fireEvent.change(screen.getByLabelText(/^Popis údržby/), { target: { value: description } });
    fireEvent.click(screen.getByRole('button', { name: button }));
  };

  it('does nothing when the question is cancelled', async () => {
    const changed = vi.fn();
    press(false, changed);
    await answer('Zrušit', 'Výměna disku');
    await new Promise((r) => setTimeout(r, 0));
    expect(toggle).not.toHaveBeenCalled();
    expect(changed).not.toHaveBeenCalled();
    expect((screen.getByRole('button') as HTMLButtonElement).disabled).toBe(false);
  });

  it('starts with the description typed', async () => {
    const changed = vi.fn();
    press(false, changed);
    await answer('Zapnout údržbu', 'Výměna disku');
    await waitFor(() => expect(changed).toHaveBeenCalled());
    expect(toggle).toHaveBeenCalledWith([7], true, 'Výměna disku');
  });

  it('starts without a description', async () => {
    press(false);
    await answer('Zapnout údržbu');
    await waitFor(() => expect(toggle).toHaveBeenCalledWith([7], true, ''));
  });

  it('ends without asking anything', async () => {
    press(true);
    await waitFor(() => expect(toggle).toHaveBeenCalledWith([7], false, ''));
    expect(screen.queryByRole('alertdialog')).toBeNull();
  });
});
