import * as React from 'react';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import { X } from 'lucide-react';
import { cn } from '@/lib/utils';
import { useLanguage } from '@/context/language-context';

export const Dialog = DialogPrimitive.Root;

export function DialogContent({
  className,
  children,
  showClose = true,
  sheet = true,
  holdsInput,
  ...props
}: React.ComponentProps<typeof DialogPrimitive.Content> & {
  showClose?: boolean;
  sheet?: boolean;
  /**
   * Something is typed or chosen in the window, so a click beside it does not
   * close it and throw that away. On a phone the strip above the panel is
   * beside it too. Escape, the cross and Cancel are deliberate and still do.
   * Required, so that every new window decides.
   */
  holdsInput: boolean;
}) {
  const { t } = useLanguage();
  return (
    <DialogPrimitive.Portal>
      <DialogPrimitive.Overlay className="fixed inset-0 z-50 bg-black/60 backdrop-blur-sm data-[state=closed]:animate-out data-[state=closed]:fade-out data-[state=open]:animate-in data-[state=open]:fade-in" />
      <DialogPrimitive.Content
        className={cn(
          // 2rem narrower than the screen. The hand-rolled overlays this
          // replaced kept 16 px on each side; w-full ran the rounded panel
          // into both edges of a phone.
          'bg-popover text-popover-foreground fixed top-1/2 left-1/2 z-50 w-[calc(100%-2rem)] max-w-lg -translate-x-1/2 -translate-y-1/2',
          // Never taller than the screen. A dialog without its own height
          // limit grew past a phone's 640 px and lost its title and its Save
          // button off both edges, with nothing to scroll.
          'flex max-h-[calc(100dvh-2rem)] flex-col overflow-hidden rounded-xl border border-border shadow-2xl',
          // Below sm a panel from the bottom edge: the full width for the
          // form and the actions where the thumb is.
          sheet &&
            'max-sm:inset-x-0 max-sm:top-auto max-sm:bottom-0 max-sm:w-full max-sm:max-w-none max-sm:translate-x-0 max-sm:translate-y-0 max-sm:max-h-[92dvh] max-sm:rounded-t-2xl max-sm:rounded-b-none max-sm:border-x-0 max-sm:border-b-0 max-sm:pb-[env(safe-area-inset-bottom)]',
          className
        )}
        onInteractOutside={holdsInput ? (e) => e.preventDefault() : undefined}
        {...props}
      >
        {/* The content scrolls, the panel does not: the close button stays
            on screen however far a long form is scrolled. Dialogs that keep
            their header and footer fixed and scroll only the body still do,
            as this box is a flex column too. */}
        <div className="flex min-h-0 flex-1 flex-col overflow-y-auto">{children}</div>
        {showClose && (
          <DialogPrimitive.Close className="text-muted-foreground hover:text-foreground absolute top-1.5 right-1.5 flex size-11 items-center justify-center rounded-sm transition-colors sm:top-3.5 sm:right-3.5 sm:size-auto">
            <X className="size-4" />
            {/* The icon alone tells a screen reader nothing - and Czech would
                not tell an English user much more. */}
            <span className="sr-only">{t('common.close', 'Zavřít')}</span>
          </DialogPrimitive.Close>
        )}
      </DialogPrimitive.Content>
    </DialogPrimitive.Portal>
  );
}

export function DialogHeader({ className, ...props }: React.ComponentProps<'div'>) {
  return <div className={cn('flex flex-col gap-1 px-5 pt-5 pb-3', className)} {...props} />;
}

export function DialogTitle({ className, ...props }: React.ComponentProps<typeof DialogPrimitive.Title>) {
  return <DialogPrimitive.Title className={cn('text-base font-semibold', className)} {...props} />;
}

export function DialogDescription({ className, ...props }: React.ComponentProps<typeof DialogPrimitive.Description>) {
  return <DialogPrimitive.Description className={cn('text-muted-foreground text-sm', className)} {...props} />;
}

export function DialogFooter({ className, ...props }: React.ComponentProps<'div'>) {
  // flex-wrap: the monitor editor's four actions are wider than a phone, and
  // a row that could not wrap pushed "Delete monitor" off the screen.
  // sticky: in a dialog that scrolls as a whole the actions stay in reach.
  return (
    <div
      className={cn(
        'bg-popover sticky bottom-0 flex flex-wrap justify-end gap-2 border-t border-border px-5 py-3',
        className
      )}
      {...props}
    />
  );
}
