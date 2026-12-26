import { dicts, type Lang } from '../i18n';

/** The questions of /docs/ for search engines, from the list the page renders. */
export function faqJsonLd(lang: Lang): Record<string, unknown> {
  return {
    '@type': 'FAQPage',
    inLanguage: lang,
    mainEntity: dicts[lang].docs.faq.map(({ q, a }) => ({
      '@type': 'Question',
      name: q,
      acceptedAnswer: { '@type': 'Answer', text: a },
    })),
  };
}
