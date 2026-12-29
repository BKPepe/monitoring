import * as React from 'react';
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { ChevronDown, ChevronUp, Eye, EyeOff, LayoutGrid } from 'lucide-react';
import { useLanguage } from '@/context/language-context';
import { cn } from '@/lib/utils';
import { LoadingState, ErrorState } from '@/components/ui/states';
import { defaultTiles, withNewTiles, type CatalogEntry, type DashboardTile } from '@/components/dashboard-layout';
import { apiAnswer } from '@/api/app-api';

const same = (a: DashboardTile[], b: DashboardTile[]) => JSON.stringify(a) === JSON.stringify(b);

// Three of them side by side: on a touch screen the box itself grows, a tap area would reach into the next one.
const ICON_BUTTON =
  'grid place-items-center rounded p-1 text-muted-foreground hover:text-foreground disabled:opacity-40 max-sm:size-10 pointer-coarse:size-10';

/**
 * Dashboard layout editor.
 *
 * The tile catalogue comes from the server and derives from ACTUALLY measured
 * data - a metric without a single sample is offered as unavailable instead of
 * letting the user enable a tile that stays forever empty.
 *
 * Nothing arranged is an empty list, on the server and for the page. The
 * default is saved as that, never as a list that only looks like it.
 */
export function DashboardLayoutEditor({
  open,
  onClose,
  onSaved,
}: {
  open: boolean;
  onClose: () => void;
  onSaved: (tiles: DashboardTile[]) => void;
}) {
  const { t } = useLanguage();
  const [catalog, setCatalog] = React.useState<CatalogEntry[]>([]);
  const [tiles, setTiles] = React.useState<DashboardTile[]>([]);
  const [loading, setLoading] = React.useState(true);
  const [saving, setSaving] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  // What the server holds, null until it is known. What Save would write is the
  // list on screen. With no catalogue that list is empty, and saving it would
  // wipe the layout the user already has.
  const [stored, setStored] = React.useState<DashboardTile[] | null>(null);

  React.useEffect(() => {
    if (!open) return;
    let active = true;
    setLoading(true);
    setStored(null);
    setError(null);
    fetch('/status/api.php?action=dashboard_layout', { credentials: 'include' })
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
      .then((data) => {
        if (!active) return;
        if (!Array.isArray(data?.catalog) || data.catalog.length === 0) throw new Error('empty catalog');
        const cat: CatalogEntry[] = data.catalog;
        setCatalog(cat);
        const saved: DashboardTile[] = Array.isArray(data.tiles) ? data.tiles : [];
        const list = saved.length > 0 ? withNewTiles(saved, cat) : [];
        setStored(list);
        setTiles(list.length > 0 ? list : defaultTiles(cat));
      })
      .catch(() => {
        if (active) setError(t('layout.load_error', 'Rozložení se nepodařilo načíst.'));
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [open, t]);

  // The catalogue leaves out a machine whose agent is silent now. Its tiles are
  // not offered, but they stay in the list, or a save would throw them away.
  const shown = tiles.flatMap((tile) => {
    const info = catalog.find((c) => c.key === tile.key);
    return info ? [{ tile, info }] : [];
  });

  const swap = (a: DashboardTile, b: DashboardTile) =>
    setTiles((prev) => prev.map((tl) => (tl === a ? b : tl === b ? a : tl)));

  const change = (tile: DashboardTile, to: Partial<DashboardTile>) =>
    setTiles((prev) => prev.map((tl) => (tl === tile ? { ...tl, ...to } : tl)));

  const isDefault = same(tiles, defaultTiles(catalog));

  const save = async () => {
    setSaving(true);
    setError(null);
    const next = isDefault ? [] : tiles;
    try {
      if (stored === null || !same(next, stored)) {
        const res = await fetch('/status/api.php?action=dashboard_layout', {
          method: 'POST',
          credentials: 'include',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ tiles: next }),
        });
        await apiAnswer(res);
      }
      onSaved(next);
      onClose();
    } catch (e) {
      setError(e instanceof Error ? e.message : t('layout.save_error', 'Rozložení se nepodařilo uložit.'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
      <DialogContent holdsInput className="flex max-h-[85dvh] flex-col">
        <DialogHeader className="flex-row items-center gap-3 border-b border-border">
          <LayoutGrid aria-hidden="true" className="size-6 shrink-0 text-primary" />
          <div>
            <DialogTitle>{t('layout.title', 'Rozložení dashboardu')}</DialogTitle>
            <DialogDescription className="text-xs">
              {t(
                'layout.subtitle',
                'Vyberte, co se má zobrazovat a v jakém pořadí. Nabízí se jen to, pro co se opravdu sbírají data.'
              )}
            </DialogDescription>
          </div>
        </DialogHeader>

        {/* Only the list scrolls; the header and the save row stay reachable on a
            phone even with two dozen tiles. */}
        <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4">
          {error && <ErrorState size="inline" message={error} />}

          {loading ? (
            <LoadingState size="inline" label={t('layout.loading', 'Načítám katalog dlaždic…')} />
          ) : (
            <ul className="space-y-1.5">
              {shown.map(({ tile, info }, i) => {
                const unavailable = !info.available;
                const above = shown[i - 1]?.tile;
                const below = shown[i + 1]?.tile;
                const width = tile.size === 'wide' ? t('layout.size_wide', 'široká') : t('layout.size_normal', 'běžná');
                // Every row has the same four controls, so each one names its tile.
                const icon = (action: string) => ({
                  type: 'button' as const,
                  title: action,
                  'aria-label': `${action}: ${info.label}`,
                  className: ICON_BUTTON,
                });
                return (
                  <li
                    key={tile.key}
                    className={cn(
                      'flex items-center gap-2 rounded-lg border border-border px-3 py-2 text-xs max-sm:py-1 pointer-coarse:py-1',
                      tile.visible && !unavailable ? 'bg-secondary/40' : 'bg-transparent opacity-70'
                    )}
                  >
                    <span className="flex flex-col leading-tight">
                      <span className="font-semibold">{info.label}</span>
                      {unavailable ? (
                        <span className="text-muted-foreground text-3xs">
                          {t('layout.no_data', 'Zatím se pro tuhle položku nesbírají žádná data')}
                        </span>
                      ) : info.samples != null ? (
                        <span className="text-muted-foreground text-3xs">
                          {t('layout.samples', { count: info.samples }, `${info.samples} naměřených vzorků`)}
                        </span>
                      ) : null}
                    </span>

                    <div className="ml-auto flex items-center gap-1 max-sm:gap-0 pointer-coarse:gap-0">
                      <button
                        type="button"
                        onClick={() => change(tile, { size: tile.size === 'wide' ? 'normal' : 'wide' })}
                        disabled={!tile.visible}
                        className="rounded px-1.5 py-1 text-3xs font-semibold text-muted-foreground hover:text-foreground disabled:opacity-40 max-sm:min-h-10 pointer-coarse:min-h-10"
                        title={t('layout.size_hint', 'Přepnout šířku dlaždice')}
                        aria-label={`${width}: ${info.label}`}
                      >
                        {width}
                      </button>
                      <button
                        {...icon(tile.visible ? t('common.hide', 'Skrýt') : t('layout.show', 'Zobrazit'))}
                        onClick={() => change(tile, { visible: !tile.visible })}
                        disabled={unavailable}
                      >
                        {tile.visible ? <Eye className="size-3.5" /> : <EyeOff className="size-3.5" />}
                      </button>
                      <button
                        {...icon(t('layout.up', 'Posunout výš'))}
                        onClick={() => above && swap(tile, above)}
                        disabled={!above}
                      >
                        <ChevronUp className="size-3.5" />
                      </button>
                      <button
                        {...icon(t('layout.down', 'Posunout níž'))}
                        onClick={() => below && swap(tile, below)}
                        disabled={!below}
                      >
                        <ChevronDown className="size-3.5" />
                      </button>
                    </div>
                  </li>
                );
              })}
            </ul>
          )}
        </div>

        <DialogFooter>
          <Button
            variant="ghost"
            size="sm"
            onClick={() => setTiles(defaultTiles(catalog))}
            disabled={saving || stored === null || isDefault}
            className="mr-auto"
          >
            {t('layout.default', 'Výchozí rozložení')}
          </Button>
          <Button variant="outline" size="sm" onClick={onClose}>
            {t('common.cancel', 'Zrušit')}
          </Button>
          <Button size="sm" onClick={save} disabled={saving || stored === null} className="font-semibold">
            {saving ? t('common.saving', 'Ukládám…') : t('layout.save', 'Uložit rozložení')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
