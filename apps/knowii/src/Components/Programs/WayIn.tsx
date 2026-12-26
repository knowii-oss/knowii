import type { Community, Program } from '@knowii/common';
import { COMMUNITY_ABOUT_URL } from '@knowii/common';
import { LinkButton } from '@/Components/ui';
import { firstWayIn, lockedSpaceHref } from './program-steps';
import { PROGRAM_WORDS } from './program-words';

export interface WayInProps {
  community: Pick<Community, 'slug'>;
  program: Program;
}

const actionSize = 'w-full @md:w-auto';

/**
 * No step is open: the page of the first space that says how to get in, else the people to ask
 */
export function WayIn({ community, program }: WayInProps) {
  const space = firstWayIn(program);
  return space === null ? (
    <LinkButton href={route(COMMUNITY_ABOUT_URL, { communitySlug: community.slug })} size="lg" className={actionSize}>
      {PROGRAM_WORDS.askTheTeam}
    </LinkButton>
  ) : (
    <div className="flex w-full flex-col items-start gap-2">
      <LinkButton href={lockedSpaceHref(community, space)} size="lg" className={actionSize}>
        {PROGRAM_WORDS.wayIn}
      </LinkButton>
      <p className="max-w-full text-sm wrap-break-word text-muted">{PROGRAM_WORDS.forTheSpace(space.name)}</p>
    </div>
  );
}
