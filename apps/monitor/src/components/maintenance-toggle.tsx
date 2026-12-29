import * as React from 'react';
import { Wrench } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { useLanguage } from '@/context/language-context';
import { useSession } from '@/api/use-session';
import { appApi, type ApiMonitor } from '@/api/app-api';
import {
  EndMaintenance,
  StartMaintenance,
  type MaintainedMonitor,
  type NewMaintenance,
} from '@/components/maintenance-dialog';
import type { MaintenanceState } from '@/lib/maintenance';

interface MaintenanceProps {
  monitor: MaintainedMonitor;
  state: MaintenanceState;
  /** What runs on it, when it is a server. */
  services?: readonly ApiMonitor[];
  /** Called after a successful change so the page can reload its state. */
  onChanged?: () => void;
}

/**
 * The maintenance switch as state and one action, so the phone's overflow
 * menu (W2-2) and the desktop button run the same code: the question, the
 * request, the error. Whoever uses it also renders `dialog`.
 */
export function useMaintenanceToggle({ monitor, state, services = [], onChanged }: MaintenanceProps) {
  const { t } = useLanguage();
  const { isAdmin } = useSession();
  const [asking, setAsking] = React.useState<'start' | 'end' | null>(null);
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  const [note, setNote] = React.useState<string | null>(null);

  // A window announced for later has not begun: switching it off cancels the plan.
  const label =
    state === 'none'
      ? t('maint.start', 'Zapnout údržbu')
      : state === 'scheduled'
        ? t('maint.cancel_plan', 'Zrušit naplánovanou údržbu')
        : t('maint.end', 'Ukončit údržbu');
  const maintained = services.filter((s) => s.maintenance === true);

  const start = async ({ description, endsAt, services: picked }: NewMaintenance) => {
    const kept = await appApi.startMaintenance(monitor.id, description, endsAt, picked);
    // Somebody planned it while the question was open. What it says stands.
    const names = services.filter((s) => kept.includes(s.id)).map((s) => s.name);
    if (names.length > 0) {
      setNote(t('maint.kept', { names: names.join(', ') }, `Vlastní údržba zůstala: ${names.join(', ')}`));
    }
    setAsking(null);
    onChanged?.();
  };
  const end = async (picked: number[]) => {
    await appApi.endMaintenance([monitor.id, ...picked]);
    setAsking(null);
    onChanged?.();
  };

  const toggle = async () => {
    setError(null);
    setNote(null);
    if (state === 'none' || maintained.length > 0) {
      setAsking(state === 'none' ? 'start' : 'end');
      return;
    }
    setBusy(true);
    try {
      await end([]);
    } catch (err) {
      setError(err instanceof Error ? err.message : String(err));
    } finally {
      setBusy(false);
    }
  };

  const close = () => setAsking(null);
  return {
    /** Only an administrator may switch it; everyone else gets no control at all. */
    allowed: isAdmin,
    busy,
    error,
    note,
    toggle,
    label,
    dialog:
      asking === 'start' ? (
        <StartMaintenance monitor={monitor} services={services} onStart={start} onClose={close} />
      ) : asking === 'end' ? (
        <EndMaintenance title={label} monitor={monitor} services={maintained} onEnd={end} onClose={close} />
      ) : null,
  };
}

/**
 * Maintenance on or off without the monitor's form.
 *
 * Putting a machine into maintenance meant opening the edit form, ticking a
 * box and saving the whole monitor - so during an actual window, when speed
 * matters, the operator was editing forms.
 */
export function MaintenanceToggle(props: MaintenanceProps) {
  const maintenance = useMaintenanceToggle(props);

  if (!maintenance.allowed) return null;

  return (
    <span className="inline-flex flex-col items-end gap-1">
      <Button
        size="sm"
        variant={props.state === 'active' ? 'primary' : 'outline'}
        disabled={maintenance.busy}
        onClick={() => void maintenance.toggle()}
        className="gap-1.5"
      >
        <Wrench className="size-3.5" />
        {maintenance.label}
      </Button>
      {maintenance.error && <span className="text-down text-2xs">{maintenance.error}</span>}
      {maintenance.note && <span className="text-muted-foreground text-2xs">{maintenance.note}</span>}
      {maintenance.dialog}
    </span>
  );
}
