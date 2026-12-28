import type { Community, OtherPrograms as Others, Program } from '@knowii/common';
import { PROGRAM_URL, PROGRAMS_URL } from '@knowii/common';
import { cn, LinkButton } from '@/Components/ui';
import { PROGRAM_WORDS } from './program-words';

/**
 * Where a person goes on when the team chose nothing: the one program that they can start, or the catalog
 */
export const othersHref = (community: Pick<Community, 'slug'>, others: Others | null | undefined): string =>
  others?.program
    ? route(PROGRAM_URL, { communitySlug: community.slug, programSlug: others.program.slug })
    : route(PROGRAMS_URL, { communitySlug: community.slug });

export const othersLink = (others: Others | null | undefined): string =>
  others?.program ? PROGRAM_WORDS.openProgram : PROGRAM_WORDS.otherPrograms;

export interface OtherProgramsProps {
  community: Pick<Community, 'slug'>;
  program: Pick<Program, 'next_programs' | 'other_programs'>;
  /**
   * For the link, when nothing stands above it
   */
  className?: string | undefined;
}

/**
 * The last line at the end of a program (#1868, design 6.2): the way to the other programs. When the team chose nothing that the
 * person can start, it says how many are open for them
 */
export function OtherPrograms({ community, program: { next_programs: next = [], other_programs: others }, className }: OtherProgramsProps) {
  const isQuiet = next.length > 0 && !others;
  const link = (
    <LinkButton
      href={othersHref(community, others)}
      variant={isQuiet ? 'ghost' : 'secondary'}
      className={isQuiet ? 'touch-target -ml-4 self-start' : cn('touch-target', className)}
    >
      {othersLink(others)}
    </LinkButton>
  );
  return others ? (
    <div data-other-programs="" className="flex w-full flex-col items-start gap-3">
      <p className="wrap-break-word">{PROGRAM_WORDS.othersOpen(others.count, others.program?.title)}</p>
      {link}
    </div>
  ) : (
    link
  );
}
