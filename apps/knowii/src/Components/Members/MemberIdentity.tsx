import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import type { Author } from '@knowii/common';
import { MEMBER_URL } from '@knowii/common';
import { Avatar, cn, MetaLine } from '@/Components/ui';

export interface MemberIdentityProps {
  /**
   * Null when the account was deleted
   */
  author: Author | null;
  communitySlug: string;
  /**
   * The facts after the name: the date first, then "edited", the space
   */
  children?: ReactNode;
  /**
   * Beside the date: a badge ("Editing")
   */
  badge?: ReactNode;
  className?: string;
}

/**
 * The text of a comment and of a message starts under the name of its author (#1584): past the avatar and its gap. On a phone
 * it takes the whole width. The one place of this class
 */
export const UNDER_NAME = 'md:ps-10';

/**
 * Who wrote something, the same everywhere: the avatar, the name, the date. The name leads to the page of the member when
 * the server says that the reader can open it (`can_open`): not for a visitor, a person who left or a deleted account.
 * On a phone, the date is under the name, and the whole block is the link (44 px).
 */
export function MemberIdentity({ author, communitySlug, children, badge, className }: MemberIdentityProps) {
  const name = author?.name ?? 'Deleted member';
  return (
    <div data-slot="member-identity" className={cn('relative flex w-fit max-w-full min-w-0 items-center gap-2 max-md:py-1', className)}>
      <Avatar
        name={author ? name : null}
        imageUrl={author?.avatar_url ?? null}
        size="sm"
        className={cn(!author && 'bg-overlay/15 text-muted')}
      />
      <div className="flex min-w-0 flex-col md:flex-row md:flex-wrap md:items-baseline md:gap-x-2">
        {author?.can_open ? (
          <Link
            href={route(MEMBER_URL, { communitySlug, username: author.username })}
            className={cn(
              'min-w-0 rounded text-sm leading-5 font-bold text-primary hover:underline focus-visible:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary',
              // The avatar is a part of the link; on a phone, the whole block. The link keeps the direction of the page, so that its
              // start is the side of the avatar, also for an Arabic name
              'before:absolute before:-inset-y-0.5 before:start-0 before:w-full before:content-[""] md:before:inset-y-0 md:before:w-10',
            )}
          >
            <span dir="auto" className="min-w-0 wrap-anywhere">
              {name}
            </span>
          </Link>
        ) : (
          <span dir="auto" className="min-w-0 text-sm leading-5 font-bold wrap-anywhere text-primary">
            {name}
          </span>
        )}
        <span className="flex flex-wrap items-center gap-x-2">
          <MetaLine>{children}</MetaLine>
          {badge}
        </span>
      </div>
    </div>
  );
}
