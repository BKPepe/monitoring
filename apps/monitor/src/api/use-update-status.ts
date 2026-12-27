import type { UpdateStatus } from './types';
import { useAdminProbe, type ProbeResult } from './use-admin-probe';

function isUpdateStatus(data: unknown): data is UpdateStatus {
  return typeof data === 'object' && data !== null && 'running' in data && 'newer' in data;
}

/**
 * Which release runs on the server and whether a newer one is out. The server
 * asks GitHub once a day, so an open page asks the server once an hour.
 */
export function useUpdateStatus(enabled: boolean): ProbeResult<UpdateStatus> {
  return useAdminProbe('/status/api.php?action=update_status', enabled, isUpdateStatus, 3_600_000);
}
