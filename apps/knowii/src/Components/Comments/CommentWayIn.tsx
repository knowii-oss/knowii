import type { Community } from '@knowii/common';
import { JoinCommunity } from '@/Components/Communities/JoinCommunity';
import { closedDoorWords, JOIN_TO_COMMENT } from '@/Components/Communities/membership-texts';
import { NO_ACCESS_BY_INVITATION } from '@/Components/Communities/no-access-texts';
import { SignInOrSignUpPrompt, SignInPrompt, useIsVisitor } from '@/Components/Reader/Reader';
import { useAccountTimeZone } from '@/Components/ui';

export interface CommentWayInProps {
  community: Community;
  /**
   * The element that gets the focus once the page is loaded again after a join: the comment field
   */
  focusAfterJoin: () => HTMLElement | null | undefined;
}

/**
 * The way to comment of a person who is not a member, in place of the comment form (#1578). In an open community, a
 * visitor reads "Sign in or sign up to reply" and a signed-in person gets "Join to comment". In a community by
 * invitation, both read that it is by invitation; a visitor keeps "Sign in to reply" for the members, and no sign-up
 * link: an account does not let them in. The same in a community without a free place, and during a pause of the joins (#1910). Shows nothing for a member.
 */
export function CommentWayIn({ community, focusAfterJoin }: CommentWayInProps) {
  const isVisitor = useIsVisitor();
  const zone = useAccountTimeZone();

  if (community.is_member === true) {
    return null;
  }

  if (!isVisitor) {
    return <JoinCommunity community={community} label={JOIN_TO_COMMENT} focusAfterJoin={focusAfterJoin} />;
  }

  const closed = community.join_policy === 'open' ? closedDoorWords(community, zone) : NO_ACCESS_BY_INVITATION;
  if (closed === null) {
    return <SignInOrSignUpPrompt action="to reply" />;
  }

  return (
    <div className="flex flex-col gap-2">
      <p className="text-sm wrap-anywhere">{closed}</p>
      <SignInPrompt>Sign in to reply</SignInPrompt>
    </div>
  );
}
