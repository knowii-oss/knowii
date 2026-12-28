import type { ReactNode } from 'react';
import { useId } from 'react';
import type { AfterProgram, Community } from '@knowii/common';
import { PROGRAM_URL } from '@knowii/common';
import { FaCircleCheck } from 'react-icons/fa6';
import { LinkButton } from '@/Components/ui';
import { othersHref, othersLink } from './OtherPrograms';
import { PROGRAM_WORDS } from './program-words';

/**
 * On the community home, after the last program that runs (#1868, design 6.4): the first program of "What comes next" that the
 * member can start takes its place. When the team chose none, one line says how many others are open for them
 */
export function AfterProgramCard({ community, after }: { community: Pick<Community, 'slug'>; after: AfterProgram | null }) {
  const id = useId();
  if (after === null) {
    return null;
  }
  const { completed, next, other_programs: others } = after;
  if (next !== null) {
    return (
      <Card
        labelledBy={id}
        completed={completed.title}
        action={
          <LinkButton
            href={route(PROGRAM_URL, { communitySlug: community.slug, programSlug: next.slug })}
            size="lg"
            className="w-full @md:w-auto @md:self-start @xl:self-center"
          >
            {PROGRAM_WORDS.openProgram}
          </LinkButton>
        }
      >
        <div className="flex min-w-0 flex-col gap-0.5">
          <p className="text-sm wrap-break-word text-muted">
            <span dir="auto">{next.for_whom}</span>
          </p>
          <h2 id={id} className="text-lg leading-tight font-extrabold wrap-break-word md:text-lg">
            {next.emoji !== '' && <span aria-hidden="true">{next.emoji} </span>}
            <span dir="auto">{next.title}</span>
          </h2>
        </div>
      </Card>
    );
  }
  return (
    others !== null && (
      <Card
        labelledBy={id}
        completed={completed.title}
        action={
          <LinkButton
            href={othersHref(community, others)}
            variant="secondary"
            className="touch-target w-full @md:w-auto @md:self-start @xl:self-center"
          >
            {othersLink(others)}
          </LinkButton>
        }
      >
        <p id={id} className="wrap-break-word">
          {PROGRAM_WORDS.othersOpen(others.count, others.program?.title)}
        </p>
      </Card>
    )
  );
}

function Card({
  labelledBy,
  completed,
  action,
  children,
}: {
  labelledBy: string;
  completed: string;
  action: ReactNode;
  children: ReactNode;
}) {
  return (
    <section aria-labelledby={labelledBy} className="@container rounded-xl border border-border bg-surface p-5">
      <div className="flex flex-col gap-4 @xl:flex-row @xl:items-center @xl:justify-between">
        <div className="flex min-w-0 flex-col gap-3">
          <p className="flex items-start gap-2 text-sm">
            <FaCircleCheck aria-hidden="true" className="mt-0.5 size-4 shrink-0 text-success" />
            <span className="min-w-0 wrap-break-word">{PROGRAM_WORDS.youCompleted(completed)}</span>
          </p>
          {children}
        </div>
        {action}
      </div>
    </section>
  );
}
