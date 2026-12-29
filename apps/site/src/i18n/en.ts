/**
 * English copy of the website. cs.ts has the same shape (the `Dict` type
 * below), so a key missing in one language fails the type check instead of
 * showing up as an empty heading. The topics of the documentation are in
 * pages/docs.astro and pages/cs/docs.astro.
 *
 * Every claim here is backed by the code (apps/status, the agents submodule,
 * apps/worker). What is not built yet stands only under changelog.plan.
 */
import { ANALYTICS_TOKEN } from '../lib/site-facts.js';
import { UPGRADE_STEPS } from '../../../monitor/src/lib/upgrade-steps';

// What the site may say about third parties depends on the visit counter.
const COUNTER = ANALYTICS_TOKEN !== '';

export const en = {
  lang: 'en',
  locale: 'en-GB',
  ogLocale: 'en_US',

  layout: {
    defaultTitle: 'Self-hosted uptime monitoring: servers, websites, OpenWrt | Blood Kings',
    defaultDescription:
      'Self-hosted uptime monitoring on PHP and MySQL hosting, no Docker needed. Agents for Linux, Windows and OpenWrt, status pages and alerts. Open source, MIT.',
    ogImageAlt:
      'Blood Kings Monitoring. Watches websites, servers and routers. Under the headline is the overview of the app with example data.',
    features: 'Features',
    download: 'Install',
    docs: 'Docs',
    changelog: 'What’s new',
    liveStatus: 'Live demo',
    ownName: 'English',
    mainNav: 'Main navigation',
    footerNav: 'Footer',
    skipToContent: 'Skip to content',
    themeDark: 'Dark theme (click for light)',
    themeLight: 'Light theme (click to follow the system)',
    themeSystem: 'System theme (click for dark)',
    menu: 'Menu',
    licence: 'MIT licence',
    privacy: 'Privacy',
    build: 'build',
  },

  copy: { copy: 'Copy', copied: 'Copied', failed: 'Copy failed' },

  // The front page: what it is, what it watches, what happens then, how to start.
  front: {
    title: 'Self-hosted uptime monitoring: servers, websites, OpenWrt | Blood Kings',
    description:
      'Self-hosted uptime monitoring on PHP and MySQL hosting, no Docker needed. Agents for Linux, Windows and OpenWrt, status pages and alerts. Open source, MIT.',
    hero: {
      title: 'Watches websites, servers and routers.',
      sub: 'Monitoring that runs on ordinary web hosting with PHP and MySQL. When something stops working, it lets you know. It is free and open source.',
      install: 'Install',
      demo: 'Live demo',
      shotAlt:
        'The overview in the app: nine monitored services, each with its state, the last 30 days, uptime and response time. At the top a warning that the disk of db01 is filling up.',
      shotNote: 'The overview in the app, with example data.',
    },
    watches: {
      title: 'What it watches',
      head: ['What', 'What you learn', 'What it needs'],
      rows: [
        {
          icon: 'globe',
          name: 'Websites',
          learn: 'Whether they respond, how fast, and when the certificate or the domain expires.',
          need: 'Just the address',
        },
        {
          icon: 'server',
          name: 'Servers',
          learn: 'Processor, memory, disks and network, on Linux also pending updates.',
          need: 'A script for Linux, Windows or Docker',
        },
        {
          icon: 'router',
          name: 'Routers',
          learn: 'Internet, ports, Wi-\u2060Fi, disks and whether the LTE backup will work.',
          need: 'A script for OpenWrt or Turris OS',
        },
        {
          icon: 'headset',
          name: 'TeamSpeak, Minecraft, Discord',
          learn: 'Whether they are up and how many people are online.',
          need: 'The address, for TeamSpeak an open ServerQuery port too. For Discord the server ID and its widget turned on.',
        },
        {
          icon: 'heart',
          name: 'Backups and jobs',
          learn: 'That a job has not reported in on time, so it probably did not run.',
          need: 'One line at the end of the job',
        },
      ],
      more: 'All features and what it does not do',
    },
    then: {
      title: 'When something breaks',
      items: [
        {
          title: 'It lets you know',
          body: 'By e-mail, SMS, Telegram, Discord, Slack, WhatsApp, Pushover or PagerDuty. Several outages at once arrive in one message.',
        },
        {
          title: 'It tells everyone else',
          body: 'On a public status page with your name and logo. People can sign up for e-mail alerts there.',
        },
        {
          title: 'It tries to fix it',
          body: 'It restarts a stopped service or the internet connection of a router, and switches a rented server on. Only when you allow it.',
        },
        { title: 'It makes nothing up', body: 'What nobody measured is a dash, not a zero.' },
      ],
      mailAlt: 'An e-mail alert saying that the website shop.example.org does not respond.',
      statusAlt:
        'The public status page on a phone: shop.example.org is down, the page says since when and what the administrator wrote about it, and all services follow.',
      note: 'An alert and the status page, with example data.',
    },
    router: {
      title: 'Sees the router from the inside',
      body: 'Which ports are up and how fast, how many devices are behind each of them, and whether the router can keep up with the line you pay for. The MAC addresses of your devices never leave the router.',
      more: 'What it does for routers',
      shotAlt:
        'The ports of a router in the app: WAN, the LTE backup and five LAN ports, each with its speed and the number of devices.',
      note: 'The ports of a router in the app, with example data.',
    },
    start: {
      title: 'How to start',
      steps: [
        {
          title: 'Upload the ZIP to your hosting',
          body: 'PHP 8.2, a MySQL database and cron every minute are enough.',
        },
        { title: 'Open the installer', body: 'It creates the tables and your account.' },
        {
          title: 'Add what to watch',
          body: 'A website by its address, a server or a router with a command the app gives you.',
        },
      ],
      install: 'Install',
      docs: 'Documentation',
    },
  },

  // /features/: a name and a sentence per line, grouped by what is watched.
  features: {
    title: 'What it does',
    lead: 'Everything here is in the released version. What is missing is at the end.',
    parts: [
      {
        id: 'websites',
        title: 'Websites and domains',
        items: [
          {
            name: 'Response',
            text: 'Whether the website responds and how fast. If you like, also whether a certain text is on the page, or that a database error, for example, is not.',
          },
          {
            name: 'Certificate',
            text: 'An alert 14 days before it expires, or as many as you set. It also spots a certificate that browsers refuse.',
          },
          {
            name: 'Domain',
            text: 'An alert 30, 14, 7 and 1 day before the registration ends. It asks the registry, so it does not matter where you bought the domain. For .eu and .de you enter the date yourself.',
          },
          {
            name: 'Ports and games',
            text: 'Any TCP port, Minecraft, TeamSpeak and Discord, with the number of people online.',
          },
        ],
      },
      {
        id: 'servers',
        title: 'Servers',
        items: [
          { name: 'Load', text: 'Processor, memory, disks and network. The script is for Linux, Windows and Docker.' },
          {
            name: 'Disk health',
            text: 'An alert when a disk itself reports that it is failing (SMART) or when it turns read-only.',
          },
          {
            name: 'Updates',
            text: 'How many are pending on Linux and how many of them are security fixes. It installs nothing.',
          },
          {
            name: 'Services',
            text: 'It finds what runs on the server and offers to watch it. In an outage you see whether the whole server is down or only that service. With systemd it also says what has failed.',
          },
          {
            name: 'No open port',
            text: 'The script sends a report every five minutes and exits. Nothing listens on the server.',
          },
        ],
      },
      {
        id: 'routers',
        title: 'OpenWrt and Turris routers',
        items: [
          { name: 'Ports', text: 'Which ones are up, how fast, and how many devices are behind each.' },
          { name: 'Internet', text: 'Whether the line and the router can handle the speed you pay for.' },
          { name: 'Wi-\u2060Fi', text: 'Channel, clients, signal and load. It does not scan the air around you.' },
          {
            name: 'LTE backup',
            text: 'The signal and the connection of a Huawei HiLink modem, and a ping through it every 15 minutes, so you know that the backup will work.',
          },
          {
            name: 'Privacy',
            text: 'The router does not send the names, MAC addresses or IP addresses of the devices in your network. Only for WireGuard it sends the address a device connected from.',
          },
        ],
      },
      {
        id: 'jobs',
        title: 'Backups and jobs',
        items: [
          {
            name: 'Backups and cron',
            text: 'The job reports in when it finishes. If it does not do so in time, you get an alert.',
          },
          {
            name: 'The monitoring itself',
            text: 'A watchdog at Cloudflare notices when the checks stop. You deploy it to your own account.',
          },
        ],
      },
      {
        id: 'alerts',
        title: 'Alerts',
        items: [
          {
            name: 'Where they go',
            text: 'E-\u2060mail, SMS (Twilio or SMSbrána.cz), WhatsApp (CallMeBot), Telegram, Discord, Slack, Pushover and PagerDuty. In Telegram everybody has a chat of their own.',
          },
          {
            name: 'Fewer messages',
            text: 'What goes down together arrives in one message, and everybody finds only their own services in it.',
          },
          { name: 'Quiet hours', text: 'During the hours you set, only what cannot wait gets through.' },
          {
            name: 'When nobody reacts',
            text: 'An outage nobody takes over goes to another address (a webhook).',
          },
        ],
      },
      {
        id: 'status-pages',
        title: 'Status pages',
        items: [
          {
            name: 'What they show',
            text: 'Only the services you choose, without their addresses. Also outages and planned maintenance.',
          },
          {
            name: 'Look',
            text: 'Your logo, colour and links. You can have several pages, each with its own services.',
          },
          {
            name: 'Subscribing',
            text: 'By e-\u2060mail or RSS. You can also put a badge with the state on your own website.',
          },
        ],
      },
      {
        id: 'repairs',
        title: 'Small repairs',
        items: [
          {
            name: 'What it repairs',
            text: 'It restarts a stopped service on Linux and the internet connection of a router. It switches a rented server on through the SolusVM panel.',
          },
          {
            name: 'When',
            text: 'Only when you allow it, at most three times a day and never during maintenance. If it does not help, you get a message.',
          },
          { name: 'Tried out', text: 'So far only in tests, not on a real server.' },
        ],
      },
      {
        id: 'accounts',
        title: 'Accounts and other tools',
        items: [
          {
            name: 'Sign-in',
            text: 'With a password and a code from your phone, or through GitHub, Google, Discord or GitLab.',
          },
          {
            name: 'Two kinds of accounts',
            text: 'An administrator sees and changes everything, a user sees only the services you give them.',
          },
          { name: 'Prometheus', text: 'Prometheus or Grafana can read the measured values as well.' },
        ],
      },
    ],
    limits: {
      title: 'What it does not do',
      items: [
        'No ICMP ping and no UDP checks. The “port” check is a TCP connection.',
        'No SNMP. A device without the script is watched from outside only.',
        'Checks run from your server. From elsewhere only when you put a probe of your own there.',
        'No native mobile app yet. The app works in the browser of a phone.',
        'The router script needs OpenWrt or Turris OS, not the firmware the router came with.',
      ],
    },
    install: 'Install',
    demo: 'Live demo',
  },

  // /download/: the server in four steps (components/InstallServer.astro) and
  // the script for a machine (components/AgentSelector.astro). The commands
  // are in the components, they are the same in both languages.
  install: {
    title: 'Install',
    lead: 'First the server, in four steps. Then you add what it should watch.',
    server: {
      title: 'The server',
      intro:
        'Ordinary web hosting is enough. Choose one outside the network you are going to watch: a server at home goes down with the line at home, and nobody is left to tell you.',
      db: {
        title: 'Create an empty database',
        text: 'In your hosting panel, create a MySQL database and a user with all rights to it. Write down the name, the user and the password.',
      },
      upload: {
        title: 'Download the ZIP and upload it',
        button: 'Download the ZIP',
        line: 'Latest release:',
        asOf: 'as of',
        lineNone:
          'No release has been published yet, so the button has nothing to download. Until the first one, build it from the source as shown below.',
        lineError:
          'The latest version could not be loaded. The button still downloads the latest release, if there is one.',
        text: 'Unzip `bloodkings-monitoring.zip` and upload the folders `status/` and `app/` to the root of your website, usually `public_html/`. Do not leave out the hidden files `app/.htaccess`, `status/.htaccess`, `status/.user.ini` and `status/uploads/.htaccess`. FTP programs often do not show them.',
      },
      setup: {
        title: 'Open the installer',
        text: 'It tests the database, creates the tables and then your account. Open it right after the upload. Until an account exists, anyone who finds the address can create it.',
      },
      cron: {
        title: 'Add the cron job',
        text: 'The installer shows a command and an address. In your hosting panel set one of them to every minute, whichever your hosting takes. After the first check the installer turns green and the server is running.',
      },
      req: {
        title: 'What exactly the hosting must offer',
        items: [
          'PHP 8.2 or newer with the PDO MySQL, cURL, mbstring and OpenSSL extensions',
          'A MySQL or MariaDB database',
          'A cron job every minute that runs a command or calls an address',
          'Apache with `.htaccess` and `mod_rewrite`, as on most shared hosting',
          'One domain or subdomain whose root holds both `/status` and `/app`',
          'HTTPS on that domain, because passwords and agent keys go through it',
          'Outbound HTTP and HTTPS, for the checks',
        ],
      },
      verify: {
        title: 'Check the downloaded file',
        text: 'Save `SHA256SUMS` next to the ZIP and run:',
        link: 'Download SHA256SUMS',
      },
      manual: {
        title: 'Install by hand, without the installer',
        schema: 'Import the tables from `status/schema.sql` into the empty database:',
        config: 'In `status/` copy `config.sample.php` to `config.php` and fill in the connection:',
        keys: 'Add `CRON_KEY` to the same file, any long random text. While it is empty, anyone who knows the address of `cron.php` can start the checks. You create the first account at `/app/setup`.',
      },
      cronLine: {
        title: 'The command or the address for cron',
        panel:
          'In your hosting panel enter this command and let it run every minute. `USER` is your account at the hosting:',
        url: 'Some hosting companies do not run a command, they call an address instead. The installer shows all of it with the key, and later the app does under Settings → General:',
        crontab: 'On your own server add the command to the crontab of the user the website runs as, with the stars:',
      },
      source: {
        title: 'Build it from the source',
        text: 'With git and Node.js 22 on your computer:',
        after:
          'Then upload `apps/status/` without its folder `tests/` as `status/`, and `apps/monitor/dist/` with its `.htaccess` as `app/`.',
      },
      check: {
        title: 'Make sure the checks are running',
        text: 'Open it in a browser, or run:',
        after:
          'Look for `"stale": false` and a time in `lastRunAt`. When `lastRunAt` is `null`, the checks have never run. Then look at the cron line and the path in it.',
      },
      update: {
        title: 'Update to a new version',
        text: UPGRADE_STEPS.en,
        news: 'The app itself tells the administrators about a new version and sends them one e-\u2060mail. The server asks GitHub about it once a day and GitHub learns only its address. You can switch it off in Settings.',
        link: 'The project on GitHub',
      },
    },
    agents: {
      title: 'What it should watch',
      intro: 'You add websites, domains and game servers in the app. A server or a router gets a small script.',
    },
    licence: {
      title: 'Licence',
      text: 'MIT. The bundled PHPMailer sends the e-\u2060mails and has a licence of its own, LGPL-2.1.',
      notices: 'Bundled licences',
      source: 'Source code on GitHub',
    },
  },

  // /docs/: the topics are in the pages themselves, here is what both share.
  docs: {
    title: 'Documentation',
    lead: 'Open the topic you need.',
    openAll: 'Open all',
    closeAll: 'Close all',
    data: {
      title: 'Where your data goes',
      lead: 'Nowhere from your server, except for this:',
      items: [
        'Alerts go to the channels you set.',
        'The registry of a domain is asked when its registration ends. It gets only the name. The list of registries comes from IANA.',
        'GitHub is asked once a day whether a new version is out. It learns only the address of the server. You can switch it off in Settings.',
        'The server asks ip-api.com where it stands on the map, and ipapi.co about your probes. The two services learn those IP addresses.',
        'And what you turn on yourself: sign-in through GitHub, Google, Discord or GitLab, and the SolusVM panel.',
      ],
      router:
        'The router does not send the names, MAC addresses or IP addresses of the devices in your network. Only for WireGuard it sends the address a device connected from. From its log it sends the five newest error lines, and first hides the addresses and the device names it recognises. You turn that off in the app when you edit the router.',
      site: COUNTER
        ? 'This website loads one script from elsewhere, the visit counter of Cloudflare.'
        : 'This website loads nothing from third parties.',
    },
    faqTitle: 'Questions',
    faq: [
      {
        q: 'Is it free?',
        a: 'Yes. You install it on your own hosting for free, the licence is MIT and you need no account with us.',
      },
      {
        q: 'Do I have to open a port on the router or the server?',
        a: 'No. The script only sends reports to your server over HTTPS. Remote actions, when you turn them on, come in the answer to such a report.',
      },
      {
        q: 'How much load does it put on the router?',
        a: 'Cron starts the script once a minute and nothing stays in memory after it. The app shows how much processor time the last run took.',
      },
      {
        q: 'Why do some values show a dash?',
        a: 'Nobody measured them. A sensor or a package is missing, the first measurement is still to come, or the data is old. A zero would be a measurement.',
      },
      {
        q: 'Does it work on Turris OS?',
        a: 'Yes. It is verified on the Turris 1.1 and the Turris Omnia. The Turris MOX and the Turris Omnia NG run the same system, so it should work on them too, but nobody has tried it there yet.',
      },
      {
        q: 'Is it any use without routers?',
        a: 'Yes. Websites, ports and backups need no script at all, and there is one for Linux, Windows and Docker.',
      },
    ],
  },

  // /changelog/: the plans, then the releases the worker reads from GitHub.
  changelog: {
    title: 'What’s new',
    lead: 'What is coming and what each version brought.',
    plan: {
      title: 'What we plan',
      items: [
        { name: 'Separate projects', text: 'Several projects and teams on one server.' },
        { name: 'A stable API', text: 'Version 1.0 and a documented way from one version to the next.' },
        { name: 'A mobile app', text: 'Alerts straight to a phone with iOS or Android.' },
      ],
    },
    releases: {
      title: 'Releases',
      waiting: 'Loading the releases…',
      noScript: 'The list of releases needs JavaScript, which does not run in this browser.',
      old: 'GitHub is not responding right now. The list is from {date}, a newer release may be missing.',
      none: 'No version has been released yet.',
      error: 'The releases could not be loaded.',
      empty: 'This version has no notes.',
      one: 'This release on GitHub',
      all: 'All releases on GitHub',
    },
  },

  notFound: {
    title: 'This page does not exist',
    text: 'The address is wrong or the page has moved. Try one of these:',
    home: 'Front page',
  },
};

export type Dict = typeof en;
