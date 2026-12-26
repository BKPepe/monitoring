/**
 * Runs `run` every `ms` while the tab is on screen, and at once when it comes
 * back after a missed turn. A tab in the background kept asking the server
 * every minute for figures nobody saw. Returns the function that stops it.
 *
 * Not for the public status page: its title counts the outages, and that is
 * read while the tab is in the background.
 */
export function everyWhileVisible(run: () => void, ms: number): () => void {
  let missed = false;
  const id = window.setInterval(() => {
    if (document.visibilityState === 'hidden') missed = true;
    else run();
  }, ms);
  const onChange = () => {
    if (!missed || document.visibilityState === 'hidden') return;
    missed = false;
    run();
  };
  document.addEventListener('visibilitychange', onChange);
  return () => {
    window.clearInterval(id);
    document.removeEventListener('visibilitychange', onChange);
  };
}
