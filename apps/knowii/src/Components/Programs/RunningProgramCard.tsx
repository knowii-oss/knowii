import { useId } from 'react';
import { Link } from '@inertiajs/react';
import type { Community, RunningProgram } from '@knowii/common';
import { PROGRAM_URL } from '@knowii/common';
import { ContinueButton, NextLine } from './ContinueButton';
import { ProgramProgressBar } from './ProgramProgressBar';

export interface RunningProgramCardProps {
  community: Pick<Community, 'slug'>;
  /**
   * The program that the member used last and did not complete. Null: no card
   */
  program: RunningProgram | null;
}

/**
 * The program that a member goes on with, on the community home (#1864): what comes next, and one press to open it
 */
export function RunningProgramCard({ community, program }: RunningProgramCardProps) {
  const id = useId();
  if (program === null) {
    return null;
  }
  return (
    <section aria-labelledby={id} className="@container flex rounded-xl border border-border bg-surface p-5">
      <div className="flex min-w-0 grow flex-col gap-4">
        <div className="flex flex-col gap-1">
          <h2 id={id} className="text-lg leading-tight font-extrabold wrap-break-word md:text-lg">
            <Link
              href={route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug })}
              className="-my-2.5 inline-flex min-h-11 max-w-full items-center gap-2 rounded hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
            >
              {program.emoji !== '' && (
                <span aria-hidden="true" className="text-xl">
                  {program.emoji}
                </span>
              )}
              <span dir="auto" className="min-w-0">
                {program.title}
              </span>
            </Link>
          </h2>
          <NextLine step={program.next} />
        </div>
        <div className="flex flex-col gap-4 @xl:flex-row @xl:items-center @xl:justify-between">
          <ProgramProgressBar done={program.done} total={program.steps} />
          <ContinueButton community={community} program={program} next={program.next} />
        </div>
      </div>
    </section>
  );
}
