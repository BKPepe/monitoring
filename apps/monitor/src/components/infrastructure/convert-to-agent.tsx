import { apiBody, type ApiMonitor } from '@/api/app-api';
import { Button } from '@/components/ui/button';
import { useLanguage } from '@/context/language-context';
import { ask, tell } from '@/lib/ask';

/** What the server of a game is called among the processes (BK_DISCOVERED_PROCESSES in functions.php). */
const GAME_PROCESS: Record<string, string> = { teamspeak: 'ts3server', minecraft: 'java' };

/**
 * Hands a monitor over to the agent on its machine, for an address the hosting
 * never gets to. Asks for the process the agent is to look for.
 */
export function ConvertToAgent({
  monitor,
  onConverted,
}: {
  monitor: Pick<ApiMonitor, 'id' | 'name' | 'type' | 'monitoredProcesses'>;
  onConverted: () => void;
}) {
  const { t } = useLanguage();
  const convert = t('infra.unreachable_convert', 'Převést na kontrolu agentem');

  const run = async () => {
    const guess =
      (monitor.monitoredProcesses ?? '').split(',')[0]?.trim() ||
      GAME_PROCESS[monitor.type] ||
      monitor.name.toLowerCase().split(' ')[0];
    const proc = await ask({
      text: convert,
      action: convert,
      field: {
        label: t(
          'infra.unreachable_prompt',
          'Název procesu, který má agent kontrolovat (např. kresd, openvpn, mosquitto):'
        ),
        value: guess,
        required: true,
      },
    });
    if (!proc) return;
    const res = await fetch('/status/api.php?action=convert_to_agent_check', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: monitor.id, process: proc.trim() }),
    }).catch(() => null);
    // No try around this click handler: an unreadable answer becomes the text
    // of the message instead of a silent rejection.
    const data = res
      ? await apiBody(res).catch((e: unknown) => ({ error: e instanceof Error ? e.message : String(e) }))
      : {};
    if (!res || !res.ok || data.error) {
      await tell(
        data.message ||
          data.error ||
          (res ? `HTTP ${res.status}` : t('infra.save_failed_network', 'Uložení selhalo - zkontrolujte připojení.'))
      );
      return;
    }
    onConverted();
  };

  return (
    <Button size="sm" variant="outline" className="text-xs font-semibold" onClick={() => void run()}>
      {convert}
    </Button>
  );
}
