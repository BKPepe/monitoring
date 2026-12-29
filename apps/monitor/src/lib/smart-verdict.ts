/**
 * The one-line SMART verdict the agents of servers send, for the storage tab.
 * A router lists its disks one by one instead (`storage_disks`).
 *
 * Null when there is nothing to say: no physical disk, or a virtual machine,
 * which has none of its own to ask. "N/A" is no verdict and gets no colour,
 * and only a missing tool is worth advice. Only a plain "OK" about real disks
 * is healthy: "WARNING (Disk /dev/sdb selhal v SMART)" was drawn green once.
 */
export function smartVerdict(
  d: Record<string, unknown>
): { text: string; tone: 'up' | 'warning' | 'down' | null; install: boolean } | null {
  const text = typeof d.smart === 'string' ? d.smart.trim() : '';
  if (/^(n\/a)?$/i.test(text) || /nebyly detekov/i.test(text)) return null;
  if (/^n\/a/i.test(text)) return d.virtualization ? null : { text, tone: null, install: /smartctl chybí/i.test(text) };
  // Only too hot, no disk to replace. One that fails would stand after it.
  const hot = /hlásí teplotu mimo své meze\)$/.test(text);
  const failing = !hot && /fail|selhal|warning|critical/i.test(text);
  return { text, tone: failing ? 'down' : /^ok\b/i.test(text) ? 'up' : 'warning', install: false };
}
