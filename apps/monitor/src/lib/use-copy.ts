import * as React from 'react';
import { useLanguage } from '@/context/language-context';

/**
 * Copying that says how it went. A browser has a clipboard on https only, so
 * on plain http the buttons threw, stayed silent, or said "copied" about
 * nothing and the person pasted whatever was there before.
 *
 * `id` tells the buttons of one component apart. A success is said for two
 * seconds, a failure until the next try: somebody copies by hand meanwhile.
 */
export function useCopy() {
  const { t } = useLanguage();
  const [last, setLast] = React.useState<{ id: string; ok: boolean } | null>(null);

  React.useEffect(() => {
    if (!last?.ok) return;
    const timer = window.setTimeout(() => setLast(null), 2000);
    return () => window.clearTimeout(timer);
  }, [last]);

  const copy = async (text: string, id = '') => {
    try {
      await navigator.clipboard.writeText(text);
      setLast({ id, ok: true });
    } catch {
      setLast({ id, ok: false });
    }
  };
  const copied = (id = '') => last?.id === id && last.ok;
  const copyFailed = (id = '') => last?.id === id && !last.ok;
  /** What the button says: its own words, or how the last try went. */
  const copyLabel = (idle: string, id = '') =>
    copied(id)
      ? t('common.copied', 'Zkopírováno')
      : copyFailed(id)
        ? t('common.copy_failed', 'Zkopírujte ručně')
        : idle;
  return { copy, copied, copyFailed, copyLabel };
}
