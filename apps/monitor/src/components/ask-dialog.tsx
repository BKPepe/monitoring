import * as React from 'react';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { useLanguage } from '@/context/language-context';
import { setAsker, titleAndText, type Question } from '@/lib/ask';

interface Asked {
  number: number;
  question: Question;
  /** Where the focus was, and where it goes back. */
  from: Element | null;
  answer: (value: string | null) => void;
}

/** Shows the questions of lib/ask.ts, one after another. */
export function AskDialog() {
  const [asked, setAsked] = React.useState<Asked | null>(null);

  React.useEffect(() => {
    const line: Asked[] = [];
    let number = 0;
    setAsker(
      (question) =>
        new Promise((resolve) => {
          const entry: Asked = {
            number: ++number,
            question,
            from: document.activeElement,
            answer: (value) => {
              if (line[0] !== entry) return;
              line.shift();
              setAsked(line[0] ?? null);
              resolve(value);
            },
          };
          line.push(entry);
          setAsked(line[0]);
        })
    );
    return () => {
      setAsker(null);
      while (line.length > 0) line[0].answer(null);
    };
  }, []);

  return (
    <Dialog open={asked !== null} onOpenChange={(open) => !open && asked?.answer(null)}>
      {asked && <AskedQuestion key={asked.number} {...asked} />}
    </Dialog>
  );
}

function AskedQuestion({ question, from, answer }: Asked) {
  const { t } = useLanguage();
  const { action, danger = false, field } = question;
  const [title, text] = titleAndText(question);
  const [value, setValue] = React.useState(field?.value ?? '');
  const id = React.useId();
  const goAhead = React.useRef<HTMLButtonElement>(null);
  return (
    <DialogContent
      role="alertdialog"
      holdsInput={field !== undefined}
      className="max-w-md"
      showClose={false}
      {...(text === null ? { 'aria-describedby': undefined } : {})}
      // As in the browser's own window Enter goes ahead, except where something is lost. Not by
      // autoFocus: a form open under the question would take the focus back before this one has it.
      onOpenAutoFocus={(e) => {
        if (danger || field || !goAhead.current) return;
        e.preventDefault();
        goAhead.current.focus();
      }}
      onCloseAutoFocus={(e) => {
        e.preventDefault();
        if (from instanceof HTMLElement) from.focus();
      }}
    >
      <form
        onSubmit={(e) => {
          e.preventDefault();
          answer(value);
        }}
      >
        <DialogHeader>
          <DialogTitle className="break-words">{title}</DialogTitle>
          {text !== null && <DialogDescription className="break-words">{text}</DialogDescription>}
        </DialogHeader>
        {field && (
          <div className="space-y-1 px-5 pb-4">
            <label htmlFor={id} className="text-muted-foreground block text-xs font-medium">
              {field.label}
            </label>
            <Input id={id} value={value} onChange={(e) => setValue(e.target.value)} />
          </div>
        )}
        <DialogFooter>
          <Button
            type="button"
            variant={action === undefined ? 'primary' : 'outline'}
            size="sm"
            onClick={() => answer(null)}
          >
            {action === undefined ? t('common.close', 'Zavřít') : t('common.cancel', 'Zrušit')}
          </Button>
          {action !== undefined && (
            <Button
              type="submit"
              variant={danger ? 'destructive' : 'primary'}
              size="sm"
              className="font-semibold"
              ref={goAhead}
              disabled={field?.required === true && value.trim() === ''}
            >
              {action}
            </Button>
          )}
        </DialogFooter>
      </form>
    </DialogContent>
  );
}
