import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { FaArrowUpRightFromSquare, FaLock } from 'react-icons/fa6';
import type { Community, NavigationSpace } from '@knowii/common';
import { isLockedSpace, lockedSpaceEmoji, safeHttpUrl, SPACE_TYPE_LABELS, SPACE_URL } from '@knowii/common';
import { Card, CardBody, CardHeader } from '@/Components/ui';
import { FIRST_STEPS_WORDS } from '@/Components/Communities/first-steps-words';

const WORDS = FIRST_STEPS_WORDS.spaces;
const MAX_SPACES = 8;
const rowClasses = 'flex min-h-11 items-center gap-3 rounded-lg px-2 py-2 hover:bg-overlay/5';

function Row({ emoji, name, description, end }: { emoji: string; name: ReactNode; description?: string; end?: ReactNode }) {
  return (
    <>
      <span aria-hidden="true" className="w-6 shrink-0 text-center text-xl">
        {emoji}
      </span>
      <span className="min-w-0 grow">
        <span className="block font-bold wrap-anywhere">{name}</span>
        {description && <span className="block text-sm text-muted">{description}</span>}
      </span>
      {end}
    </>
  );
}

function SpaceRow({ space, href }: { space: NavigationSpace; href: string }) {
  const name = <span dir="auto">{space.name}</span>;
  if (isLockedSpace(space)) {
    return (
      <Link href={href} className={rowClasses}>
        <Row
          emoji={lockedSpaceEmoji(space)}
          name={
            <>
              {name}
              <span className="sr-only">, locked</span>
            </>
          }
          end={<FaLock aria-hidden="true" className="size-3 shrink-0 text-muted" />}
        />
      </Link>
    );
  }
  const emoji = space.emoji || SPACE_TYPE_LABELS[space.type].emoji;
  const { description } = SPACE_TYPE_LABELS[space.type];
  const outside = space.type === 'link' ? safeHttpUrl(space.url) : null;
  if (outside) {
    return (
      <a href={outside} target="_blank" rel="noreferrer" className={rowClasses}>
        <Row
          emoji={emoji}
          name={name}
          description={description}
          end={
            <>
              <span className="sr-only"> (opens in a new tab)</span>
              <FaArrowUpRightFromSquare aria-hidden="true" className="size-3 shrink-0 text-muted" />
            </>
          }
        />
      </a>
    );
  }
  return (
    <Link href={href} className={rowClasses}>
      <Row emoji={emoji} name={name} description={description} />
    </Link>
  );
}

/**
 * The way to the spaces from the home of a community that has nothing else to show yet (#1575): on a phone, the list of spaces
 * is behind a button. The spaces are the ones of the navigation, in its order
 */
export function SpacesCard({ community, spaces }: { community: Community; spaces: NavigationSpace[] }) {
  return (
    <Card aria-labelledby="home-spaces-title">
      <CardHeader title={<span id="home-spaces-title">{WORDS.title}</span>} />
      <CardBody>
        <ul className="flex flex-col divide-y divide-border">
          {spaces.slice(0, MAX_SPACES).map((space) => (
            <li key={space.cuid} data-list-item>
              <SpaceRow space={space} href={route(SPACE_URL, { communitySlug: community.slug, spaceSlug: space.slug })} />
            </li>
          ))}
        </ul>
        {spaces.length > MAX_SPACES && <p className="mt-3 px-2 text-sm text-muted">{WORDS.others(spaces.length)}</p>}
      </CardBody>
    </Card>
  );
}
