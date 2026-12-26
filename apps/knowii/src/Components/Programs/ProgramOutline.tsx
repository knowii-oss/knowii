import { useEffect, useLayoutEffect, useRef } from 'react';
import { Link } from '@inertiajs/react';
import type { Community, Program, ProgramStep } from '@knowii/common';
import { PROGRAM_URL } from '@knowii/common';
import { FaChevronDown } from 'react-icons/fa6';
import type { StepOutlineItem } from '@/Components/ui';
import { cn, StepOutline } from '@/Components/ui';
import { pathOf, stepHref, stepPlace } from './program-steps';
import { PROGRAM_WORDS, timeText } from './program-words';
import { ProgramProgressBar } from './ProgramProgressBar';

export interface ProgramOutlineProps {
  community: Pick<Community, 'slug'>;
  /**
   * The program that the person follows, with its path
   */
  program: Program;
  /**
   * The step whose page this is
   */
  step: ProgramStep;
  /**
   * column: beside the page. disclosure: one bar under the title of the page, closed at first. A long list scrolls by itself in
   * both
   */
  layout: 'column' | 'disclosure';
}

/**
 * A fold that opens at the end of the list comes into view, as much of it as the list can show. Only the list scrolls. The fold of
 * the current step is open from the start, and the list shows that step already
 */
function showFold({ currentTarget: list, target: fold }: Event) {
  if (!(list instanceof HTMLElement && fold instanceof HTMLDetailsElement) || !fold.open || fold.querySelector('[aria-current]')) {
    return;
  }
  const [box, row] = [list.getBoundingClientRect(), fold.getBoundingClientRect()];
  list.scrollTop += Math.max(0, Math.min(row.bottom - box.bottom, row.top - box.top));
}

/**
 * The program beside the page of a step (#1866, design 6.3): where the person is, what they did, and a way to every other step.
 * Nothing here marks a step
 */
export function ProgramOutline({ community, program, step, layout }: ProgramOutlineProps) {
  const list = useRef<HTMLDivElement>(null);
  // A long list opens with the current step in its middle. Only the list scrolls, not the page
  const showCurrent = () => {
    const box = list.current?.getBoundingClientRect();
    const row = list.current?.querySelector('[aria-current="page"]')?.getBoundingClientRect();
    if (list.current && box && row) {
      list.current.scrollTop += row.top - box.top - (box.height - row.height) / 2;
    }
  };
  useLayoutEffect(() => {
    if (layout === 'column') {
      showCurrent();
    }
  }, [layout, step.cuid]);
  // The event of a fold does not go up: the list hears it on its way down
  useEffect(() => {
    const box = list.current;
    box?.addEventListener('toggle', showFold, true);
    return () => box?.removeEventListener('toggle', showFold, true);
  }, [layout]);

  const steps = pathOf(program);
  const itemsOf = (required: boolean) =>
    steps.filter((other) => other.required === required).map((other) => outlineItem(community, program, other));
  const rows = <StepOutline items={itemsOf(true)} optionalItems={itemsOf(false)} currentId={step.cuid} flush={layout === 'disclosure'} />;
  const place = stepPlace(program, step);
  const progress = <ProgramProgressBar done={program.progress?.done ?? 0} total={program.counts.steps} />;
  const title = (className: string) => (
    <Link
      href={route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug })}
      className={cn(
        'touch-target max-w-full self-start rounded text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary',
        className,
      )}
    >
      <span dir="auto" className="min-w-0 wrap-break-word">
        {program.title}
      </span>
    </Link>
  );
  const emoji = program.emoji !== '' && (
    <span aria-hidden="true" className="text-2xl leading-none">
      {program.emoji}
    </span>
  );

  return layout === 'column' ? (
    <nav aria-label={PROGRAM_WORDS.outline} className="sticky top-4 flex max-h-[calc(100dvh-2rem)] w-80 shrink-0 flex-col gap-3">
      <div className="flex items-start gap-3">
        {emoji}
        <div className="flex min-w-0 flex-col">
          <p className="leading-snug font-bold">{place}</p>
          {title('text-sm')}
        </div>
      </div>
      {progress}
      <div ref={list} className="min-h-0 overflow-y-auto">
        {rows}
      </div>
    </nav>
  ) : (
    <nav aria-label={PROGRAM_WORDS.outline} className="@container">
      <details
        className="group overflow-hidden rounded-xl border border-border bg-surface"
        onToggle={(event) => {
          // React gives the event of the fold in the list here too
          if (event.target === event.currentTarget && event.currentTarget.open) {
            showCurrent();
          }
        }}
      >
        <summary className="flex min-h-14 cursor-pointer list-none items-center gap-3 rounded-xl px-4 py-2 select-none hover:bg-overlay/5 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary [&::-webkit-details-marker]:hidden">
          {emoji}
          {/* The title is a link in the open bar, so it does not stay here too */}
          <span className="flex min-w-0 grow flex-col @md:flex-row @md:items-baseline @md:gap-2">
            <span className="shrink-0 leading-snug font-bold">
              {place}
              <span className="sr-only group-open:hidden @md:not-sr-only">:</span>
            </span>{' '}
            <span dir="auto" className="truncate text-sm text-muted group-open:hidden @md:text-base">
              {program.title}
            </span>
          </span>
          <FaChevronDown
            aria-hidden="true"
            className="size-3 shrink-0 text-muted transition-transform group-open:rotate-180 motion-reduce:transition-none"
          />
        </summary>
        <div className="flex flex-col gap-2 px-4 pb-4">
          {title('')}
          {progress}
        </div>
        <div ref={list} className="max-h-[60dvh] overflow-y-auto border-t border-border">
          {rows}
        </div>
      </details>
    </nav>
  );
}

function outlineItem(community: ProgramOutlineProps['community'], program: Program, step: ProgramStep): StepOutlineItem {
  const href = stepHref(community, step, program);
  return {
    id: step.cuid,
    // A closed step without words of the managers has its type only
    title: step.title ?? PROGRAM_WORDS.closedStep(step.type),
    about: step.minutes === null ? undefined : timeText(step.minutes),
    href,
    external: step.type === 'link',
    closedNote: href === undefined && step.title !== null ? PROGRAM_WORDS.closedNote : undefined,
    done: step.done,
  };
}
