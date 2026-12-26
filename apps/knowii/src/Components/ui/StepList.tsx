import type { ReactNode } from 'react';
import { useId } from 'react';
import { FaArrowUpRightFromSquare, FaChevronDown, FaChevronRight, FaLock } from 'react-icons/fa6';
import { cn } from './cn';
import { useToolkit } from './ToolkitContext';

export interface StepListItem {
  /**
   * Stable name of the step in the list
   */
  id: string;
  title: string;
  /**
   * What the step is and how long it takes: "Lesson, 10 min", or where it leads: "example.com, 10 min"
   */
  about?: string | undefined;
  /**
   * The page of the step. Without it, the step is closed for the person: text with a lock, and no link
   */
  href?: string | undefined;
  /**
   * The page is outside the application: the link opens a new tab and says so
   */
  external?: boolean | undefined;
  /**
   * A line under the title: for whom an optional step is
   */
  note?: string | undefined;
  /**
   * Why the person cannot open a closed step. Leave it out when the title says it. With a name in it, a `sentence`
   */
  closedNote?: ReactNode;
  /**
   * The page that says how to get a closed step. `of` is what it opens, for a screen reader: several steps can have a way in
   */
  wayIn?: { label: string; of: string; href: string } | undefined;
}

export interface StepListProps {
  /**
   * The steps to do, in their order. Each has its number, a closed one too: a lock stands in its place
   */
  items: readonly StepListItem[];
  /**
   * The steps that a person can leave out, folded under the others. They have no number
   */
  optionalItems?: readonly StepListItem[] | undefined;
  /**
   * The number of the first step, when the list continues another one
   */
  start?: number | undefined;
  /**
   * The id of the heading that names the list
   */
  'aria-labelledby': string;
  className?: string | undefined;
}

const linkFocus = 'rounded focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';

/**
 * A path of steps to open one after the other: what each one is, how long it takes, and whether the person can open it.
 *
 * Not a list of what is done (`Checklist`), not the parts of one form (`Stepper`), and not a navigation (`NavItem`).
 *
 * Accessibility: an ordered list, so a screen reader gives the place of each step. The title is the one link of a step, and
 * the whole row is its target. A closed step is text, never a disabled control: a lock and words say it. An open row ends
 * with a chevron, or with an arrow when it leaves the application. The numbers and these shapes are hidden from screen readers. The optional steps are in a native `<details>`.
 */
export function StepList({ items, optionalItems = [], start = 1, 'aria-labelledby': labelledBy, className }: StepListProps) {
  const optionalId = useId();
  return (
    <div className={cn('@container overflow-hidden rounded-xl border border-border bg-surface', className)}>
      {items.length > 0 && (
        <ol aria-labelledby={labelledBy} start={start} className="flex flex-col divide-y divide-border">
          {items.map((item, index) => (
            <StepRow key={item.id} item={item} number={start + index} />
          ))}
        </ol>
      )}
      {optionalItems.length > 0 && (
        <details className={cn('group', items.length > 0 && 'border-t border-border')}>
          <summary
            id={optionalId}
            className="flex min-h-11 cursor-pointer list-none items-center gap-3 px-4 py-2 text-sm font-bold text-muted select-none hover:text-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary [&::-webkit-details-marker]:hidden"
          >
            <span className="flex w-7 shrink-0 justify-center">
              <FaChevronDown
                aria-hidden="true"
                className="size-3 transition-transform group-open:rotate-180 motion-reduce:transition-none"
              />
            </span>
            Optional ({optionalItems.length})
          </summary>
          <ul aria-labelledby={optionalId} className="flex flex-col divide-y divide-border border-t border-border">
            {optionalItems.map((item) => (
              <StepRow key={item.id} item={item} number={null} />
            ))}
          </ul>
        </details>
      )}
    </div>
  );
}

function StepRow({ item, number }: { item: StepListItem; number: number | null }) {
  const { title, about, href, note, closedNote, wayIn } = item;
  const Link = useToolkit().linkComponent;
  const isClosed = href === undefined;

  return (
    <li className={cn('relative flex items-start gap-3 px-4 py-3', !isClosed && 'transition-colors hover:bg-overlay/5')}>
      <span
        aria-hidden="true"
        className={cn(
          'mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full text-sm font-bold',
          isClosed ? 'text-muted' : number !== null && 'border border-border-strong',
        )}
      >
        {isClosed ? <FaLock className="size-3.5" /> : number}
      </span>
      {/* A narrow list: the title, what it is, then the notes. A wide one has what it is at the end of the first line */}
      <div className="grid min-w-0 grow grid-cols-1 gap-x-4 gap-y-0.5 pt-0.5 @xl:grid-cols-[minmax(0,1fr)_auto] @xl:items-baseline">
        {/* The direction is on the text, not on the row: a title in Arabic stays beside its number */}
        <p className={cn('min-w-0 font-bold wrap-break-word', isClosed && 'text-muted')}>
          {isClosed ? <span dir="auto">{title}</span> : <StepLink item={item} href={href} />}
        </p>
        {about && <p className="min-w-0 text-sm wrap-anywhere text-muted @xl:max-w-64 @xl:text-end">{about}</p>}
        {(note || closedNote || wayIn) && (
          <div className="flex min-w-0 flex-col gap-0.5 text-sm text-muted @xl:col-start-1">
            {note && (
              <p className="wrap-break-word">
                <span dir="auto">{note}</span>
              </p>
            )}
            {(closedNote || wayIn) && (
              <p className="flex flex-wrap items-center gap-x-3">
                {closedNote && <span className="min-w-0 wrap-break-word">{closedNote}</span>}
                {wayIn && (
                  <Link href={wayIn.href} className={cn('touch-target text-secondary-text underline underline-offset-2', linkFocus)}>
                    {wayIn.label}
                    <span className="sr-only">
                      : <span dir="auto">{wayIn.of}</span>
                    </span>
                  </Link>
                )}
              </p>
            )}
          </div>
        )}
      </div>
      <span aria-hidden="true" className="mt-0.5 flex h-7 w-3 shrink-0 items-center justify-center text-muted">
        {!isClosed && (item.external ? <FaArrowUpRightFromSquare className="size-3" /> : <FaChevronRight className="size-3" />)}
      </span>
    </li>
  );
}

/**
 * The link of an open step. It covers the row, so the whole row is the target, and its name is the title
 */
function StepLink({ item, href }: { item: StepListItem; href: string }) {
  const Link = useToolkit().linkComponent;
  const className = cn("after:absolute after:inset-0 after:content-[''] hover:underline", linkFocus);
  if (!item.external) {
    return (
      <Link href={href} dir="auto" className={className}>
        {item.title}
      </Link>
    );
  }
  return (
    <a href={href} target="_blank" rel="noopener noreferrer" className={className}>
      <span dir="auto">{item.title}</span> <span className="sr-only">(opens in a new tab)</span>
    </a>
  );
}
