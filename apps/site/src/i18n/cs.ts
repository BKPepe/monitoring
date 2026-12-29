/**
 * Czech copy of the website. The `Dict` type from en.ts makes a missing or
 * extra key a type error.
 *
 * `czTypography` puts a non-breaking space after one-letter prepositions and
 * conjunctions (v, k, s, z, o, u, a, i), so a line never ends with one - the
 * Czech typesetting rule. It skips links and code, where a changed space
 * would change the meaning.
 */
import { ANALYTICS_TOKEN } from '../lib/site-facts.js';
import { UPGRADE_STEPS } from '../../../monitor/src/lib/upgrade-steps';
import type { Dict } from './en';

// What the site may say about third parties depends on the visit counter.
const COUNTER = ANALYTICS_TOKEN !== '';

const SKIP_KEYS = new Set(['href', 'code', 'lang', 'locale', 'ogLocale', 'icon', 'status']);
const ONE_LETTER = /(^|[\s(„])([vkszouaiVKSZOUAI]) /g;

function nbsp(text: string): string {
  // Twice, because the matches overlap in "a v síti". What stands between
  // backticks is code (Words.astro).
  return text
    .split('`')
    .map((part, i) => (i % 2 ? part : part.replace(ONE_LETTER, '$1$2 ').replace(ONE_LETTER, '$1$2 ')))
    .join('`');
}

export function czTypography<T>(value: T, key = ''): T {
  if (typeof value === 'string') return (SKIP_KEYS.has(key) ? value : nbsp(value)) as T;
  if (Array.isArray(value)) return value.map((v) => czTypography(v, key)) as T;
  if (value && typeof value === 'object') {
    return Object.fromEntries(Object.entries(value).map(([k, v]) => [k, czTypography(v, k)])) as T;
  }
  return value;
}

const raw: Dict = {
  lang: 'cs',
  locale: 'cs-CZ',
  ogLocale: 'cs_CZ',

  layout: {
    defaultTitle: 'Monitoring serverů, webů a routerů na vlastním hostingu | Blood Kings',
    defaultDescription:
      'Vlastní monitoring na PHP a MySQL, i na běžném hostingu a bez Dockeru. Agenti pro Linux, Windows a OpenWrt, stavové stránky a upozornění. Otevřený kód.',
    ogImageAlt:
      'Blood Kings Monitoring. Hlídá weby, servery a routery. Pod nadpisem je přehled aplikace s ukázkovými daty.',
    features: 'Funkce',
    download: 'Instalace',
    docs: 'Dokumentace',
    changelog: 'Změny',
    liveStatus: 'Živá ukázka',
    ownName: 'Česky',
    mainNav: 'Hlavní navigace',
    footerNav: 'Patička',
    skipToContent: 'Přeskočit na obsah',
    themeDark: 'Tmavý motiv (kliknutím světlý)',
    themeLight: 'Světlý motiv (kliknutím podle systému)',
    themeSystem: 'Motiv podle systému (kliknutím tmavý)',
    menu: 'Menu',
    licence: 'Licence MIT',
    privacy: 'Soukromí',
    build: 'sestavení',
  },

  copy: { copy: 'Kopírovat', copied: 'Zkopírováno', failed: 'Kopírování selhalo' },

  // The front page: what it is, what it watches, what happens then, how to start.
  front: {
    title: 'Monitoring serverů, webů a routerů na vlastním hostingu | Blood Kings',
    description:
      'Vlastní monitoring na PHP a MySQL, i na běžném hostingu a bez Dockeru. Agenti pro Linux, Windows a OpenWrt, stavové stránky a upozornění. Otevřený kód.',
    hero: {
      title: 'Hlídá weby, servery a routery.',
      sub: 'Monitoring, který běží na obyčejném webhostingu s PHP a MySQL. Když něco přestane fungovat, napíše vám. Je zdarma a má otevřený kód.',
      install: 'Nainstalovat',
      demo: 'Živá ukázka',
      shotAlt:
        'Přehled v aplikaci: devět hlídaných služeb, u každé stav, posledních 30 dní, dostupnost a odezva. Nahoře varování, že serveru db01 dochází disk.',
      shotNote: 'Přehled v aplikaci s ukázkovými daty.',
    },
    watches: {
      title: 'Co hlídá',
      head: ['Co', 'Co se dozvíte', 'Co k tomu potřebujete'],
      rows: [
        {
          icon: 'globe',
          name: 'Weby',
          learn: 'Jestli odpovídají, jak rychle a kdy skončí certifikát nebo doména.',
          need: 'Jen adresu',
        },
        {
          icon: 'server',
          name: 'Servery',
          learn: 'Procesor, paměť, disky a síť, na Linuxu i čekající aktualizace.',
          need: 'Skript pro Linux, Windows nebo Docker',
        },
        {
          icon: 'router',
          name: 'Routery',
          learn: 'Internet, porty, Wi-\u2060Fi, disky a jestli zabere záložní LTE.',
          need: 'Skript pro OpenWrt nebo Turris OS',
        },
        {
          icon: 'headset',
          name: 'TeamSpeak, Minecraft, Discord',
          learn: 'Jestli běží a kolik je tam lidí.',
          need: 'Adresu, u TeamSpeaku i otevřený port ServerQuery. U Discordu číslo serveru a zapnutý widget.',
        },
        {
          icon: 'heart',
          name: 'Zálohy a úlohy',
          learn: 'Že se úloha včas neozvala, takže nejspíš neproběhla.',
          need: 'Jeden řádek na konec úlohy',
        },
      ],
      more: 'Všechny funkce a co neumí',
    },
    then: {
      title: 'Když se něco stane',
      items: [
        {
          title: 'Napíše vám',
          body: 'E-mailem, SMS, na Telegram, Discord, Slack, WhatsApp, Pushover nebo přes PagerDuty. Víc výpadků najednou přijde v jedné zprávě.',
        },
        {
          title: 'Ukáže to ostatním',
          body: 'Na veřejné stavové stránce s vaším názvem a logem. Lidé si tam mohou zapnout zprávy e-\u2060mailem.',
        },
        {
          title: 'Zkusí to spravit',
          body: 'Restartuje zastavenou službu nebo připojení routeru k internetu a zapne pronajatý server. Jen když mu to povolíte.',
        },
        { title: 'Nevymýšlí si', body: 'Co nikdo nezměřil, je pomlčka, ne nula.' },
      ],
      mailAlt: 'E-mail s upozorněním, že web shop.example.org neodpovídá.',
      statusAlt:
        'Veřejná stavová stránka na telefonu: shop.example.org je mimo provoz, je vidět odkdy a co k tomu píše správce, a pod tím jsou všechny služby.',
      note: 'E-mail o výpadku a stavová stránka s ukázkovými daty.',
    },
    router: {
      title: 'Do routeru vidí zevnitř',
      body: 'Který port jede a jak rychle, kolik zařízení je za ním a jestli router stačí na internet, který platíte. MAC adresy zařízení router nikdy neopustí.',
      more: 'Co umí u routerů',
      shotAlt: 'Porty routeru v aplikaci: WAN, záložní LTE a pět portů LAN, u každého rychlost a počet zařízení.',
      note: 'Porty routeru v aplikaci s ukázkovými daty.',
    },
    start: {
      title: 'Jak začít',
      steps: [
        { title: 'Nahrajte ZIP na hosting', body: 'Stačí PHP 8.2, databáze MySQL a cron každou minutu.' },
        { title: 'Otevřete instalátor', body: 'Založí tabulky i váš účet.' },
        {
          title: 'Přidejte, co má hlídat',
          body: 'Web přidáte adresou, server a router příkazem, který vám aplikace vypíše.',
        },
      ],
      install: 'Nainstalovat',
      docs: 'Dokumentace',
    },
  },

  // /cs/features/: jméno a věta na řádek, podle toho, co se hlídá.
  features: {
    title: 'Co umí',
    lead: 'Všechno tady je ve vydané verzi. Co chybí, je na konci.',
    parts: [
      {
        id: 'websites',
        title: 'Weby a domény',
        items: [
          {
            name: 'Odpověď',
            text: 'Jestli web odpovídá a jak rychle. Když chcete, i jestli je na stránce určitý text, nebo jestli tam naopak není třeba chyba databáze.',
          },
          {
            name: 'Certifikát',
            text: 'Napíše 14 dní před koncem, nebo kolik si nastavíte. Pozná i certifikát, který prohlížeče odmítnou.',
          },
          {
            name: 'Doména',
            text: 'Napíše 30, 14, 7 a 1 den před koncem registrace. Ptá se registru, takže nezáleží na tom, u koho doménu máte. U .eu a .de datum zadáte sami.',
          },
          { name: 'Porty a hry', text: 'Jakýkoli TCP port, Minecraft, TeamSpeak a Discord, i s počtem lidí.' },
        ],
      },
      {
        id: 'servers',
        title: 'Servery',
        items: [
          { name: 'Vytížení', text: 'Procesor, paměť, disky a síť. Skript je pro Linux, Windows a Docker.' },
          {
            name: 'Zdraví disků',
            text: 'Napíše, když disk sám hlásí, že dosluhuje (SMART), nebo když se přepne jen pro čtení.',
          },
          {
            name: 'Aktualizace',
            text: 'Kolik jich na Linuxu čeká a kolik z nich opravuje bezpečnost. Nic neinstaluje.',
          },
          {
            name: 'Služby',
            text: 'Najde, co na serveru běží, a nabídne, že to bude hlídat. Při výpadku je vidět, jestli stojí celý server, nebo jen ta služba. Se systemd řekne i to, co selhalo.',
          },
          {
            name: 'Žádný otevřený port',
            text: 'Skript každých pět minut odešle hlášení a skončí. Na serveru nic nenaslouchá.',
          },
        ],
      },
      {
        id: 'routers',
        title: 'Routery s OpenWrt a Turris',
        items: [
          { name: 'Porty', text: 'Který jede, jak rychle a kolik zařízení je za ním.' },
          { name: 'Internet', text: 'Jestli linka i router unesou rychlost, kterou platíte.' },
          { name: 'Wi-\u2060Fi', text: 'Kanál, klienti, signál a vytížení. Okolí neprohledává.' },
          {
            name: 'Záložní LTE',
            text: 'Signál a připojení modemu Huawei HiLink a každých 15 minut ping přes něj, takže víte, že záloha zabere.',
          },
          {
            name: 'Soukromí',
            text: 'Jména, MAC ani IP adresy zařízení ve vaší síti router neposílá. Jen u WireGuardu pošle adresu, ze které se zařízení připojilo.',
          },
        ],
      },
      {
        id: 'jobs',
        title: 'Zálohy a úlohy',
        items: [
          { name: 'Zálohy a cron', text: 'Úloha se na konci sama ohlásí. Když to včas neudělá, přijde upozornění.' },
          {
            name: 'Samotný monitoring',
            text: 'Hlídač u Cloudflaru pozná, že kontroly přestaly běžet. Nasadíte si ho do svého účtu.',
          },
        ],
      },
      {
        id: 'alerts',
        title: 'Upozornění',
        items: [
          {
            name: 'Kam přijdou',
            text: 'E-\u2060mail, SMS (Twilio nebo SMSbrána.cz), WhatsApp (CallMeBot), Telegram, Discord, Slack, Pushover a PagerDuty. V Telegramu má každý vlastní chat.',
          },
          {
            name: 'Méně zpráv',
            text: 'Co spadne najednou, přijde v jedné zprávě a každý v ní najde jen svoje služby.',
          },
          { name: 'Tiché hodiny', text: 'V hodinách, které si nastavíte, přijde jen to, co nepočká.' },
          {
            name: 'Když nikdo nereaguje',
            text: 'Výpadek, který nikdo nepřevezme, pošle na další adresu (webhook).',
          },
        ],
      },
      {
        id: 'status-pages',
        title: 'Stavové stránky',
        items: [
          {
            name: 'Co ukážou',
            text: 'Jen služby, které vyberete, bez jejich adres. K tomu výpadky a plánovanou údržbu.',
          },
          { name: 'Vzhled', text: 'Vaše logo, barva a odkazy. Stránek může být víc, každá s jinými službami.' },
          { name: 'Odběr', text: 'E-\u2060mailem nebo přes RSS. Odznak se stavem dáte i na vlastní web.' },
        ],
      },
      {
        id: 'repairs',
        title: 'Drobné opravy',
        items: [
          {
            name: 'Co opraví',
            text: 'Restartuje zastavenou službu na Linuxu a připojení routeru k internetu. Pronajatý server zapne přes panel SolusVM.',
          },
          {
            name: 'Kdy',
            text: 'Jen když to povolíte, nejvýš třikrát za den a nikdy při údržbě. Když to nepomůže, napíše vám.',
          },
          { name: 'Vyzkoušeno', text: 'Zatím jen v testech, ne na skutečném serveru.' },
        ],
      },
      {
        id: 'accounts',
        title: 'Účty a jiné nástroje',
        items: [
          {
            name: 'Přihlášení',
            text: 'Heslem a kódem z telefonu, nebo přes GitHub, Google, Discord či GitLab.',
          },
          {
            name: 'Dva druhy účtů',
            text: 'Správce vidí a mění všechno, uživatel vidí jen služby, které mu přidělíte.',
          },
          { name: 'Prometheus', text: 'Naměřené hodnoty si může brát i Prometheus nebo Grafana.' },
        ],
      },
    ],
    limits: {
      title: 'Co neumí',
      items: [
        'ICMP ping ani kontroly UDP neumí. Kontrola „portu“ je spojení přes TCP.',
        'SNMP neumí. Zařízení bez skriptu se hlídá jen zvenku.',
        'Kontroly běží z vašeho serveru. Odjinud jen tehdy, když si tam dáte vlastní měřicí uzel.',
        'Mobilní aplikace zatím není. Přehled funguje v prohlížeči telefonu.',
        'Skript pro routery potřebuje OpenWrt nebo Turris OS, ne firmware od výrobce.',
      ],
    },
    install: 'Nainstalovat',
    demo: 'Živá ukázka',
  },

  // /cs/download/: server ve čtyřech krocích (components/InstallServer.astro)
  // a skript na stroj (components/AgentSelector.astro). Příkazy jsou
  // v komponentách, jsou v obou jazycích stejné.
  install: {
    title: 'Instalace',
    lead: 'Nejdřív server, čtyři kroky. Potom přidáte, co má hlídat.',
    server: {
      title: 'Server',
      intro:
        'Stačí obyčejný webhosting. Vyberte ho mimo síť, kterou budete hlídat: server doma spadne s domácí linkou a nemá vám to kdo napsat.',
      db: {
        title: 'Založte prázdnou databázi',
        text: 'V administraci hostingu založte databázi MySQL a uživatele se všemi právy k ní. Poznamenejte si název, uživatele a heslo.',
      },
      upload: {
        title: 'Stáhněte ZIP a nahrajte ho',
        button: 'Stáhnout ZIP',
        line: 'Poslední vydání:',
        asOf: 'zjištěno',
        lineNone:
          'Zatím nevyšlo žádné vydání, takže tlačítko nemá co stáhnout. Do prvního vydání si ho sestavte ze zdrojového kódu podle postupu níže.',
        lineError: 'Poslední verzi se nepodařilo načíst. Tlačítko přesto stáhne poslední vydání, pokud nějaké je.',
        text: 'Rozbalte `bloodkings-monitoring.zip` a složky `status/` a `app/` nahrajte do kořene webu, většinou je to `public_html/`. Nevynechejte skryté soubory `app/.htaccess`, `status/.htaccess`, `status/.user.ini` a `status/uploads/.htaccess`. Programy pro FTP je často neukazují.',
      },
      setup: {
        title: 'Otevřete instalátor',
        text: 'Vyzkouší databázi, založí tabulky a potom váš účet. Otevřete ho hned po nahrání. Dokud účet neexistuje, může ho založit každý, kdo adresu najde.',
      },
      cron: {
        title: 'Přidejte cron',
        text: 'Instalátor ukáže příkaz a adresu. V administraci hostingu nastavte jedno z nich na každou minutu, podle toho, co váš hosting umí. Po první kontrole instalátor zezelená a server běží.',
      },
      req: {
        title: 'Co přesně musí hosting umět',
        items: [
          'PHP 8.2 nebo novější s rozšířeními PDO MySQL, cURL, mbstring a OpenSSL',
          'Databáze MySQL nebo MariaDB',
          'Cron každou minutu, který spustí příkaz nebo zavolá adresu',
          'Apache s `.htaccess` a `mod_rewrite`, jako na většině sdílených hostingů',
          'Jedna doména nebo subdoména, v jejímž kořeni leží `/status` i `/app`',
          'HTTPS na té doméně, chodí tudy hesla i klíče agentů',
          'Odchozí HTTP a HTTPS, pro kontroly',
        ],
      },
      verify: {
        title: 'Ověřit stažený soubor',
        text: 'Uložte `SHA256SUMS` vedle ZIPu a spusťte:',
        link: 'Stáhnout SHA256SUMS',
      },
      manual: {
        title: 'Nainstalovat ručně, bez instalátoru',
        schema: 'Do prázdné databáze nahrajte tabulky ze `status/schema.sql`:',
        config: 'Ve složce `status/` zkopírujte `config.sample.php` na `config.php` a vyplňte připojení:',
        keys: 'Do stejného souboru přidejte `CRON_KEY`, libovolný dlouhý náhodný text. Dokud je prázdný, spustí kontroly každý, kdo zná adresu `cron.php`. První účet založíte na `/app/setup`.',
      },
      cronLine: {
        title: 'Příkaz nebo adresa pro cron',
        panel:
          'V administraci hostingu zadejte tenhle příkaz a opakování každou minutu. `USER` je váš účet na hostingu:',
        url: 'Některé hostingy příkaz nespustí a místo něj volají adresu. Celou, i s klíčem, ji ukáže instalátor a potom aplikace v části Nastavení → Obecné:',
        crontab: 'Na vlastním serveru přidejte příkaz do crontabu uživatele, pod kterým běží web, i s hvězdičkami:',
      },
      source: {
        title: 'Sestavit ze zdrojového kódu',
        text: 'S gitem a Node.js 22 na svém počítači:',
        after:
          'Potom nahrajte `apps/status/` bez složky `tests/` jako `status/` a `apps/monitor/dist/` i se souborem `.htaccess` jako `app/`.',
      },
      check: {
        title: 'Ověřit, že kontroly běží',
        text: 'Otevřete v prohlížeči, nebo spusťte:',
        after:
          'Hledejte `"stale": false` a čas v `lastRunAt`. Když je v `lastRunAt` `null`, kontroly ještě nikdy neběžely. Pak se podívejte na řádek cronu a cestu v něm.',
      },
      update: {
        title: 'Přejít na novou verzi',
        text: UPGRADE_STEPS.cs,
        news: 'Že vyšla nová verze, řekne správcům sama aplikace a pošle jim o ní jeden e-mail. Server se na ni jednou denně zeptá GitHubu a ten se při tom dozví jen jeho adresu. V Nastavení se to dá vypnout.',
        link: 'Projekt na GitHubu',
      },
    },
    agents: {
      title: 'Co má hlídat',
      intro: 'Weby, domény a herní servery přidáte v aplikaci. Na server nebo router patří malý skript.',
    },
    licence: {
      title: 'Licence',
      text: 'MIT. Přibalený PHPMailer odesílá e-\u2060maily a má vlastní licenci, LGPL-2.1.',
      notices: 'Přibalené licence',
      source: 'Zdrojový kód na GitHubu',
    },
  },

  // /cs/docs/: témata jsou přímo ve stránkách, tady je to, co mají společné.
  docs: {
    title: 'Dokumentace',
    lead: 'Otevřete si to, co zrovna řešíte.',
    openAll: 'Otevřít všechno',
    closeAll: 'Zavřít všechno',
    data: {
      title: 'Kam putují data',
      lead: 'Z vašeho serveru nikam, kromě tohohle:',
      items: [
        'Upozornění jdou do kanálů, které si nastavíte.',
        'Registru domény se server ptá, kdy končí její registrace. Pošle mu jen jméno. Seznam registrů stahuje od organizace IANA.',
        'GitHubu se jednou denně ptá, jestli vyšla nová verze. GitHub se při tom dozví jen adresu serveru. V Nastavení se to dá vypnout.',
        'Kde na mapě leží váš server, zjišťuje u ip-api.com, a kde leží vaše měřicí uzly, u ipapi.co. Obě služby při tom vidí jejich IP adresy.',
        'A co si zapnete sami: přihlášení přes GitHub, Google, Discord či GitLab a panel SolusVM.',
      ],
      router:
        'Jména, MAC ani IP adresy zařízení ve vaší síti router neposílá. Jen u WireGuardu pošle adresu, ze které se zařízení připojilo. Z logu posílá pět nejnovějších chybových řádků, adresy a jména zařízení, která pozná, v nich nejdřív skryje. Vypnete to v aplikaci při úpravě routeru.',
      site: COUNTER
        ? 'Tento web načítá odjinud jediný skript, počítadlo návštěv od Cloudflare.'
        : 'Tento web nic nenačítá od třetích stran.',
    },
    faqTitle: 'Časté dotazy',
    faq: [
      {
        q: 'Je to zdarma?',
        a: 'Ano. Na vlastní hosting si ho nainstalujete zdarma, licence je MIT a účet u nás k tomu nepotřebujete.',
      },
      {
        q: 'Musím na routeru nebo serveru otevřít port?',
        a: 'Ne. Skript jen odesílá hlášení na váš server přes HTTPS. Vzdálené akce, když je zapnete, přijdou v odpovědi na takové hlášení.',
      },
      {
        q: 'Jak moc to router zatíží?',
        a: 'Cron skript spustí jednou za minutu a v paměti po něm nic nezůstane. Kolik času procesoru zabral poslední běh, ukáže aplikace.',
      },
      {
        q: 'Proč je u některých hodnot pomlčka?',
        a: 'Nikdo je nezměřil. Chybí senzor nebo balíček, první měření teprve přijde, nebo jsou data stará. Nula by byla měření.',
      },
      {
        q: 'Funguje to na Turris OS?',
        a: 'Ano. Na routerech Turris 1.1 a Turris Omnia je to ověřené. Turris MOX a Turris Omnia NG mají stejný systém, takže by to na nich mělo fungovat také, vyzkoušené to tam ale zatím není.',
      },
      {
        q: 'Má to smysl i bez routerů?',
        a: 'Ano. Weby, porty a zálohy žádný skript nepotřebují a pro servery je skript pro Linux, Windows a Docker.',
      },
    ],
  },

  // /cs/changelog/: plány a pod nimi vydání, která worker čte z GitHubu.
  changelog: {
    title: 'Změny',
    lead: 'Co chystáme a co která verze přinesla. Popisy verzí jsou anglicky.',
    plan: {
      title: 'Co chystáme',
      items: [
        { name: 'Oddělené projekty', text: 'Víc projektů a týmů na jednom serveru.' },
        { name: 'Stabilní API', text: 'Verze 1.0 a popsaný přechod z jedné verze na další.' },
        { name: 'Mobilní aplikace', text: 'Upozornění rovnou do telefonu s iOS nebo Androidem.' },
      ],
    },
    releases: {
      title: 'Vydání',
      waiting: 'Načítám vydání…',
      noScript: 'Seznam vydání potřebuje JavaScript, který v tomhle prohlížeči neběží.',
      old: 'GitHub teď neodpovídá. Seznam je z {date}, novější vydání v něm může chybět.',
      none: 'Zatím nevyšla žádná verze.',
      error: 'Vydání se nepodařilo načíst.',
      empty: 'K této verzi není popis.',
      one: 'Tohle vydání na GitHubu',
      all: 'Všechna vydání na GitHubu',
    },
  },

  notFound: {
    title: 'Tahle stránka neexistuje',
    text: 'Adresa je špatně, nebo se stránka přesunula. Zkuste to odsud:',
    home: 'Úvod',
  },
};

export const cs: Dict = czTypography(raw);
