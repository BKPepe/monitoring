import type { Language } from '@/context/language-context';
import { pluralForm } from '@/lib/plural';

/**
 * The words of the privacy page, in both languages.
 *
 * They are here and not in the app's dictionary, because its Czech half loads
 * with the first screen and only this page needs them (it is lazy).
 *
 * Every sentence describes what the code does. A change of what is stored
 * about people, where, or who gets it belongs here in the same commit. The
 * limits come from the server, which deletes by the same numbers
 * (bk_personal_data_limits in apps/status/functions.php).
 */

/** ui_config.privacy: null there means the operator has not filled it in. */
export interface PrivacyNotice {
  operator: string;
  /** An e-mail address or a web address, the server refuses anything else. */
  contact: string;
  policyUrl: string | null;
  keeps: {
    signupIpHours: number;
    unconfirmedDays: number;
    logAddressDays: number;
    logDays: number;
    auditDays: number;
    measurementDays: number;
    /** 0 = the operator turned the history of programs off. */
    programDays: number;
    /** A server older than 0.1.6 sends neither of these two. */
    speedtestDays?: number;
    diskDays?: number;
    eventDays: number;
  };
}

/** One kind of data: what it is, why it is kept, on what ground and how long. */
export interface PrivacyItem {
  what: string;
  why: string;
  ground: string;
  /** More limits than one stand each on a line of their own. */
  howLong: string;
}

export interface PrivacySection {
  id: string;
  title: string;
  /** Paragraphs above the items. */
  text?: string[];
  items?: PrivacyItem[];
  /** A plain list, where there is nothing to say about each entry. */
  list?: string[];
  /** Paragraphs under the list. */
  after?: string[];
  link?: { href: string; label: string };
}

export interface PrivacyText {
  lead: string;
  who: { title: string; operator: string; contact: string; text: string; policy: string };
  why: string;
  ground: string;
  howLong: string;
  sections: PrivacySection[];
  /** Before the version, which links to its source code. */
  version: string;
}

const NBSP = '\u00a0';

export function privacyText(lang: Language, keeps: PrivacyNotice['keeps']): PrivacyText {
  return lang === 'en' ? english(keeps) : czech(keeps);
}

function czech(keeps: PrivacyNotice['keeps']): PrivacyText {
  const hours = (n: number) => `${n}${NBSP}${{ one: 'hodina', few: 'hodiny', other: 'hodin' }[pluralForm('cs', n)]}`;
  const days = (n: number) => `${n}${NBSP}${{ one: 'den', few: 'dny', other: 'dní' }[pluralForm('cs', n)]}`;
  const afterDays = (n: number) => `po ${n}${NBSP}${n === 1 ? 'dni' : 'dnech'}`;
  return {
    lead: 'Jaké osobní údaje tato aplikace ukládá, proč a jak dlouho. Uvedené lhůty jsou ty, podle kterých údaje opravdu maže.',
    who: {
      title: 'Kdo za údaje odpovídá',
      operator: 'Provozovatel',
      contact: 'Kontakt',
      text: 'Na tento kontakt se obraťte, když chcete vědět, co o vás aplikace má, nebo to chcete opravit či smazat.',
      policy: 'Úplné zásady provozovatele',
    },
    why: 'Proč',
    ground: 'Právní důvod',
    howLong: 'Jak dlouho',
    sections: [
      {
        id: 'visit',
        title: 'Když si stránku jen prohlížíte',
        text: [
          'Aplikace o vás neukládá nic. Nemá reklamu ani měření návštěvnosti.',
          'Jazyk a vzhled si zapamatuje váš prohlížeč, když si je přepnete, a jazyk i tehdy, když ho určí odkaz, kterým jste přišli. Když zvolíte angličtinu nebo se z ní vrátíte, uloží k tomu cookie bk_lang na jeden rok. Po aktualizaci aplikace si karta poznamená, že se už jednou znovu načetla, a po zavření to zapomene.',
          'Server, na kterém aplikace běží, a síť před ním (například Cloudflare) si mohou vést vlastní záznamy o přístupech, obvykle s IP adresou. Mohou také uložit technickou cookie, třeba když ověřují, že nejste robot. Tyto záznamy aplikace nevytváří ani nemaže.',
        ],
      },
      {
        id: 'alerts',
        title: 'Když odebíráte upozornění e-mailem',
        text: ['Odběr je dobrovolný. Bez adresy ale není kam upozornění poslat.'],
        items: [
          {
            what: 'E-mailová adresa a jazyk upozornění',
            why: 'Aby vám přišla zpráva o výpadku a o jeho konci.',
            ground: 'Váš souhlas. Dáváte ho potvrzením v e-mailu a odvoláte ho odkazem v kterémkoli upozornění.',
            howLong: `Do zrušení odběru. Žádost, kterou nikdo nepotvrdí, se smaže ${afterDays(keeps.unconfirmedDays)}.`,
          },
          {
            what: 'IP adresa, ze které žádost o odběr přišla',
            why: 'Aby přes formulář nikdo nezahltil cizí schránky.',
            ground: 'Oprávněný zájem na ochraně formuláře.',
            howLong: `${hours(keeps.signupIpHours)}.`,
          },
          {
            what: 'Záznam o odeslané zprávě: adresa, předmět a výsledek, ne text zprávy',
            why: 'Aby šlo zjistit, jestli zpráva opravdu odešla.',
            ground: 'Oprávněný zájem na spolehlivém odesílání.',
            howLong: `Celá adresa ${days(keeps.logAddressDays)}, po zrušení odběru zmizí hned. Potom z ní zůstává jen první písmeno a doména. Celý záznam se smaže ${afterDays(keeps.logDays)}.`,
          },
        ],
      },
      {
        id: 'account',
        title: 'Když máte účet',
        text: ['Pokus o přihlášení se zaznamená i tomu, kdo účet nemá.'],
        items: [
          {
            what: 'Jméno účtu, e-mail, otisk hesla a co si přidáte: telefon, klíč pro WhatsApp, chat v Telegramu (jeho číslo a jak se tam jmenujete), propojený účet jiné služby, dvoufázové přihlášení',
            why: 'Aby účet fungoval a chodila vám upozornění, která si nastavíte.',
            ground: 'Plnění dohody o účtu.',
            howLong: `Do smazání účtu, chat v Telegramu do odpojení. I potom zůstane jméno účtu u výpadků, které jste převzali, uzavřeli nebo k nim něco napsali, u doporučení, která jste ztlumili, a ${days(keeps.eventDays)} po skončení i u oznámení, která jste vydali.`,
          },
          {
            what: 'Záznam o přihlášeních, i nepovedených, o změnách a o příkazech k zapnutí serveru: jméno účtu, IP adresa, prohlížeč a čeho se týkaly. Když vám správce změní e-mail, i stará a nová adresa.',
            why: 'Aby šlo odhalit zneužití účtu a dohledat, kdo co udělal.',
            ground: 'Oprávněný zájem na bezpečnosti.',
            howLong: `${days(keeps.auditDays)}, i po smazání účtu.`,
          },
          {
            what: 'Jestli smíte zapnout některý ze sledovaných serverů a kdy jste to udělali. Správcům přijde o každém takovém příkazu e-mail se jménem účtu.',
            why: 'Aby server zapínal jen ten, komu to správce povolil, a aby bylo jasné, co se s ním dělo.',
            ground: 'Oprávněný zájem na provozu serveru.',
            howLong: `Povolení: dokud ho správce nezruší nebo dokud k zařízení máte přístup. Příkazy: ${days(keeps.eventDays)}, po smazání účtu bez jeho jména.`,
          },
          {
            what: 'Záznam o zprávách poslaných vám: e-mail, telefon nebo číslo chatu, předmět a výsledek, ne text zprávy',
            why: 'Aby šlo zjistit, jestli zpráva opravdu odešla.',
            ground: 'Oprávněný zájem na spolehlivém odesílání.',
            howLong: `${days(keeps.logDays)}, i po smazání účtu.`,
          },
          {
            what: 'Cookie přihlášení a v prohlížeči poznámky, jestli máte sbalené menu a který pohled na přehled jste si vybrali',
            why: 'Aby vás aplikace na další stránce poznala.',
            ground: 'Je nezbytná, bez ní se přihlásit nejde.',
            howLong: 'Cookie do odhlášení nebo do zavření prohlížeče, poznámky do vymazání dat prohlížeče.',
          },
        ],
      },
      {
        id: 'devices',
        title: 'Když na svém zařízení spustíte agenta',
        text: [
          'Měření vidí jen správci a lidé, kterým k zařízení dali přístup. O zařízeních připojených k routeru agent posílá jen počty, ne jména ani adresy. Z chyb v logu routeru odstraní adresy dřív, než je odešle.',
        ],
        items: [
          {
            what: 'Vytížení, disky, běžící programy a síť. U routeru i jeho IP adresy, název Wi-Fi, mobilní operátor a adresy, ze kterých jsou připojené protějšky VPN WireGuard.',
            why: 'Aby aplikace poznala závadu a ukázala, co jí předcházelo.',
            ground: 'Oprávněný zájem na dohledu nad zařízením.',
            howLong: [
              'Adresy a podrobný stav: do dalšího hlášení agenta.',
              `Měření: ${days(keeps.measurementDays)}.`,
              keeps.programDays > 0
                ? `Názvy programů: ${days(keeps.programDays)}.`
                : 'Názvy programů: do dalšího hlášení agenta.',
              ...(keeps.speedtestDays ? [`Testy rychlosti: ${days(keeps.speedtestDays)}.`] : []),
              ...(keeps.diskDays ? [`Stav disků po dnech: ${days(keeps.diskDays)}.`] : []),
              `Události, u změny IPv6 s oběma adresami: ${days(keeps.eventDays)}.`,
              'Denní souhrny a příkazy poslané agentovi: do odebrání zařízení.',
              'Výpadky s důvodem: natrvalo, i po odebrání zařízení.',
            ].join('\n'),
          },
        ],
      },
      {
        id: 'players',
        title: 'Když jste na sledovaném serveru',
        text: ['Týká se jen serverů Minecraft a Discord, pokud je provozovatel sleduje.'],
        items: [
          {
            what: 'Jména právě připojených hráčů nebo členů, která server sám zveřejňuje. U Discordu i stav, spuštěná hra a hlasový kanál.',
            why: 'Aby lidé s účtem viděli, kdo na serveru je. Na veřejné stránce jsou jen počty.',
            ground: 'Oprávněný zájem na přehledu o vlastním serveru.',
            howLong: 'Do další úspěšné kontroly, která seznam přepíše. Starší seznamy se neuchovávají.',
          },
        ],
      },
      {
        id: 'recipients',
        title: 'Kdo se k údajům dostane',
        list: [
          'Provozovatel a správci, kterým dal přístup.',
          'Hosting, na kterém aplikace běží, včetně jeho záloh, a poštovní server, přes který odcházejí e-maily.',
          'U účtů také služby, přes které si necháte posílat SMS, WhatsApp nebo zprávy do Telegramu, a služba, přes kterou se přihlašujete.',
          'Měřicí uzly, pokud je provozovatel zapojil (například na Cloudflare): jen adresy služeb a zařízení, které zkoušejí.',
          'Kanály, kam si provozovatel nechává posílat upozornění (například Discord, Slack, Telegram, Pushover nebo PagerDuty): název služby nebo zařízení, co se stalo a kdy. Když někomu zprávy opakovaně nedocházejí, i jeho zkrácený e-mail, telefon nebo číslo chatu.',
        ],
        after: ['Některé z těchto služeb mohou být mimo Evropskou unii. Nikomu dalšímu aplikace údaje neposílá.'],
      },
      {
        id: 'rights',
        title: 'Vaše práva',
        text: [
          'Můžete chtít informaci, co o vás provozovatel má, a kopii těchto údajů, jejich opravu, smazání nebo omezení. Údaje, které jste zadali, můžete dostat i v souboru pro jinou službu. Proti tomu, co se děje z oprávněného zájmu, můžete podat námitku.',
          'Souhlas s upozorněními odvoláte kdykoli zrušením odběru. Na to, co proběhlo předtím, to nemá vliv.',
          'Stačí napsat na kontakt nahoře. Stížnost můžete podat i u dozorového úřadu, v Česku je to tento:',
        ],
        link: { href: 'https://uoou.gov.cz', label: 'Úřad pro ochranu osobních údajů' },
      },
    ],
    version: 'Popis odpovídá této verzi aplikace, její zdrojový kód je veřejný:',
  };
}

function english(keeps: PrivacyNotice['keeps']): PrivacyText {
  const hours = (n: number) => `${n}${NBSP}${n === 1 ? 'hour' : 'hours'}`;
  const days = (n: number) => `${n}${NBSP}${n === 1 ? 'day' : 'days'}`;
  return {
    lead: 'What personal data this app stores, why and for how long. The times given here are the ones it really deletes by.',
    who: {
      title: 'Who is responsible for the data',
      operator: 'Operator',
      contact: 'Contact',
      text: 'Write to this contact to learn what the app holds about you, or to have it corrected or deleted.',
      policy: "The operator's full policy",
    },
    why: 'Why',
    ground: 'Legal ground',
    howLong: 'How long',
    sections: [
      {
        id: 'visit',
        title: 'When you only look at the page',
        text: [
          'The app stores nothing about you. It has no advertising and no visitor statistics.',
          'Your browser remembers the language and the theme when you switch them, and the language also when the link you came by names it. When you choose English or switch back from it, it also stores the cookie bk_lang for one year. After an update of the app the tab notes that it has already reloaded once, and forgets it when you close it.',
          'The server the app runs on and the network in front of it (Cloudflare, for example) may keep their own access records, usually with the IP address. They may also store a technical cookie, for instance when they check that you are not a robot. The app neither creates nor deletes those records.',
        ],
      },
      {
        id: 'alerts',
        title: 'When you subscribe to e-mail alerts',
        text: ['Subscribing is voluntary. Without an address there is nowhere to send the alert, though.'],
        items: [
          {
            what: 'E-mail address and the language of the alerts',
            why: 'To send you a message about an outage and about its end.',
            ground: 'Your consent. You give it by confirming the e-mail and withdraw it by the link in any alert.',
            howLong: `Until you unsubscribe. A request nobody confirms is deleted after ${days(keeps.unconfirmedDays)}.`,
          },
          {
            what: 'The IP address the request came from',
            why: "So that nobody can flood other people's mailboxes through the form.",
            ground: 'Legitimate interest in protecting the form.',
            howLong: `${hours(keeps.signupIpHours)}.`,
          },
          {
            what: 'A record of the message sent: address, subject and result, not its text',
            why: 'To find out whether the message really went out.',
            ground: 'Legitimate interest in reliable delivery.',
            howLong: `The full address ${days(keeps.logAddressDays)}, and it goes at once when you unsubscribe. After that only the first letter and the domain stay. The whole record is deleted after ${days(keeps.logDays)}.`,
          },
        ],
      },
      {
        id: 'account',
        title: 'When you have an account',
        text: ['An attempt to sign in is recorded even for somebody without an account.'],
        items: [
          {
            what: 'Account name, e-mail, a hash of the password and what you add: phone number, WhatsApp key, a chat in Telegram (its number and your name there), a linked account of another service, two-factor sign-in',
            why: 'To make the account work and to send you the alerts you set up.',
            ground: 'Performance of the agreement about the account.',
            howLong: `Until the account is deleted, a chat in Telegram until you unlink it. The account name stays with the outages you took over, closed or wrote about, with the recommendations you muted and, for ${days(keeps.eventDays)} after their end, with the announcements you published.`,
          },
          {
            what: 'A record of sign-ins, failed ones included, of changes and of commands to switch a server on: account name, IP address, browser and what they were about. When an administrator changes your e-mail, also the old and the new address.',
            why: 'To notice a misused account and to find out who did what.',
            ground: 'Legitimate interest in security.',
            howLong: `${days(keeps.auditDays)}, also after the account is deleted.`,
          },
          {
            what: 'Whether you may switch any of the watched servers on, and when you did. Administrators get an e-mail with the account name about every such command.',
            why: 'So that only those an administrator allowed switch a server on, and so that it is clear what happened to it.',
            ground: 'Legitimate interest in running the server.',
            howLong: `The permission: until an administrator takes it back or until you lose access to the device. The commands: ${days(keeps.eventDays)}, without the account name once the account is deleted.`,
          },
          {
            what: 'A record of the messages sent to you: e-mail, phone number or the number of the chat, subject and result, not the text',
            why: 'To find out whether the message really went out.',
            ground: 'Legitimate interest in reliable delivery.',
            howLong: `${days(keeps.logDays)}, also after the account is deleted.`,
          },
          {
            what: 'The sign-in cookie, and notes in the browser whether your menu is collapsed and which view of the overview you chose',
            why: 'So that the app knows you on the next page.',
            ground: 'It is necessary, signing in does not work without it.',
            howLong: 'The cookie until you sign out or close the browser, the notes until you clear the browser data.',
          },
        ],
      },
      {
        id: 'devices',
        title: 'When you run the agent on your device',
        text: [
          'Only administrators and the people they gave access to the device see the measurements. About devices connected to a router the agent sends only numbers, no names or addresses. It removes addresses from the errors in the router log before it sends them.',
        ],
        items: [
          {
            what: 'Load, disks, running programs and network. For a router also its IP addresses, the Wi-Fi name, the mobile operator and the addresses its WireGuard VPN peers connect from.',
            why: 'So that the app notices a fault and shows what came before it.',
            ground: 'Legitimate interest in watching over the device.',
            howLong: [
              'Addresses and the detailed state: until the next report of the agent.',
              `Measurements: ${days(keeps.measurementDays)}.`,
              keeps.programDays > 0
                ? `Names of programs: ${days(keeps.programDays)}.`
                : 'Names of programs: until the next report of the agent.',
              ...(keeps.speedtestDays ? [`Speed tests: ${days(keeps.speedtestDays)}.`] : []),
              ...(keeps.diskDays ? [`State of the disks by day: ${days(keeps.diskDays)}.`] : []),
              `Events, a changed IPv6 with both addresses: ${days(keeps.eventDays)}.`,
              'Daily summaries and commands sent to the agent: until the device is removed.',
              'Outages with their reason: for good, also after the device is removed.',
            ].join('\n'),
          },
        ],
      },
      {
        id: 'players',
        title: 'When you are on a watched server',
        text: ['This concerns only Minecraft and Discord servers, if the operator watches any.'],
        items: [
          {
            what: 'Names of the players or members online right now, which the server itself makes public. For Discord also their status, the game they run and the voice channel.',
            why: 'So that people with an account see who is there. The public page shows only numbers.',
            ground: "Legitimate interest in an overview of the operator's own server.",
            howLong: 'Until the next successful check, which overwrites the list. Older lists are not kept.',
          },
        ],
      },
      {
        id: 'recipients',
        title: 'Who gets to the data',
        list: [
          'The operator and the administrators they gave access to.',
          'The hosting the app runs on, its backups included, and the mail server the e-mails go through.',
          'For accounts also the services you have SMS, WhatsApp or messages to Telegram sent through, and the service you sign in with.',
          'Check nodes, if the operator runs any (for example on Cloudflare): only the addresses of the services and devices they test.',
          'The channels the operator has alerts sent to (for example Discord, Slack, Telegram, Pushover or PagerDuty): the name of the service or device, what happened and when. When messages to somebody keep failing, also their shortened e-mail, phone number or number of the chat.',
        ],
        after: ['Some of these services may be outside the European Union. The app sends the data to nobody else.'],
      },
      {
        id: 'rights',
        title: 'Your rights',
        text: [
          'You can ask what the operator holds about you and for a copy of it, and have it corrected, deleted or restricted. What you entered yourself you can also get as a file for another service. You can object to anything done on the ground of legitimate interest.',
          'You can withdraw your consent to the alerts at any time by unsubscribing. It does not affect what happened before.',
          'Writing to the contact above is enough. You can also complain to a supervisory authority, in Czechia it is this one:',
        ],
        link: { href: 'https://uoou.gov.cz', label: 'Office for Personal Data Protection' },
      },
    ],
    version: 'This text matches this version of the app, its source code is public:',
  };
}
