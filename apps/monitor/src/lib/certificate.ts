/**
 * What the check of a website's certificate found (bk_cert_state in PHP). The
 * keys cert_state and cert_host of a monitor's details.
 */
const PROBLEMS = {
  name: ['cert.name', 'Je vystavený na jiné jméno'],
  expired: ['cert.expired', 'Vypršel'],
  not_yet: ['cert.not_yet', 'Ještě neplatí'],
  self_signed: ['cert.self_signed', 'Server si ho vystavil sám'],
  unknown_ca: ['cert.unknown_ca', 'Vydala ho autorita, kterou monitoring nezná'],
  issuer: ['cert.issuer', 'Nepodařilo se ověřit vydavatele'],
  other: ['cert.other', 'Neprošel ověřením'],
} as const;

type Translate = (key: string, fallback: string) => string;

/**
 * The words for a certificate that does not pass, with the server that has it:
 * it may be one that only sends the visitor on. Null when nothing is wrong with
 * it, or nobody knows of anything.
 */
export function certificateProblem(state: unknown, host: unknown, t: Translate): string | null {
  if (typeof state !== 'string' || !Object.hasOwn(PROBLEMS, state)) return null;
  const [key, fallback] = PROBLEMS[state as keyof typeof PROBLEMS];
  const words = t(key, fallback);
  return typeof host === 'string' && host !== '' ? `${words} (${host})` : words;
}
