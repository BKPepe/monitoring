import * as React from 'react';
import { Check } from 'lucide-react';
import { useLanguage } from '@/context/language-context';
import { updateStatusLabel, type ReadySentence } from '@/lib/incident-updates';
import { cn } from '@/lib/utils';

/** What stands in the field, and the ready sentence it began as. */
export interface IncidentWords {
  sentence: string | null;
  text: string;
}

export const NO_WORDS: IncidentWords = { sentence: null, text: '' };

/**
 * What an administrator tells the visitors about an incident: a ready sentence
 * with one click, or words of their own.
 *
 * The field says who will read it before it goes out. A note used to be called
 * "a note for the timeline", and stood on the public page.
 *
 * Which sentence it was goes to the server with the text. The server keeps one
 * nobody rewrote in both languages of the page (bk_incident_words).
 */
export function IncidentMessage({
  sentences,
  value,
  onChange,
  onStatusPage,
  takesOver,
}: {
  /** Those that fit here: none that says the service runs while it does not. */
  sentences: readonly ReadySentence[];
  value: IncidentWords;
  onChange: (words: IncidentWords) => void;
  /** The visitors of the status page will read it. */
  onStatusPage: boolean;
  /** Nobody has taken the incident over, so whoever writes does. */
  takesOver: boolean;
}) {
  const { t, lang } = useLanguage();
  const id = React.useId();
  // Own words that a ready sentence replaced come back when it is let go.
  const own = React.useRef('');
  const chosen = sentences.find((s) => s.key === value.sentence);
  const untouched = chosen !== undefined && [chosen.cs, chosen.en].includes(value.text.trim());

  const choose = (s: ReadySentence) => {
    if (s.key === value.sentence) {
      onChange({ sentence: null, text: untouched ? own.current : value.text });
      return;
    }
    if (!untouched) own.current = value.text;
    onChange({ sentence: s.key, text: s[lang] });
  };

  const other = untouched ? chosen[lang === 'en' ? 'cs' : 'en'] : '';
  const readBy = !onStatusPage
    ? t(
        'incidents.say_hidden',
        'Tahle služba na stavové stránce není. Zprávu uvidí jen přihlášení, kteří ji mají přiřazenou.'
      )
    : untouched
      ? t('incidents.say_both', { other }, `Uvidí to každý na stavové stránce, v angličtině jako „${other}“`)
      : t(
          'incidents.say_own',
          'Uvidí to každý na stavové stránce přesně tak, jak to napíšete, i v její anglické verzi.'
        );

  return (
    <fieldset className="min-w-0 space-y-2">
      <legend className="micro-label mb-1">
        {onStatusPage
          ? t('incidents.say_title', 'Zpráva pro návštěvníky')
          : t('incidents.say_title_hidden', 'Zpráva k incidentu')}
      </legend>
      {sentences.length > 0 && (
        <div role="group" aria-label={t('incidents.say_ready', 'Hotové věty')} className="grid gap-1.5">
          {sentences.map((s) => (
            <button
              key={s.key}
              type="button"
              aria-pressed={s.key === value.sentence}
              onClick={() => choose(s)}
              // Not the red of a chosen chip: on the card of an outage it
              // reads as an error, and one of the sentences says it is over.
              className={cn(
                'focus-visible:ring-ring flex min-h-11 items-center gap-3 rounded-md border px-3 py-1.5 text-left text-sm transition-colors focus-visible:ring-2 focus-visible:outline-none sm:min-h-9',
                s.key === value.sentence
                  ? 'border-foreground/50 bg-raised'
                  : 'border-border hover:border-border-strong hover:bg-raised'
              )}
            >
              <span className="grid min-w-0 flex-1 sm:grid-cols-[7rem_1fr] sm:items-baseline sm:gap-3">
                <span className="text-muted-foreground text-xs">{updateStatusLabel(s.status, t)}</span>
                <span>{s[lang]}</span>
              </span>
              <Check aria-hidden="true" className={cn('size-4 shrink-0', s.key !== value.sentence && 'invisible')} />
            </button>
          ))}
        </div>
      )}
      <textarea
        value={value.text}
        // Emptied, it is no ready sentence any more.
        onChange={(e) =>
          onChange({ sentence: e.target.value.trim() === '' ? null : value.sentence, text: e.target.value })
        }
        aria-label={t('incidents.say_text', 'Text zprávy')}
        aria-describedby={`${id}-hint`}
        placeholder={
          sentences.length > 0
            ? t('incidents.say_placeholder', 'Vyberte větu, nebo napište vlastní.')
            : t('incidents.say_placeholder_own', 'Napište, co se děje.')
        }
        rows={2}
        className="bg-secondary/60 border-input hover:border-border-strong focus-visible:border-ring field-sizing-content min-h-16 w-full rounded-md border px-3 py-2 text-sm max-sm:text-base"
      />
      <p id={`${id}-hint`} className="text-muted-foreground max-w-[75ch] text-xs">
        {readBy} {takesOver && t('incidents.say_takes_over', 'Incident tím zároveň převezmete.')}
      </p>
    </fieldset>
  );
}
