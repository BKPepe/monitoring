import * as React from 'react';
import { Search } from 'lucide-react';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';
import { useLanguage } from '@/context/language-context';

/**
 * Global search in the header (⌘K / Ctrl+K).
 *
 * Sprint 1 covers just the shell and the keyboard shortcut — wiring to a real
 * index (assets, monitors, incidents) comes with the API. That is why the
 * component takes results from outside and filters nothing itself.
 */
export interface SearchResult {
  id: string;
  label: string;
  group: string;
  hint?: string;
}

export function SearchCommand({
  results = [],
  onSelect,
  placeholder,
}: {
  results?: SearchResult[];
  onSelect?: (result: SearchResult) => void;
  placeholder?: string;
}) {
  const { t } = useLanguage();
  const [open, setOpen] = React.useState(false);
  const [query, setQuery] = React.useState('');
  const [activeIndex, setActiveIndex] = React.useState(0);
  const resolvedPlaceholder = placeholder ?? t('search.placeholder', 'Hledat monitory, stránky…');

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

  const filtered = query ? results.filter((r) => r.label.toLowerCase().includes(query.toLowerCase())) : results;

  // Arrows + Enter: the active item follows the order of the filtered list.
  React.useEffect(() => {
    setActiveIndex(0);
  }, [query, open]);

  const choose = (item: SearchResult) => {
    onSelect?.(item);
    setOpen(false);
    setQuery('');
  };

  const onListKeyDown = (event: React.KeyboardEvent) => {
    if (event.key === 'ArrowDown') {
      event.preventDefault();
      setActiveIndex((i) => Math.min(i + 1, filtered.length - 1));
    } else if (event.key === 'ArrowUp') {
      event.preventDefault();
      setActiveIndex((i) => Math.max(i - 1, 0));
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
        aria-label={resolvedPlaceholder}
        className={cn(
          // 44 px on a phone, where it is a lone icon to tap; a 36 px field from sm up.
          'bg-secondary/60 text-muted-foreground flex h-11 w-11 items-center justify-center gap-2 rounded-md border border-input text-sm sm:h-9 print:hidden',
          'sm:w-full sm:justify-start sm:px-3',
          'hover:border-border-strong transition-colors'
        )}
      >
        <Search className="size-4 shrink-0" />
        <span className="hidden truncate sm:inline">{resolvedPlaceholder}</span>
        <kbd className="text-muted-foreground bg-muted ml-auto hidden rounded border border-border px-1.5 py-0.5 font-mono text-3xs sm:inline-block">
          ⌘K
        </kbd>
      </button>

      <Dialog open={open} onOpenChange={setOpen}>
        {/* Not a bottom sheet: the keyboard opens with it and would cover the results. */}
        <DialogContent className="top-24 max-w-xl translate-y-0 p-0" showClose={false} sheet={false}>
          <DialogTitle className="sr-only">{t('search.dialog_title', 'Vyhledávání')}</DialogTitle>

          <div className="flex items-center gap-2 border-b border-border px-3">
            <Search className="text-muted-foreground size-4 shrink-0" />
            <Input
              autoFocus
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              onKeyDown={onListKeyDown}
              placeholder={resolvedPlaceholder}
              className="h-11 border-0 bg-transparent px-0 focus-visible:border-0"
            />
          </div>

          <div className="max-h-80 overflow-y-auto p-2">
            {filtered.length === 0 ? (
              <p className="text-muted-foreground px-3 py-6 text-center text-sm">
                {t('search.no_results', 'Nic nenalezeno.')}
              </p>
            ) : (
              Object.entries(groups).map(([group, items]) => (
                <div key={group} className="mb-2 last:mb-0">
                  <p className="text-muted-foreground px-3 py-1.5 text-xs font-medium">{group}</p>
                  {items.map((item) => {
                    const isActive = filtered[activeIndex]?.id === item.id;
                    return (
                      <button
                        key={item.id}
                        type="button"
                        onClick={() => choose(item)}
                        onMouseEnter={() => setActiveIndex(filtered.findIndex((r) => r.id === item.id))}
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
              ))
            )}
          </div>
        </DialogContent>
      </Dialog>
    </>
  );
}
