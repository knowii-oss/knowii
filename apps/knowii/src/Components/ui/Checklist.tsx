import type { ReactNode } from 'react';
import { FaCircleCheck, FaRegCircle } from 'react-icons/fa6';
import { cn } from './cn';
import { useToolkit } from './ToolkitContext';

export interface ChecklistItem {
  /**
   * Stable name of the step in the list
   */
  id: string;
  label: string;
  done: boolean;
  /**
   * A line under the step: how to do it, or why
   */
  help?: ReactNode;
  /**
   * The page where the person does the step. Without it, the step is plain text
   */
  href?: string | undefined;
}

export interface ChecklistProps {
  items: readonly ChecklistItem[];
  className?: string | undefined;
}

/**
 * An ordered list of steps that are done or to do. The person does not tick a step here: the page knows what is done.
 *
 * Not the progress of a form with several parts (`Stepper`) and not a choice (`Checkbox`).
 *
 * Accessibility: each step starts with "Done:" or "To do:" for screen readers. The icon is hidden from them, and it has
 * two shapes, so the state is never a color alone. A done step keeps its link.
 */
export function Checklist({ items, className }: ChecklistProps) {
  const { linkComponent: Link } = useToolkit();
  return (
    <ol className={cn('flex flex-col gap-3', className)}>
      {items.map(({ id, label, done, help, href }) => {
        const Icon = done ? FaCircleCheck : FaRegCircle;
        return (
          <li key={id} className="flex flex-col">
            <div className="flex items-center gap-3">
              <Icon
                aria-hidden="true"
                className={cn('size-5 shrink-0 forced-colors:text-[CanvasText]', done ? 'text-success' : 'text-muted')}
              />
              <div className="min-w-0 wrap-anywhere">
                <span className="sr-only">{done ? 'Done: ' : 'To do: '}</span>
                {href ? (
                  <Link
                    href={href}
                    className="touch-target rounded font-bold text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                  >
                    {label}
                  </Link>
                ) : (
                  <span className="font-bold">{label}</span>
                )}
              </div>
            </div>
            {help && <p className="ml-8 text-sm wrap-anywhere text-muted">{help}</p>}
          </li>
        );
      })}
    </ol>
  );
}
