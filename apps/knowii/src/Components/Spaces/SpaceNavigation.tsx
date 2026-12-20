import { Link } from '@inertiajs/react';
import type { LockedSpace, NavigationSpace, NavigationSpaceGroup, Space } from '@knowii/common';
import { isLockedSpace, lockedSpaceEmoji, safeHttpUrl, SPACE_TYPE_LABELS } from '@knowii/common';
import { FaArrowUpRightFromSquare, FaGlobe, FaLock } from 'react-icons/fa6';
import type { NewDotSurface } from '@/Components/ui';
import { cn, CountBadge, NewDot } from '@/Components/ui';

export interface SpaceNavigationProps {
  spaceGroups: NavigationSpaceGroup[];
  /**
   * The space shown on the page, marked with aria-current
   */
  activeSpaceCuid?: string | undefined;
  getSpaceHref: (space: NavigationSpace) => string;
  /**
   * Whether the reader is a member of the community: a member sees a globe on the spaces that visitors can read. On the
   * public page every space is public, so the mark would say nothing (#1579)
   */
  markPublicSpaces?: boolean | undefined;
  /**
   * Called after a click on a space (closes the mobile drawer)
   */
  onNavigate?: () => void;
  /**
   * The surface under the navigation: the page (the sidebar) or a raised surface (the drawer). The ring of the new
   * content dot takes its color
   */
  surface?: NewDotSurface | undefined;
  className?: string;
}

const itemClasses = (active: boolean) =>
  cn(
    // 44 px of height on small screens (Front-end rule 9, design 6.1)
    'flex min-h-11 items-center gap-2 rounded-lg px-2 py-1.5 text-sm transition-colors md:min-h-0',
    'hover:bg-overlay/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary',
    active ? 'bg-overlay/15 font-bold text-primary' : 'text-primary/90',
  );

const PUBLIC_TEXT = 'Visitors can read this';

/**
 * The mark of a space that visitors can read (#1579): a globe, with its words for screen readers and as a tooltip. A
 * chat space is never readable without an account, so a public chat space has no globe
 */
function PublicMark({ space, show }: { space: Space; show: boolean }) {
  if (!show || space.visibility !== 'public' || space.type === 'chat') {
    return null;
  }

  return (
    <span title={PUBLIC_TEXT} className="shrink-0 text-muted">
      <FaGlobe aria-hidden="true" className="size-3" />
      <span className="sr-only">{`, ${PUBLIC_TEXT.toLowerCase()}`}</span>
    </span>
  );
}

/**
 * A space that the member sees locked (#1421, ADR 0082, design 6.1): a working link to the lock page of the space (never
 * the address of a link space), with the lock at the end. Its name is "<name>, locked". No dot and no count, ever
 */
function LockedEntry({
  space,
  href,
  active,
  onNavigate,
}: {
  space: LockedSpace;
  href: string;
  active: boolean;
  onNavigate?: (() => void) | undefined;
}) {
  return (
    <Link
      href={href}
      preserveState={true}
      {...(onNavigate ? { onClick: onNavigate } : {})}
      {...(active ? { 'aria-current': 'page' as const } : {})}
      className={itemClasses(active)}
    >
      {/* A locked link space without an emoji keeps an empty slot of the same width: no "opens outside" sign (design 6.1) */}
      <span aria-hidden="true" className="w-5 shrink-0 text-center">
        {lockedSpaceEmoji(space)}
      </span>
      <span className="min-w-0 grow truncate">
        {space.name}
        <span className="sr-only">, locked</span>
      </span>
      {/* The word is in the name of the link: the icon carries no meaning of its own, also in forced colors */}
      <FaLock aria-hidden="true" className="size-3 shrink-0 text-muted" />
    </Link>
  );
}

/**
 * The navigation of a community: space groups and their spaces, in order. A list of links: Tab moves between them.
 * A space that the member reads shows no mark of its visibility; a public space shows a globe to a member (#1579); a
 * space that the member sees locked shows a lock (#1421). A link space (#1294, ADR 0026) opens its page outside Knowii
 * in a new tab, without sending the address of the community (noreferrer).
 */
export function SpaceNavigation({
  spaceGroups,
  activeSpaceCuid,
  getSpaceHref,
  markPublicSpaces = false,
  onNavigate,
  surface = 'page',
  className,
}: SpaceNavigationProps) {
  const groups = spaceGroups.filter((group) => (group.spaces ?? []).length > 0);

  return (
    <nav aria-label="Spaces" className={cn('flex flex-col gap-5', className)}>
      {groups.length === 0 && <p className="text-sm text-muted">No spaces yet.</p>}
      {groups.map((group) => {
        const headingId = `space-group-${group.cuid}`;
        return (
          <div key={group.cuid}>
            <h2 id={headingId} className="mb-1 px-2 text-xs font-bold tracking-wide text-muted uppercase">
              {group.name}
            </h2>
            <ul aria-labelledby={headingId} className="flex flex-col gap-0.5">
              {(group.spaces ?? []).map((space) => {
                const active = space.cuid === activeSpaceCuid;
                if (isLockedSpace(space)) {
                  return (
                    <li key={space.cuid}>
                      <LockedEntry space={space} href={getSpaceHref(space)} active={active} onNavigate={onNavigate} />
                    </li>
                  );
                }
                const externalUrl = space.type === 'link' ? safeHttpUrl(space.url) : null;
                if (externalUrl) {
                  return (
                    <li key={space.cuid}>
                      <a
                        href={externalUrl}
                        target="_blank"
                        rel="noopener noreferrer"
                        {...(onNavigate ? { onClick: onNavigate } : {})}
                        className={itemClasses(false)}
                      >
                        <span aria-hidden="true" className="w-5 shrink-0 text-center">
                          {space.emoji || SPACE_TYPE_LABELS.link.emoji}
                        </span>
                        <span className="min-w-0 grow truncate">
                          {space.name} <span className="sr-only">(opens a page outside Knowii in a new tab)</span>
                        </span>
                        <FaArrowUpRightFromSquare aria-hidden="true" className="size-3 shrink-0 text-muted" />
                        <PublicMark space={space} show={markPublicSpaces} />
                      </a>
                    </li>
                  );
                }
                return (
                  <li key={space.cuid}>
                    <Link
                      href={getSpaceHref(space)}
                      preserveState={true}
                      {...(onNavigate ? { onClick: onNavigate } : {})}
                      {...(active ? { 'aria-current': 'page' as const } : {})}
                      className={itemClasses(active)}
                    >
                      <span aria-hidden="true" className="w-5 shrink-0 text-center">
                        {space.emoji || SPACE_TYPE_LABELS[space.type].emoji}
                      </span>
                      <span className="min-w-0 grow truncate">{space.name}</span>
                      {/* A muted space shows nothing: no dot and no number (#1476, design 5.2) */}
                      {space.notification_level !== 'none' && space.has_new === true && (
                        // The text alternative is part of the name of the link; the tooltip says "New since your last visit"
                        <NewDot label=", New content" className="shrink-0" surface={surface} />
                      )}
                      {/* Chat spaces (#1185): the messages that the member did not read, only at the level Everything (#1476) */}
                      {!active && space.notification_level === 'all' && <CountBadge count={space.unread_count ?? 0} label="unread" />}
                      <PublicMark space={space} show={markPublicSpaces} />
                    </Link>
                  </li>
                );
              })}
            </ul>
          </div>
        );
      })}
    </nav>
  );
}
