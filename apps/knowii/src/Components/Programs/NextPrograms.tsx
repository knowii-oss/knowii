import { useId } from 'react';
import { Link } from '@inertiajs/react';
import type { Community, NextProgram } from '@knowii/common';
import { PROGRAM_URL } from '@knowii/common';
import { FaArrowRight, FaCircleCheck, FaLock } from 'react-icons/fa6';
import { Badge, cn, Collapsible } from '@/Components/ui';
import { PROGRAM_STATE_BADGES } from './program-state-badges';
import { PROGRAM_WORDS } from './program-words';

export interface NextProgramsProps {
  community: Pick<Community, 'slug'>;
  /**
   * The published programs that the managers put after this one, in their order
   */
  programs: NextProgram[];
}

/**
 * What a person can do after a program (#1868, design 6.2): at its end, below what they reached
 */
export function NextPrograms({ community, programs, className }: NextProgramsProps & { className?: string | undefined }) {
  const id = useId();
  return (
    programs.length > 0 && (
      <section data-next-programs="" aria-labelledby={id} className={cn('flex w-full flex-col gap-2', className)}>
        <h2 id={id} className="text-lg font-extrabold md:text-lg">
          {PROGRAM_WORDS.comesNext}
        </h2>
        <Rows community={community} programs={programs} labelledBy={id} />
      </section>
    )
  );
}

/**
 * The same list before the end, at the bottom of the page: it is there for the person who looks for it, and in nobody's way
 */
export function FoldedNextPrograms({ community, programs }: NextProgramsProps) {
  return (
    programs.length > 0 && (
      <Collapsible title={PROGRAM_WORDS.comesNext}>
        <Rows community={community} programs={programs} label={PROGRAM_WORDS.comesNext} />
      </Collapsible>
    )
  );
}

function Rows({ community, programs, labelledBy, label }: NextProgramsProps & { labelledBy?: string; label?: string }) {
  return (
    <ul
      aria-labelledby={labelledBy}
      aria-label={label}
      className="flex w-full flex-col overflow-hidden rounded-xl border border-border bg-surface"
    >
      {programs.map((program) => (
        <li
          key={program.cuid}
          className="relative flex gap-3 border-b border-border p-4 transition-colors last:border-b-0 hover:bg-overlay/5"
        >
          {program.emoji !== '' && (
            <span aria-hidden="true" className="w-8 shrink-0 text-center text-2xl leading-tight">
              {program.emoji}
            </span>
          )}
          <div className="flex min-w-0 grow flex-col gap-0.5">
            <p className="text-sm wrap-break-word text-muted">
              <span dir="auto">{program.for_whom}</span>
            </p>
            <p className="leading-snug font-bold wrap-break-word">
              <Link
                href={route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug })}
                className="after:absolute after:inset-0 after:content-[''] hover:underline focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-primary"
              >
                <span dir="auto">{program.title}</span>
              </Link>
            </p>
            <Note program={program} />
          </div>
          <FaArrowRight aria-hidden="true" className="mt-1 size-3.5 shrink-0 self-center text-muted" />
        </li>
      ))}
    </ul>
  );
}

/**
 * What the reader did in it, or that it is not open for them: a link never looks like an open door that is closed
 */
function Note({ program: { can_start, progress, state } }: { program: NextProgram }) {
  // For the people who write the programs only: a member does not get this row
  if (state === 'draft' || state === 'archived') {
    return (
      <p className="flex flex-wrap items-center gap-x-2 gap-y-1 pt-1 text-sm text-muted">
        <Badge {...PROGRAM_STATE_BADGES[state]} /> {PROGRAM_WORDS.nextHidden}
      </p>
    );
  }
  const isStarted = progress.started_at !== null;
  if (!isStarted && can_start) {
    return null;
  }
  return (
    <p className={cn('flex items-center gap-1.5 pt-0.5 text-sm font-bold', !isStarted && 'text-muted')}>
      {progress.completed_at !== null ? (
        <FaCircleCheck aria-hidden="true" className="shrink-0 text-success" />
      ) : (
        !isStarted && <FaLock aria-hidden="true" className="size-3 shrink-0" />
      )}
      {progress.completed_at !== null
        ? PROGRAM_WORDS.completedShort(progress.completed_at)
        : isStarted
          ? PROGRAM_WORDS.started
          : PROGRAM_WORDS.closedNote}
    </p>
  );
}
