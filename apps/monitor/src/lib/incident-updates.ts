import type { useLanguage } from '@/context/language-context';

/** One line of an incident's story, as action=incidents sends it. */
export interface IncidentUpdate {
  status: string;
  message: string;
  /** The same in English. Missing when it was said in one language only. */
  messageEn?: string | null;
  /** The app wrote it by itself. Only a plain `false` is somebody's own words. */
  automatic?: boolean;
  at: string;
  atIso?: string | null;
}

/** What an administrator can say with one click, as the server offers it (BK_INCIDENT_SENTENCES). */
export interface ReadySentence {
  key: string;
  /** The state it puts the incident into. */
  status: string;
  /** It says that the service works. The server refuses it while the monitor is down. */
  runs: boolean;
  cs: string;
  en: string;
}

/** An update in the reader's language, or in the one it was written in. */
export function updateText(update: Pick<IncidentUpdate, 'message' | 'messageEn'>, lang: string): string {
  return (lang === 'en' && update.messageEn) || update.message;
}

/** States from incident_updates - enumerated, so a missing translation cannot leak into EN. */
export function updateStatusLabel(status: string, t: ReturnType<typeof useLanguage>['t']): string {
  switch (status) {
    case 'open':
      return t('public.upd_open', 'Nahlášeno');
    case 'investigating':
      return t('public.upd_investigating', 'Vyšetřuje se');
    case 'identified':
      return t('public.upd_identified', 'Příčina nalezena');
    case 'monitoring':
      return t('public.upd_monitoring', 'Sledujeme');
    case 'resolved':
      return t('incidents.resolved_label', 'Vyřešeno');
    default:
      return status;
  }
}
