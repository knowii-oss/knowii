import type { Community } from '@knowii/common';
import { communityDescription, communityVisibilityOptions } from '@knowii/common';
import { FaPlus } from 'react-icons/fa';
import { Link } from '@inertiajs/react';
import { PRODUCT_ICONS } from '@/Components/product-icons';
import { Card, cn } from '@/Components/ui';

// On a phone, a row of a list (#1580): eight communities are in the window together. From md, a card as high as
// two lines of a description. Both get higher with a long name, so that no name is cut in its first words
const boxHeight = 'h-full min-h-14 w-full md:min-h-27';

interface Props {
  community: Community;
  link: string;
  /**
   * On a phone, the row has the description too: for a person who has only this community, and does not know yet what it is for
   */
  isDescribed?: boolean;
}

/**
 * One community of the person on the start page: a card, and a row under md
 */
export default function CommunityBox({ community, link, isDescribed = false }: Props) {
  const visibilityLabel = communityVisibilityOptions.find((option) => option.visibility === community.visibility)?.name ?? '';
  const description = communityDescription(community);
  const isPersonal = community.visibility === 'personal';
  // The text of a personal community that has no description starts with the same words
  const isMarkedInRow = isPersonal && !(isDescribed && !community.description);

  return (
    <Card as="article" interactive className="h-full overflow-hidden">
      <Link
        href={link}
        preserveState={true}
        // Inset focus ring: the card clips what goes outside it (overflow-hidden)
        className={cn(
          boxHeight,
          'flex flex-col justify-center gap-1 rounded-xl px-4 md:justify-start md:gap-2 md:py-4',
          isDescribed ? 'py-3' : 'py-2',
          'focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary',
        )}
      >
        {/* With large text on a phone, the word about who sees it goes under the name, which keeps its room */}
        <div className="flex items-center gap-x-3 max-md:flex-wrap">
          <h3 className="flex min-w-0 grow items-center gap-3 leading-tight font-extrabold max-md:basis-40 md:gap-2 md:text-lg md:leading-tight">
            <PRODUCT_ICONS.community aria-hidden="true" className="shrink-0 text-muted" />
            <span dir="auto" className="line-clamp-2 min-w-0 wrap-anywhere">
              {community.name}
            </span>
          </h3>
          {isMarkedInRow && <span className="ms-auto shrink-0 text-sm text-muted md:hidden">Only you</span>}
          {/* A word at each width: it is a fact of each community, so it has no box and no color (#1602) */}
          <span className={cn('shrink-0 text-sm text-muted', isPersonal ? 'max-md:hidden' : 'max-md:ms-auto')}>{visibilityLabel}</span>
        </div>
        {description !== '' && (
          <p dir="auto" className={cn('line-clamp-2 text-sm wrap-anywhere text-muted', !isDescribed && 'max-md:hidden')}>
            {description}
          </p>
        )}
      </Link>
    </Card>
  );
}

/**
 * The last place of the list: a new community
 */
export function NewCommunityBox({ onClick }: { onClick: () => void }) {
  return (
    <button
      type="button"
      onClick={onClick}
      className={cn(
        boxHeight,
        'flex cursor-pointer items-center justify-center gap-2 rounded-xl border-2 border-dashed border-border-strong text-muted',
        'transition-colors hover:border-primary hover:bg-overlay/5 hover:text-primary',
      )}
    >
      <FaPlus aria-hidden="true" className="md:text-xl" />
      <span className="font-bold md:text-lg">New community</span>
    </button>
  );
}
