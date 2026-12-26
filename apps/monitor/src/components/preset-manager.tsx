import * as React from 'react';
import { Panel } from '@/components/ui/panel';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Layers, Plus, Pencil, Trash2 } from 'lucide-react';
import { useLanguage } from '@/context/language-context';
import { LoadingState, ErrorState } from '@/components/ui/states';
import { apiBody } from '@/api/app-api';
import { confirmed } from '@/lib/ask';

export interface MetricPreset {
  id: number;
  name: string;
  description: string | null;
  serviceType: string | null;
  metrics: string[];
  /** null = the preset does not govern the threshold and leaves it to the monitor. */
  cpuThreshold: number | null;
  ramThreshold: number | null;
  hddThreshold: number | null;
  usedBy: number;
}

interface CatalogEntry {
  label: string;
  metrics: { key: string; label: string; recommended: boolean }[];
}

/**
 * Metric preset management.
 *
 * A preset is a named set of "what shows for this service and from when it is
 * a problem". Such a set used to be hardcoded in PHP (get_service_profiles) and
 * thresholds were set monitor by monitor; now you can create your own,
 * assign it to several monitors and change it in one place.
 */
export function PresetManager() {
  const { t } = useLanguage();
  const [presets, setPresets] = React.useState<MetricPreset[] | null>(null);
  const [catalog, setCatalog] = React.useState<Record<string, CatalogEntry>>({});
  const [editing, setEditing] = React.useState<MetricPreset | 'new' | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [notice, setNotice] = React.useState<string | null>(null);

  const load = React.useCallback(() => {
    fetch('/status/api.php?action=presets', { credentials: 'include' })
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`))))
      .then((d) => {
        if (Array.isArray(d?.presets)) setPresets(d.presets);
        if (d?.catalog) setCatalog(d.catalog);
        setError(null);
      })
      .catch(() => setError(t('presets.load_error', 'Presety se nepodařilo načíst.')));
  }, [t]);

  React.useEffect(() => {
    load();
  }, [load]);

  const remove = async (preset: MetricPreset) => {
    const text = t(
      'presets.delete_confirm',
      { name: preset.name, count: preset.usedBy },
      `Smazat preset „${preset.name}“? Monitorů, které ho používají: ${preset.usedBy}.`
    );
    if (!(await confirmed({ text, action: t('common.delete', 'Smazat'), danger: true }))) return;
    try {
      const res = await fetch('/status/api.php?action=delete_preset', {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: preset.id }),
      });
      const data = await apiBody(res);
      if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
      setNotice(t('presets.deleted', 'Preset smazán.'));
      load();
    } catch (e) {
      setError(e instanceof Error ? e.message : t('presets.delete_error', 'Preset se nepodařilo smazat.'));
    }
  };

  return (
    <Panel
      icon={Layers}
      title={t('presets.title', 'Presety metrik')}
      hint={t(
        'presets.subtitle',
        'Pojmenovaná sada zobrazených metrik a prahů. Přiřadíte ji více monitorům a měníte na jednom místě.'
      )}
      action={
        // type="button" on all three: the panel sits inside the Settings
        // form, and a plain button there submitted it. "Nový preset" saved
        // every setting and never opened its dialog.
        <Button type="button" size="sm" onClick={() => setEditing('new')} className="gap-1.5 font-semibold">
          <Plus className="size-4" /> {t('presets.new', 'Nový preset')}
        </Button>
      }
      bodyClassName="space-y-4"
    >
      {error && <ErrorState size="inline" message={error} />}
      {notice && <p className="text-up text-xs font-semibold">{notice}</p>}

      {presets === null ? (
        <LoadingState label={t('presets.loading', 'Načítám presety…')} />
      ) : presets.length === 0 ? (
        <p className="text-muted-foreground py-4 text-center text-sm">
          {t('presets.empty', 'Zatím žádný preset. Monitory používají doporučené výchozí nastavení svého typu.')}
        </p>
      ) : (
        <div className="flex flex-col gap-2">
          {presets.map((p) => (
            <div
              key={p.id}
              className="flex flex-wrap items-start justify-between gap-3 rounded-lg border border-border p-3"
            >
              <div className="min-w-0">
                <div className="flex flex-wrap items-center gap-2">
                  <span className="text-sm font-semibold">{p.name}</span>
                  {p.serviceType && <Badge variant="neutral">{catalog[p.serviceType]?.label ?? p.serviceType}</Badge>}
                  <span className="text-muted-foreground text-xs">
                    {t('presets.used_by', { count: p.usedBy }, `používá ${p.usedBy} monitorů`)}
                  </span>
                </div>
                {p.description && <p className="text-muted-foreground mt-0.5 text-xs">{p.description}</p>}
                <div className="text-muted-foreground mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-2xs">
                  <span>{t('presets.metrics_count', { count: p.metrics.length }, `${p.metrics.length} metrik`)}</span>
                  {/* An unset threshold is not printed - the preset simply does not govern it. */}
                  {p.cpuThreshold != null && <span>CPU ≥ {p.cpuThreshold} %</span>}
                  {p.ramThreshold != null && <span>RAM ≥ {p.ramThreshold} %</span>}
                  {p.hddThreshold != null && <span>Disk ≥ {p.hddThreshold} %</span>}
                </div>
              </div>
              <div className="flex gap-1">
                <Button
                  type="button"
                  variant="ghost"
                  size="sm"
                  onClick={() => setEditing(p)}
                  aria-label={t('common.edit', 'Upravit')}
                >
                  <Pencil />
                </Button>
                <Button
                  type="button"
                  variant="ghost"
                  size="sm"
                  onClick={() => remove(p)}
                  aria-label={t('common.delete', 'Smazat')}
                >
                  <Trash2 />
                </Button>
              </div>
            </div>
          ))}
        </div>
      )}

      {editing && (
        <PresetDialog
          preset={editing === 'new' ? null : editing}
          catalog={catalog}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null);
            setNotice(t('presets.saved', 'Preset uložen.'));
            load();
          }}
        />
      )}
    </Panel>
  );
}

function PresetDialog({
  preset,
  catalog,
  onClose,
  onSaved,
}: {
  preset: MetricPreset | null;
  catalog: Record<string, CatalogEntry>;
  onClose: () => void;
  onSaved: () => void;
}) {
  const { t } = useLanguage();
  const [name, setName] = React.useState(preset?.name ?? '');
  const [description, setDescription] = React.useState(preset?.description ?? '');
  const [serviceType, setServiceType] = React.useState(preset?.serviceType ?? '');
  const [metrics, setMetrics] = React.useState<string[]>(preset?.metrics ?? []);
  const [cpu, setCpu] = React.useState(preset?.cpuThreshold?.toString() ?? '');
  const [ram, setRam] = React.useState(preset?.ramThreshold?.toString() ?? '');
  const [hdd, setHdd] = React.useState(preset?.hddThreshold?.toString() ?? '');
  const [saving, setSaving] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  const available = serviceType && catalog[serviceType] ? catalog[serviceType].metrics : [];

  const save = async () => {
    if (!name.trim()) {
      setError(t('presets.name_required', 'Zadejte název presetu.'));
      return;
    }
    setSaving(true);
    setError(null);
    try {
      const res = await fetch('/status/api.php?action=save_preset', {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          id: preset?.id ?? 0,
          name,
          description,
          serviceType,
          metrics,
          // An empty field = do not govern the threshold; '' is sent and the server turns it into null.
          cpuThreshold: cpu,
          ramThreshold: ram,
          hddThreshold: hdd,
        }),
      });
      const data = await apiBody(res);
      if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
      onSaved();
    } catch (e) {
      setError(e instanceof Error ? e.message : t('presets.save_error', 'Preset se nepodařilo uložit.'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      {/* The form holds unsaved input: a stray click on the overlay must not
          throw it away. Escape and the close button still close it - that is
          a deliberate act. There is no subtitle, so Radix is told explicitly
          that nothing describes the dialog instead of warning about it. */}
      <DialogContent
        className="flex max-h-[85dvh] flex-col"
        aria-describedby={undefined}
        onPointerDownOutside={(e) => e.preventDefault()}
        onInteractOutside={(e) => e.preventDefault()}
      >
        <DialogHeader className="border-b border-border">
          <DialogTitle>
            {preset ? t('presets.edit_title', 'Upravit preset') : t('presets.new_title', 'Nový preset')}
          </DialogTitle>
        </DialogHeader>

        {/* Only the fields scroll; the title and the save row stay in reach on a phone. */}
        <div className="space-y-3 overflow-y-auto px-5 py-4">
          {error && <ErrorState size="inline" message={error} />}

          <Field label={t('presets.field_name', 'Název')}>
            <input
              value={name}
              onChange={(e) => setName(e.target.value)}
              placeholder={t('presets.name_placeholder', 'např. Produkční web')}
              className="border-border bg-background w-full rounded-md border px-3 py-2 text-sm max-sm:min-h-11 max-sm:text-base"
            />
          </Field>

          <Field label={t('presets.field_description', 'Popis')}>
            <input
              value={description ?? ''}
              onChange={(e) => setDescription(e.target.value)}
              className="border-border bg-background w-full rounded-md border px-3 py-2 text-sm max-sm:min-h-11 max-sm:text-base"
            />
          </Field>

          <Field label={t('presets.field_type', 'Typ služby')}>
            <select
              value={serviceType ?? ''}
              onChange={(e) => {
                setServiceType(e.target.value);
                setMetrics([]);
              }}
              className="border-border bg-background w-full rounded-md border px-3 py-2 text-sm max-sm:min-h-11 max-sm:text-base"
            >
              <option value="">{t('presets.type_any', 'Jakýkoli (jen prahy)')}</option>
              {Object.entries(catalog).map(([key, entry]) => (
                <option key={key} value={key}>
                  {entry.label}
                </option>
              ))}
            </select>
          </Field>

          {available.length > 0 && (
            <Field label={t('presets.field_metrics', 'Zobrazené metriky')}>
              <div className="flex flex-col gap-1.5">
                {available.map((m) => (
                  <label key={m.key} className="flex items-center gap-2 text-sm">
                    <input
                      type="checkbox"
                      checked={metrics.includes(m.key)}
                      onChange={(e) =>
                        setMetrics((prev) => (e.target.checked ? [...prev, m.key] : prev.filter((k) => k !== m.key)))
                      }
                    />
                    <span>{m.label}</span>
                    {m.recommended && (
                      <span className="text-muted-foreground text-3xs">{t('presets.recommended', 'doporučeno')}</span>
                    )}
                  </label>
                ))}
              </div>
            </Field>
          )}

          <div className="grid grid-cols-3 gap-2">
            {(
              [
                ['CPU', cpu, setCpu],
                ['RAM', ram, setRam],
                [t('presets.disk', 'Disk'), hdd, setHdd],
              ] as const
            ).map(([label, value, setter]) => (
              <Field key={label} label={`${label} (%)`}>
                <input
                  type="number"
                  min={0}
                  max={100}
                  value={value}
                  onChange={(e) => (setter as (v: string) => void)(e.target.value)}
                  placeholder={t('presets.threshold_placeholder', 'neřešit')}
                  className="border-border bg-background w-full rounded-md border px-3 py-2 text-sm max-sm:min-h-11 max-sm:text-base"
                />
              </Field>
            ))}
          </div>
          <p className="text-muted-foreground text-2xs leading-relaxed">
            {t(
              'presets.threshold_hint',
              'Prázdné pole znamená, že preset práh neřeší a ponechá hodnotu nastavenou u monitoru.'
            )}
          </p>
        </div>

        <DialogFooter>
          <Button variant="outline" size="sm" onClick={onClose}>
            {t('common.cancel', 'Zrušit')}
          </Button>
          <Button size="sm" onClick={save} disabled={saving} className="font-semibold">
            {saving ? t('common.saving', 'Ukládám…') : t('common.save', 'Uložit')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function Field({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <label className="block">
      <span className="text-muted-foreground mb-1 block text-xs font-medium">{label}</span>
      {children}
    </label>
  );
}
