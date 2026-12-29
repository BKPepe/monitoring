import * as React from 'react';
import { useNavigate } from 'react-router';
import { Search } from 'lucide-react';
import { appApi, type ApiMonitor } from '@/api/app-api';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { ErrorState, LoadingState } from '@/components/ui/states';
import { monitorAddress } from '@/lib/monitor-type';
import { plainText } from '@/lib/plain-text';
import { cn } from '@/lib/utils';
import { useLanguage } from '@/context/language-context';
import { ADMIN_NAV, PRIMARY_NAV, routeMeta } from './nav-config';

/** A page or a monitor the search leads to. */
interface SearchResult {
  to: string;
  label: string;
  group: string;
  hint: string;
}

/** The pages no menu lists. */
const OTHER_PAGES = ['/incidents/checks', '/profile'];

/**
 * Global search in the header (⌘K / Ctrl+K): the app's pages and the monitors.
 *
 * It asks for the monitors whenever it opens. The app stays open for days, and
 * a list from its first minute did not know a monitor added since then.
 */
export function SearchCommand({ isAdmin }: { isAdmin: boolean }) {
  const { t } = useLanguage();
  const navigate = useNavigate();
  const [open, setOpen] = React.useState(false);
  const [query, setQuery] = React.useState('');
  const [activeIndex, setActiveIndex] = React.useState(0);
  const listRef = React.useRef<HTMLDivElement>(null);
  const placeholder = t('search.placeholder', 'Hledat monitory, stránky…');

  // null until the first answer. Later the last list stays while the next is on its way.
  const [monitors, setMonitors] = React.useState<ApiMonitor[] | null>(null);
  const [failed, setFailed] = React.useState(false);
  React.useEffect(() => {
    if (!open) return;
    let active = true;
    appApi.getMonitors().then(
      (list) => {
        if (!active) return;
        setMonitors(list);
        setFailed(false);
      },
      () => {
        if (active) setFailed(true);
      }
    );
    return () => {
      active = false;
    };
  }, [open]);

  const results = React.useMemo<SearchResult[]>(() => {
    const menu = [...PRIMARY_NAV, ...(isAdmin ? ADMIN_NAV : [])].map((item) => item.to);
    const pages = [...menu, ...OTHER_PAGES].map((to) => {
      const meta = routeMeta(to);
      return {
        to,
        label: meta ? t(meta.titleKey, meta.fallback) : to,
        group: t('search.group_pages', 'Stránky'),
        hint: to,
      };
    });
    return pages.concat(
      (monitors ?? []).map((m) => ({
        to: `/infrastructure/${m.id}`,
        label: m.name,
        group: t('search.group_monitors', 'Monitory'),
        hint: monitorAddress(m),
      }))
    );
  }, [t, isAdmin, monitors]);

  React.useEffect(() => {
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key.toLowerCase() === 'k' && (event.metaKey || event.ctrlKey)) {
        // The browser has its own Ctrl+K behaviour (focus the address bar).
        event.preventDefault();
        setOpen((prev) => !prev);
      }
    };
    document.addEventListener('keydown', onKeyDown);
    return () => document.removeEventListener('keydown', onKeyDown);
  }, []);

  const needle = plainText(query.trim());
  const filtered = results.filter((r) => plainText(r.label).includes(needle));

  // Arrows + Enter: the active item follows the order of the filtered list.
  React.useEffect(() => {
    setActiveIndex(0);
  }, [query, open]);

  const choose = (item: SearchResult) => {
    navigate(item.to);
    setOpen(false);
    setQuery('');
  };

  const goTo = (index: number) => {
    const next = Math.max(0, Math.min(index, filtered.length - 1));
    setActiveIndex(next);
    // The list is longer than its box.
    listRef.current?.querySelectorAll('button')[next]?.scrollIntoView?.({ block: 'nearest' });
  };

  const onListKeyDown = (event: React.KeyboardEvent) => {
    if (event.key === 'ArrowDown') {
      event.preventDefault();
      goTo(activeIndex + 1);
    } else if (event.key === 'ArrowUp') {
      event.preventDefault();
      goTo(activeIndex - 1);
    } else if (event.key === 'Enter' && filtered[activeIndex]) {
      event.preventDefault();
      choose(filtered[activeIndex]);
    }
  };

  const groups = filtered.reduce<Record<string, SearchResult[]>>((acc, result) => {
    (acc[result.group] ??= []).push(result);
    return acc;
  }, {});

  return (
    <>
      {/* Below sm only the magnifier shows, so the name lives in aria-label. */}
      <button
        type="button"
        onClick={() => setOpen(true)}
        aria-label={placeholder}
        className={cn(
          // 44 px on a phone, where it is a lone icon to tap, and a 36 px field from sm up.
          'bg-secondary/60 text-muted-foreground flex h-11 w-11 items-center justify-center gap-2 rounded-md border border-input text-sm sm:h-9 print:hidden',
          'sm:w-full sm:justify-start sm:px-3',
          'hover:border-border-strong transition-colors'
        )}
      >
        <Search className="size-4 shrink-0" />
        <span className="hidden truncate sm:inline">{placeholder}</span>
        <kbd className="text-muted-foreground bg-muted ml-auto hidden rounded border border-border px-1.5 py-0.5 font-mono text-3xs sm:inline-block">
          ⌘K
        </kbd>
      </button>

      <Dialog open={open} onOpenChange={setOpen}>
        {/* Not a bottom sheet: the keyboard opens with it and would cover the results. */}
        <DialogContent holdsInput={false} className="top-24 max-w-xl translate-y-0 p-0" showClose={false} sheet={false}>
          <DialogTitle className="sr-only">{t('search.dialog_title', 'Vyhledávání')}</DialogTitle>

          <div className="flex items-center gap-2 border-b border-border px-3">
            <Search className="text-muted-foreground size-4 shrink-0" />
            <Input
              autoFocus
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              onKeyDown={onListKeyDown}
              placeholder={placeholder}
              // The only field of the window, focused from the start. The
              // window's edge cut the ring, and the caret says enough.
              className="h-11 border-0 bg-transparent px-0 focus-visible:border-0 focus-visible:outline-none"
            />
          </div>

          <div ref={listRef} className="max-h-80 overflow-y-auto p-2">
            {Object.entries(groups).map(([group, items]) => (
              <div key={group} className="mb-2 last:mb-0">
                <p className="text-muted-foreground px-3 py-1.5 text-xs font-medium">{group}</p>
                {items.map((item) => {
                  const isActive = filtered[activeIndex]?.to === item.to;
                  return (
                    <button
                      key={item.to}
                      type="button"
                      onClick={() => choose(item)}
                      onMouseEnter={() => setActiveIndex(filtered.indexOf(item))}
                      className={cn(
                        'flex w-full items-center justify-between rounded-md px-3 py-2 text-left text-sm transition-colors',
                        isActive ? 'bg-accent' : 'hover:bg-accent'
                      )}
                    >
                      <span>{item.label}</span>
                      {item.hint && <span className="text-muted-foreground text-xs">{item.hint}</span>}
                    </button>
                  );
                })}
              </div>
            ))}
            {failed ? (
              <ErrorState
                size="inline"
                className="px-3 py-2"
                message={t('users.monitors_load_error', 'Seznam monitorů se nepodařilo načíst.')}
              />
            ) : !monitors ? (
              <LoadingState size="inline" label={t('dashboard.loading_monitors', 'Načítám monitory…')} />
            ) : (
              filtered.length === 0 && (
                <p className="text-muted-foreground px-3 py-6 text-center text-sm">
                  {t('search.no_results', 'Nic nenalezeno.')}
                </p>
              )
            )}
          </div>
        </DialogContent>
      </Dialog>
    </>
  );
}
