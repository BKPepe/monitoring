/**
 * Adds a Copy button to every command (.code) on the page.
 *
 * The buttons are created here rather than written into the markup: copying
 * needs JavaScript anyway, and a button that cannot work should not render.
 * A failed copy says so on the button instead of only logging to the console.
 */
export interface CopyLabels {
  copy: string;
  copied: string;
  failed: string;
}

const RESET_AFTER_MS = 2000;

export function addCopyButtons(labels: CopyLabels, root: ParentNode = document): void {
  for (const block of root.querySelectorAll<HTMLElement>('.code')) {
    const code = block.querySelector('code');
    if (!code || block.querySelector(':scope > .copy-code-btn')) continue;

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'copy-code-btn';
    button.textContent = labels.copy;
    let timer: ReturnType<typeof setTimeout> | undefined;

    button.addEventListener('click', async () => {
      let ok = true;
      try {
        await navigator.clipboard.writeText(code.textContent ?? '');
      } catch {
        ok = false;
      }
      button.textContent = ok ? labels.copied : labels.failed;
      button.dataset.state = ok ? 'copied' : 'failed';
      clearTimeout(timer);
      timer = setTimeout(() => {
        button.textContent = labels.copy;
        delete button.dataset.state;
      }, RESET_AFTER_MS);
    });

    block.append(button);
  }
}
