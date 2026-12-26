/**
 * The pictures of the app on the front page. They are taken from the app
 * itself over example data (example.org, the sample router of the tests), so
 * every number in them is what the app shows, but nobody's real servers.
 */
import type { ImageMetadata } from 'astro';
import type { Lang } from '../i18n';
import mailCs from '../assets/shots/mail-cs.webp';
import mailCsSmall from '../assets/shots/mail-cs-small.webp';
import mailEn from '../assets/shots/mail-en.webp';
import mailEnSmall from '../assets/shots/mail-en-small.webp';
import overviewCs from '../assets/shots/overview-cs.webp';
import overviewCsPhone from '../assets/shots/overview-phone-cs.webp';
import overviewCsSmall from '../assets/shots/overview-cs-small.webp';
import overviewEn from '../assets/shots/overview-en.webp';
import overviewEnPhone from '../assets/shots/overview-phone-en.webp';
import overviewEnSmall from '../assets/shots/overview-en-small.webp';
import portsCs from '../assets/shots/ports-cs.webp';
import portsCsPhone from '../assets/shots/ports-phone-cs.webp';
import portsCsSmall from '../assets/shots/ports-cs-small.webp';
import portsEn from '../assets/shots/ports-en.webp';
import portsEnPhone from '../assets/shots/ports-phone-en.webp';
import portsEnSmall from '../assets/shots/ports-en-small.webp';
import statusCs from '../assets/shots/status-cs.webp';
import statusCsSmall from '../assets/shots/status-cs-small.webp';
import statusEn from '../assets/shots/status-en.webp';
import statusEnSmall from '../assets/shots/status-en-small.webp';

export interface Shot {
  small: ImageMetadata;
  large: ImageMetadata;
  /** The phone's own picture, where the wide one would be unreadable. */
  phone?: ImageMetadata;
}

export const SHOTS: Record<Lang, Record<'overview' | 'ports' | 'mail' | 'status', Shot>> = {
  cs: {
    overview: { small: overviewCsSmall, large: overviewCs, phone: overviewCsPhone },
    ports: { small: portsCsSmall, large: portsCs, phone: portsCsPhone },
    mail: { small: mailCsSmall, large: mailCs },
    status: { small: statusCsSmall, large: statusCs },
  },
  en: {
    overview: { small: overviewEnSmall, large: overviewEn, phone: overviewEnPhone },
    ports: { small: portsEnSmall, large: portsEn, phone: portsEnPhone },
    mail: { small: mailEnSmall, large: mailEn },
    status: { small: statusEnSmall, large: statusEn },
  },
};
