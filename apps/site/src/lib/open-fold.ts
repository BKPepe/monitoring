/**
 * A link to a closed line opens it. Older links to the site end with #id of
 * a section that is a <details> now, and the browser itself opens one only
 * for something inside it.
 */
export function openFold(hash: string, doc: Document = document): void {
  let id = hash.slice(1);
  try {
    id = decodeURIComponent(id);
  } catch {
    // "#%" is no valid address of anything, the text itself may still be one.
  }
  const target = id ? doc.getElementById(id) : null;
  if (!target) return;
  let opened = false;
  for (let el: Element | null = target; el; el = el.parentElement) {
    if (el.tagName === 'DETAILS' && !el.hasAttribute('open')) {
      el.setAttribute('open', '');
      opened = true;
    }
  }
  if (opened) target.scrollIntoView();
}

/** On load, when the address changes, and on a second click on the same link, which changes nothing. */
export function watchFolds(): void {
  openFold(location.hash);
  window.addEventListener('hashchange', () => openFold(location.hash));
  document.addEventListener('click', (event) => {
    const link = event.target instanceof Element ? event.target.closest('a') : null;
    if (link && link.hash && link.hash === location.hash && link.pathname === location.pathname) openFold(link.hash);
  });
}

/** The button that opens every line of the page, and closes them when all are open. */
export function openAllButton(button: HTMLButtonElement, words: { open: string; close: string }): void {
  const folds = [...document.querySelectorAll<HTMLDetailsElement>('details.fold')];
  const allOpen = () => folds.every((fold) => fold.hasAttribute('open'));
  const sync = () => {
    button.textContent = allOpen() ? words.close : words.open;
  };
  button.addEventListener('click', () => {
    const open = !allOpen();
    for (const fold of folds) fold.toggleAttribute('open', open);
    sync();
  });
  for (const fold of folds) fold.addEventListener('toggle', sync);
  button.hidden = false;
  sync();
}
