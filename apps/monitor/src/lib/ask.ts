/**
 * The app's questions and messages, in place of the browser's own windows
 * (confirm, prompt and alert). Those stop the whole tab, carry the address of
 * the site where a title belongs, and a browser may stop showing them for
 * good. The dialog in the app shell shows these (components/ask-dialog.tsx).
 */
export interface Question {
  /** Above the text. Without it the question itself is the title and what follows it the text. */
  title?: string;
  text: string;
  /** What the button that goes ahead says. Without it there is only a message to close. */
  action?: string;
  /** Something is lost or stops: the button is red and Cancel is the one in focus. */
  danger?: boolean;
  /** Asks for a line of text too. A required one keeps the button off while it is empty. */
  field?: { label: string; value?: string; required?: boolean };
}

type Asker = (question: Question) => Promise<string | null>;

let asker: Asker | null = null;

/** The dialog registers itself here while it is mounted. */
export function setAsker(fn: Asker | null): void {
  asker = fn;
}

/**
 * The answer: what the field holds ('' without a field), or null when the
 * person changed their mind. Without a mounted dialog there is nobody to ask
 * and nothing happens either.
 */
export function ask(question: Question): Promise<string | null> {
  return asker ? asker(question) : Promise.resolve(null);
}

/** Whether to go ahead. */
export async function confirmed(question: Question & { action: string }): Promise<boolean> {
  return (await ask(question)) !== null;
}

/** Says something that needs no decision, an error for instance. */
export async function tell(text: string): Promise<void> {
  await ask({ text });
}

/** "Delete the page “A”? It cannot be undone." is a title and a text. A name in it may ask as well. */
export function titleAndText({ title, text }: Question): [title: string, text: string | null] {
  if (title !== undefined) return [title, text];
  const end = text.lastIndexOf('? ');
  return end < 0 ? [text, null] : [text.slice(0, end + 1), text.slice(end + 2)];
}
