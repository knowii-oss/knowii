import { Link } from '@inertiajs/react';
import type { CommunityMember } from '@knowii/common';
import { COMMUNITY_ROLE_LABELS, MEMBER_URL } from '@knowii/common';
import { HiddenFromListBadge } from '@/Components/Members/HiddenFromListBadge';
import { Avatar, Badge } from '@/Components/ui';

export interface FoundMemberProps {
  member: CommunityMember;
  communitySlug: string;
}

/**
 * A member that the search found, as the member directory shows them: the name is the one link, and the whole row opens it
 */
export function FoundMember({ member, communitySlug }: FoundMemberProps) {
  return (
    <li className="relative flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3 hover:bg-overlay/5">
      <Avatar name={member.name} imageUrl={member.avatar_url} size="md" />
      <div className="min-w-0 flex-1">
        <h3 className="text-base font-bold wrap-anywhere">
          <Link
            href={route(MEMBER_URL, { communitySlug, username: member.username })}
            data-result-link={member.cuid}
            className="rounded before:absolute before:inset-0 before:content-[''] hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
          >
            <span dir="auto">{member.name}</span>
          </Link>
        </h3>
        <p className="text-sm wrap-anywhere text-muted">@{member.username}</p>
        {member.headline && (
          <p dir="auto" className="text-sm wrap-anywhere">
            {member.headline}
          </p>
        )}
      </div>
      {member.role !== 'member' && <Badge variant="neutral">{COMMUNITY_ROLE_LABELS[member.role]}</Badge>}
      {!member.in_member_list && <HiddenFromListBadge />}
    </li>
  );
}
