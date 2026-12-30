import type { ReactNode } from 'react';
import { Children } from 'react';
import { cn } from './cn';

/**
 * The small facts about an item, on one line: "3 hours ago · edited · Questions". The separator belongs to the fact before
 * it, so a line that wraps never starts with it. A false or null child is left out.
 * Alone in a paragraph, that paragraph has `text-xs` too: else its lines stand as far apart as those of a normal text.
 */
export function MetaLine({ children, className }: { children: ReactNode; className?: string }) {
  const facts = Children.toArray(children);
  return (
    <span data-slot="meta-line" className={cn('text-xs wrap-anywhere text-muted', className)}>
      {facts.map((fact, index) => (
        <span key={index}>
          {fact}
          {index < facts.length - 1 && ' · '}
        </span>
      ))}
    </span>
  );
}
