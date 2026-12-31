import { Link } from '@inertiajs/react';
import type { Community, Program } from '@knowii/common';
import { PROGRAM_URL } from '@knowii/common';
import { FaCircleCheck, FaLock, FaTriangleExclamation } from 'react-icons/fa6';
import { PROGRAM_WORDS } from './program-words';

export interface ProgramCardProps {
  community: Pick<Community, 'slug'>;
  program: Program;
  /**
   * The level of its title: 3 under the title of a group. 2 by default
   */
  level?: 2 | 3 | undefined;
}

/**
 * A program in a list (#1862): the card answers "is this for me?" and stops: the title, the time, then the outcome. The title is its one link, and the whole card is
 * the target. A program that is marked "Start here" says for whom first, until the person completes it, and the last line says what the reader did (#1864), or that the program is not open for them (#1867). Give it a list.
 */
export function ProgramCard({ community, program, level = 2 }: ProgramCardProps) {
  const Title = level === 2 ? 'h2' : 'h3';
  return (
    <li className="relative flex gap-4 rounded-xl border border-border hover-layer bg-surface p-5 transition-colors large-text:flex-col large-text:gap-2 large-text:p-3">
      {program.emoji !== '' && (
        <span aria-hidden="true" className="w-9 shrink-0 text-center text-3xl leading-none">
          {program.emoji}
        </span>
      )}
      <div className="flex min-w-0 grow flex-col gap-2">
        {/* An advice for a start says nothing to a person who completed it */}
        {program.start_here_for && !program.progress?.completed_at && (
          <p className="-mb-1 text-sm font-bold wrap-break-word text-muted">
            <span dir="auto">{program.start_here_for}</span>
          </p>
        )}
        <Title className="text-lg leading-tight font-extrabold wrap-break-word md:text-lg md:leading-tight">
          <Link
            href={route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug })}
            className="after:absolute after:inset-0 after:rounded-xl after:content-[''] hover:underline"
          >
            <span dir="auto">{program.title}</span>
          </Link>
        </Title>
        <p className="text-sm text-muted">{PROGRAM_WORDS.shortFacts(program.counts)}</p>
        {/* On the page, the outcome follows "At the end:". Here it stands alone, so it starts with a capital */}
        {program.outcome && (
          <p className="wrap-break-word first-letter:uppercase">
            <span dir="auto">{program.outcome}</span>
          </p>
        )}
        {/* Only the people who write the programs get the door */}
        {program.door === 'groups' && program.access_groups?.length === 0 && (
          <p className="flex items-start gap-1.5 text-sm font-bold">
            <FaTriangleExclamation aria-hidden="true" className="mt-0.5 size-4 shrink-0 text-warning" />
            {PROGRAM_WORDS.noGroup}
          </p>
        )}
        <Mine progress={program.progress} />
        {program.can_start === false && program.state === undefined && !program.progress?.started_at && (
          <p className="mt-auto flex items-center gap-1.5 pt-1 text-sm font-bold text-muted">
            <FaLock aria-hidden="true" className="size-3.5 shrink-0" />
            {PROGRAM_WORDS.closedNote}
          </p>
        )}
      </div>
    </li>
  );
}

/**
 * "Started", or the day of completion. Only the reader has this line
 */
function Mine({ progress }: { progress: Program['progress'] }) {
  if (!progress?.started_at) {
    return null;
  }
  return (
    <p className="mt-auto flex items-center gap-1.5 pt-1 text-sm font-bold">
      {progress.completed_at && <FaCircleCheck aria-hidden="true" className="shrink-0 text-success" />}
      {progress.completed_at ? PROGRAM_WORDS.completedShort(progress.completed_at) : PROGRAM_WORDS.started}
    </p>
  );
}
