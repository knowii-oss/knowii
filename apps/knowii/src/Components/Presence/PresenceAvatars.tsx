import { Link } from '@inertiajs/react';
import type { PresenceMember } from '@knowii/common';
import { MEMBER_URL } from '@knowii/common';
import { Avatar, cn, Dot } from '@/Components/ui';

export interface PresenceAvatarsProps {
  communitySlug: string;
  members: PresenceMember[];
  // At most this many avatars; "and N more" for the others
  max?: number;
  className?: string;
  // The id of the text that names the list ("Online now")
  labelledBy?: string;
  // "and N more" opens the full list (#1299)
  onShowAll?: () => void;
}

/**
 * The avatars of the members who are online (#1187), each a link to the member page. A green dot marks them; the
 * heading or the label of the list says "online" in text, so the color is never the only cue.
 */
export function PresenceAvatars({ communitySlug, members, max = 12, className, labelledBy, onShowAll }: PresenceAvatarsProps) {
  const shown = members.slice(0, max);
  const more = members.length - shown.length;

  return (
    <ul aria-labelledby={labelledBy} className={cn('flex flex-wrap items-center gap-1 max-md:-ml-1.5 max-md:gap-0', className)}>
      {shown.map((member) => (
        <li key={member.cuid}>
          <Link
            href={route(MEMBER_URL, { communitySlug, username: member.username })}
            title={member.name}
            className="inline-flex rounded-full max-md:size-11 max-md:items-center max-md:justify-center focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
          >
            {/* On a phone the target is 44 px, larger than the avatar: the dot stays on the avatar */}
            <span className="relative inline-flex">
              <Avatar name={member.name} imageUrl={member.avatar_url} size="sm" />
              <Dot tone="online" className="absolute right-0 bottom-0" />
            </span>
            <span dir="auto" className="sr-only">
              {member.name}
            </span>
          </Link>
        </li>
      ))}
      {more > 0 && (
        <li>
          {onShowAll ? (
            <button
              type="button"
              onClick={onShowAll}
              className="touch-target rounded px-1 text-xs text-muted underline underline-offset-2 hover:text-primary focus-visible:outline-2 focus-visible:outline-primary"
            >
              and {more} more<span className="sr-only">: show everybody online</span>
            </button>
          ) : (
            <span className="px-1 text-xs text-muted">and {more} more</span>
          )}
        </li>
      )}
    </ul>
  );
}
