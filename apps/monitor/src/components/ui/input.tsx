import * as React from 'react';
import { cn } from '@/lib/utils';

export function Input({ className, type = 'text', ...props }: React.ComponentProps<'input'>) {
  return (
    <input
      type={type}
      className={cn(
        // 44 px and 16 px text on a phone, as additions below sm: a field
        // that sets its own height or text size keeps it from sm up. iOS
        // zooms the page into any field whose text is under 16 px.
        'bg-secondary/60 h-9 w-full rounded-md border border-input px-3 text-sm max-sm:h-11 max-sm:text-base',
        'placeholder:text-muted-foreground transition-colors',
        'hover:border-border-strong focus-visible:border-ring',
        'disabled:cursor-not-allowed disabled:opacity-50',
        className
      )}
      {...props}
    />
  );
}
