// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { ask, confirmed, tell } from '@/lib/ask';
import { AskDialog } from './ask-dialog';

/**
 * The questions the browser's confirm, prompt and alert used to ask. An answer
 * is what decides whether something is deleted, so closing the dialog in any
 * way but by its button means no.
 */
beforeEach(() => {
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

const show = (more?: React.ReactNode) =>
  render(
    <LanguageProvider>
      {more}
      <AskDialog />
    </LanguageProvider>
  );
/** Asks, and collects the answer under a name. */
const answers: Record<string, unknown> = {};
const asking = (name: string, question: Promise<unknown>) => {
  delete answers[name];
  void question.then((answer) => (answers[name] = answer));
};
const press = (name: string) => fireEvent.click(screen.getByRole('button', { name }));
const dialog = () => screen.queryByRole('alertdialog');
const remove = () => confirmed({ text: 'Smazat stránku „A? B“? Nejde to vrátit.', action: 'Smazat', danger: true });

describe('AskDialog', () => {
  it('otázka je nadpis, zbytek vysvětlení, a u mazání je vybrané Zrušit', async () => {
    show();
    act(() => asking('delete', remove()));
    const open = await screen.findByRole('alertdialog', { name: 'Smazat stránku „A? B“?' });
    expect(document.getElementById(open.getAttribute('aria-describedby') ?? '')?.textContent).toBe('Nejde to vrátit.');
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Zrušit' }));
    expect(screen.getByRole('button', { name: 'Smazat' }).className).toContain('bg-destructive');
    press('Smazat');
    await waitFor(() => expect(answers).toEqual({ delete: true }));
    expect(dialog()).toBeNull();
  });

  it.each([
    ['Zrušit', () => press('Zrušit')],
    ['Escape', () => fireEvent.keyDown(document.activeElement as Element, { key: 'Escape' })],
  ])('%s znamená ne', async (_name, close) => {
    show();
    act(() => asking('delete', remove()));
    await screen.findByRole('alertdialog');
    close();
    await waitFor(() => expect(answers).toEqual({ delete: false }));
    expect(dialog()).toBeNull();
  });

  it('kde se nic neztratí, je vybrané tlačítko, které pokračuje', async () => {
    show();
    act(() => asking('delete', confirmed({ text: 'Archivovat?', action: 'Archivovat' })));
    const open = await screen.findByRole('alertdialog', { name: 'Archivovat?' });
    expect(open.hasAttribute('aria-describedby')).toBe(false);
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Archivovat' }));
  });

  it('text vrátí i prázdný, povinný čeká, až tam něco je', async () => {
    show();
    act(() => asking('delete', ask({ text: 'Zapnout údržbu', action: 'Zapnout', field: { label: 'Popis' } })));
    expect(document.activeElement).toBe(await screen.findByLabelText('Popis'));
    press('Zapnout');
    await waitFor(() => expect(answers).toEqual({ delete: '' }));

    const field = { label: 'Služba', value: 'kresd', required: true };
    act(() => asking('delete', ask({ text: 'Restartovat službu', action: 'Restartovat', field })));
    const input = (await screen.findByLabelText('Služba')) as HTMLInputElement;
    const go = screen.getByRole('button', { name: 'Restartovat' }) as HTMLButtonElement;
    expect([input.value, go.disabled]).toEqual(['kresd', false]);
    fireEvent.change(input, { target: { value: ' ' } });
    expect(go.disabled).toBe(true);
    fireEvent.change(input, { target: { value: 'nginx' } });
    fireEvent.submit(input);
    await waitFor(() => expect(answers).toEqual({ delete: 'nginx' }));
  });

  it('zpráva se jen zavře', async () => {
    show();
    act(() => asking('delete', tell('Uložení selhalo. Je server v pořádku? Zkuste to znovu.')));
    await screen.findByRole('alertdialog');
    expect(screen.getAllByRole('button').map((b) => b.textContent)).toEqual(['Zavřít']);
    press('Zavřít');
    await waitFor(() => expect(answers).toEqual({ delete: undefined }));
  });

  it('druhá otázka počká na první a každá dostane svou odpověď', async () => {
    show();
    act(() => {
      asking('delete', remove());
      asking('second', ask({ text: 'Druhá', action: 'Ano' }));
    });
    await screen.findByRole('alertdialog', { name: /Smazat stránku/ });
    press('Zrušit');
    await screen.findByRole('alertdialog', { name: 'Druhá' });
    expect(answers).toEqual({ delete: false });
    press('Ano');
    await waitFor(() => expect(answers).toEqual({ delete: false, second: '' }));
    delete answers.second;
  });

  it('po odpovědi se vrátí tam, odkud se ptalo', async () => {
    show(<button onClick={() => asking('delete', remove())}>Odebrat</button>);
    const button = screen.getByRole('button', { name: 'Odebrat' });
    button.focus();
    fireEvent.click(button);
    await screen.findByRole('alertdialog');
    press('Zrušit');
    await waitFor(() => expect(document.activeElement).toBe(button));
  });

  it('nad otevřeným formulářem zavře Escape jen otázku', async () => {
    const closed = vi.fn();
    show(
      <Dialog open onOpenChange={closed}>
        <DialogContent holdsInput={false} aria-describedby={undefined}>
          <DialogTitle>Úprava monitoru</DialogTitle>
          <button onClick={() => asking('delete', remove())}>Odebrat</button>
        </DialogContent>
      </Dialog>
    );
    press('Odebrat');
    await screen.findByRole('alertdialog');
    fireEvent.keyDown(document.activeElement as Element, { key: 'Escape' });
    await waitFor(() => expect(answers).toEqual({ delete: false }));
    expect(closed).not.toHaveBeenCalled();
    expect(await screen.findByRole('dialog', { name: 'Úprava monitoru' })).toBeTruthy();
  });

  it('i nad otevřeným formulářem je vybrané tlačítko, které pokračuje', async () => {
    show(
      <Dialog open>
        <DialogContent holdsInput={false} aria-describedby={undefined}>
          <DialogTitle>Úprava monitoru</DialogTitle>
          <button onClick={() => asking('delete', confirmed({ text: 'Archivovat?', action: 'Archivovat' }))}>
            Pryč
          </button>
        </DialogContent>
      </Dialog>
    );
    const button = screen.getByRole('button', { name: 'Pryč' });
    button.focus();
    fireEvent.click(button);
    await screen.findByRole('alertdialog');
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Archivovat' }));
  });

  it('odchod ze stránky odpoví ne, a bez dialogu se neptá nikdo', async () => {
    const page = show();
    act(() => asking('delete', remove()));
    await screen.findByRole('alertdialog');
    page.unmount();
    await waitFor(() => expect(answers).toEqual({ delete: false }));
    expect(await remove()).toBe(false);
  });
});
