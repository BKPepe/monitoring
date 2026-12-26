# apps/site

The website of the project, [monitoring.bloodkings.eu](https://monitoring.bloodkings.eu):
static pages in Astro on Cloudflare Pages, in English and in Czech (`/cs/`).

## Commands

From the root of the repository:

| Command | What it does |
|---|---|
| `npm run dev:site` | The site on http://localhost:4321 |
| `npm run build -w apps/site` | Builds it into `apps/site/dist` |
| `npm run test -w apps/site` | The tests, they render every page in both languages |

## Where things are

- The words are in `src/i18n/en.ts` and `src/i18n/cs.ts`. A key missing in one of
  them is a type error. The topics of the documentation are in `src/pages/docs.astro`
  and `src/pages/cs/docs.astro`.
- The commands of the install guide are in `src/components/InstallServer.astro`.
  The steps for the scripts come from the app (`apps/monitor/src/lib/agent-install.ts`).
- The pictures in `src/assets/shots` show the app over example data. Take them
  again when the look of what they show changes.
- Versions and releases come from the Worker (`apps/worker`), the address is in
  `src/config.ts`.
- A page that is gone needs a line in `public/_redirects`.
- The privacy page appears once `SITE_OPERATOR` and `SITE_CONTACT` are set, and the
  visit counter with `SITE_ANALYTICS_TOKEN` (`src/lib/site-facts.js`).

Why it looks the way it does is in [DESIGN.md](DESIGN.md), in Czech.
