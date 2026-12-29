import { useId, useState } from 'react';
import { router } from '@inertiajs/react';
import { FaChevronDown } from 'react-icons/fa6';
import type { Community, Space } from '@knowii/common';
import { PERSONAL_SPACE_READERS, SPACE_POSTING_POLICY_LABELS, SPACE_TYPE_LABELS } from '@knowii/common';
import Footer from '@/Components/Footer';
import { JoinCommunity } from '@/Components/Communities/JoinCommunity';
import { SpaceLevelControl } from '@/Components/Notifications/SpaceLevelControl';
import { Button, cn, PageHeading } from '@/Components/ui';

export interface SpaceHeaderProps {
  community: Community;
  space: Space;
  /**
   * For a chat that fills a small screen (#1582): under md, the header is one row, and a button shows the rest. The page has
   * no footer there, so the rest holds the legal links and "Report content" too. `low`: the bar of a program is above it, and the
   * message field must stay in the window (#1865). It then folds at each width in a low window, and under a bar that says an end
   */
  folds?: boolean | 'low';
}

/**
 * The top of the page of a space: its name, what it is for, who can read it, and the level of its notifications
 */
export function SpaceHeader({ community, space, folds = false }: SpaceHeaderProps) {
  const baseId = useId();
  const [open, setOpen] = useState(false);
  const typeLabel = SPACE_TYPE_LABELS[space.type];
  const descriptionId = `${baseId}-description`;
  const detailsId = `${baseId}-details`;
  const isLow = folds === 'low';
  const foldedClass = folds && !open ? cn('max-md:hidden', isLow && 'low-chat:hidden') : undefined;

  return (
    <header
      className={cn(
        'mb-6 flex flex-col gap-2 border-b border-border pb-4',
        folds && 'max-md:mb-2 max-md:pb-1',
        isLow && 'low-chat:mb-2 low-chat:pb-1',
      )}
    >
      <div className="flex items-center justify-between gap-2">
        {/* Two lines of a long name in a chat are not higher than the button */}
        <PageHeading dense={folds !== false} className={cn('flex items-center gap-3', folds && 'max-md:gap-2')}>
          <span aria-hidden="true">{space.emoji || typeLabel.emoji}</span>
          <span
            dir="auto"
            // Folded, a long name gives its lines to the messages. "About this space" shows the whole of it
            className={cn('min-w-0 wrap-anywhere', isLow && !open && 'low-chat:line-clamp-2 md:low-chat:line-clamp-1')}
          >
            {space.name}
          </span>
        </PageHeading>
        {folds && (
          <Button
            variant="ghost"
            size="sm"
            className={cn('h-11 shrink-0', 'md:hidden', isLow && 'low-chat:inline-flex')}
            aria-expanded={open}
            aria-controls={space.description ? `${descriptionId} ${detailsId}` : detailsId}
            onClick={() => setOpen(!open)}
          >
            {/* "About" where the row is very narrow (320 px): a name like "Announcements" then keeps its line */}
            <span>
              About <span className="@max-xs:sr-only">this space</span>
            </span>
            <FaChevronDown aria-hidden="true" className={cn('size-3 motion-safe:transition-transform', open && 'rotate-180')} />
          </Button>
        )}
      </div>
      {space.description && (
        <p id={descriptionId} dir="auto" className={cn('text-muted', foldedClass)}>
          {space.description}
        </p>
      )}
      {/* "Join <community>" for a signed-in outsider, "Sign up to join <community>" for a visitor, when the community is open (#1486);
          the invitation text when it is by invitation (#1578). Never folded */}
      <JoinCommunity community={community} />
      <div id={detailsId} className={cn('flex flex-col gap-2', foldedClass)}>
        {/* The level of the space for the member: Everything, Only what is for me, Muted (#1497). Members only, no link space */}
        {community.is_member === true && space.type !== 'link' && (
          <SpaceLevelControl
            communityCuid={community.cuid}
            spaceCuid={space.cuid}
            spaceType={space.type}
            // The navigation has the level of each space
            onChanged={() => router.reload({ only: ['spaceGroups'] })}
          />
        )}
        <p className="flex flex-wrap gap-2 text-xs text-muted">
          <span className="rounded-full border border-border px-2 py-0.5">{typeLabel.name}</span>
          <span className="rounded-full border border-border px-2 py-0.5">
            {community.visibility === 'personal'
              ? PERSONAL_SPACE_READERS
              : space.visibility === 'public'
                ? 'Public'
                : space.visibility === 'groups'
                  ? 'Access groups only'
                  : 'Members only'}
          </span>
          {space.posting_policy === 'moderators' && community.visibility !== 'personal' && (
            <span className="rounded-full border border-border px-2 py-0.5">{SPACE_POSTING_POLICY_LABELS.moderators}</span>
          )}
        </p>
        {folds && open && (
          <div className="md:hidden">
            <Footer variant="compact" />
          </div>
        )}
      </div>
    </header>
  );
}
