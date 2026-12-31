import type { MouseEvent, ReactNode } from 'react';
import { useId } from 'react';
import { FaArrowUpRightFromSquare, FaCheck, FaChevronDown, FaChevronRight, FaCircleCheck, FaLock } from 'react-icons/fa6';
import { Badge } from './Badge';
import { cn } from './cn';
import { currentItemClasses } from './current-item';
import { useToolkit } from './ToolkitContext';

export interface StepListItem {
  /**
   * Stable name of the step in the list. Its row has the id `step-<id>`, so an address can lead to it
   */
  id: string;
  title: string;
  /**
   * The number of the step, when the list does not count it by its place. Null: the step has none now, as an event that is
   * cancelled
   */
  number?: number | null | undefined;
  /**
   * What the step is and how long it takes: "Lesson, 10 min", or where it leads: "example.com, 10 min"
   */
  about?: string | undefined;
  /**
   * One fact about the step in a few words, after what it is: "Free preview". Text with a border, never cut
   */
  label?: string | undefined;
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
   * The same for a screen reader only, after the title: the row shows no words for it, because the row before has them
   */
  closedAside?: string | undefined;
  /**
   * The page that says how to get a closed step. `of` is what it opens, for a screen reader: several steps can have a way in
   */
  wayIn?: { label: string; of: string; href: string } | undefined;
  /**
   * The person did the step: a check stands in the place of the number
   */
  done?: boolean | undefined;
  /**
   * The step to do now: a mark on the row, and the word "Next"
   */
  isNext?: boolean | undefined;
  /**
   * The step came after the person started: the word "New"
   */
  isNew?: boolean | undefined;
  /**
   * Another word than "New": "1 new lesson"
   */
  newLabel?: string | undefined;
  /**
   * The person marks the step as done, or takes it back: the number is a button. Without it, the number is only a number
   */
  onMark?: ((done: boolean) => void) | undefined;
  /**
   * The person opened a page outside the application: this page stays, and can say what to do after it
   */
  onOpen?: (() => void) | undefined;
  /**
   * One quiet line for the person, spoken when it comes
   */
  hint?: string | undefined;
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
  /**
   * The list is in another box, which has the border
   */
  flush?: boolean | undefined;
}

const linkFocus = 'rounded focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';

/**
 * A path of steps to open one after the other: what each one is, how long it takes, whether the person can open it, and,
 * with `onMark`, what they did.
 *
 * Not a list of what is done (`Checklist`), not the parts of one form (`Stepper`), and not a navigation (`NavItem`).
 *
 * Accessibility: an ordered list, so a screen reader gives the place of each step. The title is the one link of a step, and
 * the whole row is its target. With `onMark`, the number is a button of 44 px with its own name ("Mark as done: ..." or
 * "Undo: ..."), and the target of the link starts 8 px after it. A press keeps the focus on the button. A closed step is
 * text, never a disabled control: a lock and words say it. An open row ends with a chevron, or with an arrow when it leaves
 * the application. The numbers and these shapes are hidden from screen readers: words say "done". The optional steps are in
 * a native `<details>`.
 */
export function StepList({ items, optionalItems = [], start = 1, 'aria-labelledby': labelledBy, className, flush = false }: StepListProps) {
  const optionalId = useId();
  // One row with a button moves the text of every row, so all the titles start on one line
  const hasMarks = [...items, ...optionalItems].some((item) => item.onMark !== undefined);
  return (
    <div className={cn('@container', !flush && 'overflow-hidden rounded-xl border border-border bg-surface', className)}>
      {items.length > 0 && (
        <ol aria-labelledby={labelledBy} start={start} className="flex flex-col divide-y divide-border">
          {items.map((item, index) => (
            <StepRow
              key={item.id}
              item={item}
              number={item.number === undefined ? start + index : item.number}
              place={item.number ?? undefined}
              hasMarks={hasMarks}
            />
          ))}
        </ol>
      )}
      {optionalItems.length > 0 && (
        <details className={cn('group', items.length > 0 && 'border-t border-border')}>
          <summary
            id={optionalId}
            className={cn(
              'flex min-h-11 cursor-pointer list-none items-center gap-3 px-4 py-2 text-sm font-bold text-muted select-none hover:text-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary [&::-webkit-details-marker]:hidden',
              hasMarks && 'gap-4',
            )}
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
              <StepRow key={item.id} item={item} number={null} hasMarks={hasMarks} />
            ))}
          </ul>
        </details>
      )}
    </div>
  );
}

function StepRow({
  item,
  number,
  place,
  hasMarks,
}: {
  item: StepListItem;
  number: number | null;
  place?: number | undefined;
  hasMarks: boolean;
}) {
  const {
    title,
    about,
    label,
    href,
    note,
    closedNote,
    closedAside,
    wayIn,
    done = false,
    isNext = false,
    isNew = false,
    newLabel,
    onMark,
    hint,
  } = item;
  const Link = useToolkit().linkComponent;
  const isClosed = href === undefined;
  const word =
    isNext && !newLabel ? (
      <Badge variant="accent">Next</Badge>
    ) : (isNew || newLabel) && !done ? (
      <Badge variant="accent">{newLabel ?? 'New'}</Badge>
    ) : null;

  return (
    <li
      value={place}
      id={`step-${item.id}`}
      aria-current={isNext ? 'step' : undefined}
      className={cn(
        'relative flex scroll-mt-24 items-start gap-3 px-4 py-3 large-text:px-2',
        // The circle keeps its place: only the target of the link moves away from it
        hasMarks && 'gap-4',
        isNext && ['bg-overlay/5', currentItemClasses],
        !isClosed && 'transition-colors hover:bg-overlay/5',
      )}
    >
      {onMark ? (
        <MarkButton title={title} done={done} onMark={onMark}>
          <Circle item={item} number={number} />
        </MarkButton>
      ) : (
        <span aria-hidden="true" className="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full text-sm font-bold">
          <Circle item={item} number={number} />
        </span>
      )}
      {/* A narrow list: the title, what it is, then the notes. A wide one has what it is at the end of the first line */}
      <div className="grid min-w-0 grow grid-cols-1 gap-x-4 gap-y-0.5 pt-0.5 @xl:grid-cols-[minmax(0,1fr)_auto] @xl:items-baseline">
        {/* The direction is on the text, not on the row: a title in Arabic stays beside its number */}
        <p className={cn('min-w-0 wrap-break-word', !done && 'font-bold', (isClosed || done) && 'text-muted')}>
          {isClosed ? <span dir="auto">{title}</span> : <StepLink item={item} href={href} />}
          {isClosed && closedAside && <span className="sr-only"> ({closedAside})</span>}
          {done && <span className="sr-only"> (done)</span>}
          {word && <span className="-my-1 ml-2 hidden @xl:inline-block">{word}</span>}
        </p>
        {/* In a narrow list, the word is before the type: after the title, it would wrap alone */}
        {(about || label || word) && (
          <p
            className={cn(
              'min-w-0 text-sm wrap-anywhere text-muted @xl:text-end',
              label ? '@xl:max-w-80' : '@xl:max-w-64',
              !about && !label && '@xl:hidden',
            )}
          >
            {word && <span className="mr-2 inline-block @xl:hidden">{word}</span>}
            {/* The space is after the words: a label on a line of its own starts where they start */}
            <span className={cn(label && about && 'mr-2')}>{about}</span>
            {label && (
              <>
                {about && <span className="sr-only">, </span>}
                <span className="inline-block">
                  <Badge>{label}</Badge>
                </span>
              </>
            )}
          </p>
        )}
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
        {/* There before its words: a screen reader speaks only what comes into a region that it knows */}
        {onMark && (
          <p role="status" className="min-w-0 text-sm text-muted empty:hidden @xl:col-span-2">
            {hint}
          </p>
        )}
      </div>
      <span
        aria-hidden="true"
        className={cn('mt-0.5 flex h-7 w-3 shrink-0 items-center justify-center text-muted', !item.external && 'large-text:hidden')}
      >
        {!isClosed && (item.external ? <FaArrowUpRightFromSquare className="size-3" /> : <FaChevronRight className="size-3" />)}
      </span>
    </li>
  );
}

/**
 * What stands before the title: a check when the step is done, a lock when it is closed, else its number
 */
function Circle({ item, number }: { item: StepListItem; number: number | null }) {
  if (item.done) {
    return <FaCircleCheck className="size-7 text-success" />;
  }
  if (item.href === undefined) {
    return <FaLock className="size-3.5 text-muted" />;
  }
  if (!item.onMark) {
    return (
      <span className={cn('flex size-7 items-center justify-center rounded-full', number !== null && 'border border-border-strong')}>
        {number ?? <NoNumber />}
      </span>
    );
  }
  return (
    <span className="flex size-7 items-center justify-center rounded-full border-2 border-border-strong text-sm font-bold transition-colors group-hover/mark:border-success group-hover/mark:text-success group-focus-visible/mark:border-success group-focus-visible/mark:text-success motion-reduce:transition-none">
      <span className="group-hover/mark:hidden group-focus-visible/mark:hidden">{number}</span>
      <FaCheck className="hidden size-3.5 group-hover/mark:block group-focus-visible/mark:block" />
    </span>
  );
}

const NoNumber = () => <span className="h-0.5 w-2 rounded-full bg-border-strong" />;

function MarkButton({
  title,
  done,
  onMark,
  children,
}: {
  title: string;
  done: boolean;
  onMark: (done: boolean) => void;
  children: ReactNode;
}) {
  const words = done ? 'Undo' : 'Mark as done';
  const press = (event: MouseEvent) => {
    // The second click of a double click is not an undo
    if (event.detail <= 1) {
      onMark(!done);
    }
  };
  return (
    <button
      type="button"
      title={words}
      onClick={press}
      className="group/mark relative z-1 -m-2 -mt-1.5 flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-full focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary"
    >
      <span aria-hidden="true">{children}</span>
      <span className="sr-only">
        {words}: <span dir="auto">{title}</span>
      </span>
    </button>
  );
}

/**
 * The link of an open step. It covers the row, so the whole row is the target, and its name is the title. A row with a
 * button starts the target 8 px after the button
 */
function StepLink({ item, href }: { item: StepListItem; href: string }) {
  const Link = useToolkit().linkComponent;
  const className = cn(
    "after:absolute after:inset-y-0 after:right-0 after:content-[''] hover:underline",
    item.onMark ? 'after:left-15' : 'after:left-0',
    linkFocus,
  );
  if (!item.external) {
    return (
      <Link href={href} dir="auto" className={className}>
        {item.title}
      </Link>
    );
  }
  return (
    <a href={href} target="_blank" rel="noopener noreferrer" className={className} onClick={item.onOpen}>
      <span dir="auto">{item.title}</span> <span className="sr-only">(opens in a new tab)</span>
    </a>
  );
}
