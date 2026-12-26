import { Link } from '@inertiajs/react';
import type { Community, Program } from '@knowii/common';
import { PROGRAM_URL } from '@knowii/common';
import { PROGRAM_WORDS } from './program-words';

export interface ProgramCardProps {
  community: Pick<Community, 'slug'>;
  program: Program;
}

/**
 * A program in a list (#1862): the card answers "is this for me?" and stops: the title, the time, then the outcome. The title is its one link, and the whole card is
 * the target. Give it a list.
 */
export function ProgramCard({ community, program }: ProgramCardProps) {
  return (
    <li className="relative flex gap-4 rounded-xl border border-border bg-surface p-5 transition-colors hover:bg-surface-elevated">
      {program.emoji !== '' && (
        <span aria-hidden="true" className="w-9 shrink-0 text-center text-3xl leading-none">
          {program.emoji}
        </span>
      )}
      <div className="flex min-w-0 grow flex-col gap-2">
        <h2 className="text-lg leading-tight font-extrabold wrap-break-word md:text-lg md:leading-tight">
          <Link
            href={route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug })}
            className="after:absolute after:inset-0 after:rounded-xl after:content-[''] hover:underline"
          >
            <span dir="auto">{program.title}</span>
          </Link>
        </h2>
        <p className="text-sm text-muted">{PROGRAM_WORDS.shortFacts(program.counts)}</p>
        {/* On the page, the outcome follows "At the end:". Here it stands alone, so it starts with a capital */}
        {program.outcome && (
          <p className="wrap-break-word first-letter:uppercase">
            <span dir="auto">{program.outcome}</span>
          </p>
        )}
      </div>
    </li>
  );
}
