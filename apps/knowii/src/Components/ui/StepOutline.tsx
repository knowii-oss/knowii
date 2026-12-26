import { useId } from 'react';
import { FaArrowUpRightFromSquare, FaChevronDown, FaCircleCheck, FaLock } from 'react-icons/fa6';
import { cn } from './cn';
import type { StepListItem } from './StepList';
import { useToolkit } from './ToolkitContext';

/**
 * A step as `StepList` knows it, on one or two short lines. `about` is the time only: "10 min"
 */
export type StepOutlineItem = Pick<StepListItem, 'id' | 'title' | 'about' | 'href' | 'external' | 'closedNote' | 'done' | 'number'> & {
  /**
   * The pages inside the open step, as the lessons of a course (#1865)
   */
  parts?: readonly { id: string; title: string; href: string; done: boolean; isCurrent: boolean }[] | undefined;
};

export interface StepOutlineProps {
  /**
   * The steps to do, in their order. Each has its number, a closed one too: a lock stands in its place
   */
  items: readonly StepOutlineItem[];
  /**
   * The steps that a person can leave out, folded under the others. The fold is open when the person is on one of them
   */
  optionalItems?: readonly StepOutlineItem[] | undefined;
  /**
   * The step whose page this is
   */
  currentId: string;
  /**
   * The outline is the content of another box, which has the border
   */
  flush?: boolean | undefined;
  className?: string | undefined;
}

/**
 * Where a person is in a path, beside or above the page of one of its steps: short rows, with the open step marked. A press on a
 * row goes to that step.
 *
 * Not the path on its own page, with what each step is and its marks (`StepList`), and not the parts of one form (`Stepper`).
 *
 * Accessibility: an ordered list of links. The open step has `aria-current="page"`. The whole row is the target, 44 px high. A
 * closed step is text, never a disabled control. The numbers and the shapes are hidden from screen readers: words say "done".
 * Put it in a `<nav>` with a name.
 */
export function StepOutline({ items, optionalItems = [], currentId, flush = false, className }: StepOutlineProps) {
  const optionalId = useId();
  return (
    <div className={cn('overflow-hidden bg-surface', !flush && 'rounded-lg border border-border', className)}>
      <ol className="flex flex-col divide-y divide-border">
        {items.map((item, index) => (
          <OutlineRow
            key={item.id}
            item={item}
            number={item.number === undefined ? index + 1 : item.number}
            isCurrent={item.id === currentId}
          />
        ))}
      </ol>
      {optionalItems.length > 0 && (
        <details open={optionalItems.some((item) => item.id === currentId)} className="group/optional border-t border-border">
          <summary
            id={optionalId}
            className="flex min-h-11 cursor-pointer list-none items-center gap-3 pr-4 pl-3 text-sm font-bold text-muted select-none hover:text-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary [&::-webkit-details-marker]:hidden"
          >
            <span className="flex w-7 shrink-0 justify-center">
              <FaChevronDown
                aria-hidden="true"
                className="size-3 transition-transform group-open/optional:rotate-180 motion-reduce:transition-none"
              />
            </span>
            Optional ({optionalItems.length})
          </summary>
          <ul aria-labelledby={optionalId} className="flex flex-col divide-y divide-border border-t border-border">
            {optionalItems.map((item) => (
              <OutlineRow key={item.id} item={item} number={null} isCurrent={item.id === currentId} />
            ))}
          </ul>
        </details>
      )}
    </div>
  );
}

function OutlineRow({ item, number, isCurrent }: { item: StepOutlineItem; number: number | null; isCurrent: boolean }) {
  const { title, about, href, external = false, closedNote, done = false, parts } = item;
  const Link = useToolkit().linkComponent;
  const linkClasses = cn(
    "rounded after:absolute after:inset-0 after:content-[''] hover:underline focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-primary",
    isCurrent ? 'font-bold' : done && 'text-muted',
  );
  const words = (
    <>
      <span dir="auto">{title}</span> {done && <span className="sr-only">(done)</span>}
    </>
  );
  const row = (
    <div
      className={cn(
        'relative flex min-h-11 items-start gap-3 py-3 pr-4 pl-3 text-sm leading-5',
        isCurrent &&
          "bg-overlay/10 before:absolute before:inset-y-0 before:left-0 before:border-l-4 before:border-secondary-text before:content-['']",
        href !== undefined && !isCurrent && 'transition-colors hover:bg-overlay/5',
      )}
    >
      <span aria-hidden="true" className="flex h-5 w-7 shrink-0 items-center justify-center text-muted">
        {done ? (
          <FaCircleCheck className="size-5 text-success" />
        ) : href === undefined ? (
          <FaLock className="size-3.5" />
        ) : (
          <span className={cn(isCurrent && 'font-bold text-primary')}>{item.number === null ? '–' : (number ?? '+')}</span>
        )}
      </span>
      <span className="flex min-w-0 grow flex-col wrap-break-word">
        {href === undefined ? (
          <span className="text-muted">{words}</span>
        ) : external ? (
          <a href={href} target="_blank" rel="noopener noreferrer" className={linkClasses}>
            {words} <span className="sr-only">(opens in a new tab)</span>
          </a>
        ) : (
          <Link href={href} aria-current={isCurrent && !parts ? 'page' : undefined} className={linkClasses}>
            {words}
          </Link>
        )}
        {closedNote && <span className="text-xs text-muted">{closedNote}</span>}
      </span>
      {(about || external) && (
        <span className="flex h-5 shrink-0 items-center gap-2 text-xs text-muted">
          {external && <FaArrowUpRightFromSquare aria-hidden="true" className="size-3" />}
          {about}
        </span>
      )}
    </div>
  );
  return (
    <li value={typeof item.number === 'number' ? item.number : undefined}>
      {row}
      {parts && (
        <ol className="border-t border-border bg-overlay/3 py-1">
          {parts.map((part) => (
            <li key={part.id} className="relative flex min-h-11 items-center gap-3 py-2 pr-4 pl-10 text-sm leading-5 hover:bg-overlay/5">
              <span aria-hidden="true" className="flex w-5 shrink-0 items-center justify-center text-muted">
                {part.done ? (
                  <FaCircleCheck className="size-4 text-success" />
                ) : (
                  <span className="size-1.5 rounded-full bg-border-strong" />
                )}
              </span>
              <Link
                href={part.href}
                aria-current={part.isCurrent ? 'page' : undefined}
                className={cn(
                  "min-w-0 rounded wrap-break-word after:absolute after:inset-0 after:content-[''] hover:underline focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-primary",
                  part.isCurrent ? 'font-bold' : part.done && 'text-muted',
                )}
              >
                <span dir="auto">{part.title}</span> {part.done && <span className="sr-only">(done)</span>}
              </Link>
            </li>
          ))}
        </ol>
      )}
    </li>
  );
}
