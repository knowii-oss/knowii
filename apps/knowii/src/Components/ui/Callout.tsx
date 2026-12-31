import type { ReactNode } from 'react';
import { FaCircleInfo, FaTriangleExclamation } from 'react-icons/fa6';
import { cn } from './cn';

export type CalloutTone = 'neutral' | 'warning';

export interface CalloutProps {
  tone?: CalloutTone | undefined;
  /**
   * A short line in bold above the text
   */
  title?: ReactNode;
  children: ReactNode;
  /**
   * Lets a field name the note in aria-describedby
   */
  id?: string | undefined;
  className?: string | undefined;
}

const toneClasses: Record<CalloutTone, string> = {
  neutral: 'border-border bg-well',
  warning: 'border-warning bg-warning/10',
};

/**
 * A boxed note in a form or a card: what the person must know about a choice before they go on. `warning` is for a
 * choice that works and has a result that the person may not expect.
 *
 * Not the error of a field (`InputError`), not the status of a save (`SaveStatus`), and not a message that goes away
 * (a toast).
 *
 * Accessibility: plain text without a role. The icon is hidden from screen readers and the color says nothing by
 * itself: write the text so that it stands alone. When a choice makes the note come and go, put it in a
 * `role="status"` that stays in the page, and name its `id` in `aria-describedby` of the field.
 */
export function Callout({ tone = 'neutral', title, children, id, className }: CalloutProps) {
  const Icon = tone === 'warning' ? FaTriangleExclamation : FaCircleInfo;
  return (
    <div
      id={id}
      className={cn('flex items-start gap-2 rounded-lg border p-3 text-sm text-primary large-text:px-[12px]', toneClasses[tone], className)}
    >
      <Icon aria-hidden="true" className={cn('mt-0.5 size-4 shrink-0', tone === 'warning' ? 'text-warning' : 'text-muted')} />
      <div className="min-w-0 wrap-anywhere">
        {title && <p className="font-bold">{title}</p>}
        {children}
      </div>
    </div>
  );
}
