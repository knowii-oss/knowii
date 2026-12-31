import { useId } from 'react';
import { Link } from '@inertiajs/react';
import { useRoute } from 'ziggy-js';
import type { OwnedCommunity } from '@knowii/common';
import { COMMUNITY_SETTINGS_URL } from '@knowii/common';
import { OWNER_SECTION_ID } from '@/Components/Communities/ownership-words';
import { Callout, sentence } from '@/Components/ui';

/**
 * How many people lose the community with the account
 */
export const peopleOf = ({ member_count }: OwnedCommunity): string => (member_count === 1 ? 'only you' : `${member_count} members`);

/**
 * For whom they go: nobody else is in the community of a person who is alone in it
 */
export const hasOtherMembers = (communities: OwnedCommunity[]): boolean => communities.some(({ member_count }) => member_count > 1);

/**
 * The shared communities that go with the account (#1910, ADR 0024), before the button: the name, the number of members, and the way to
 * give each one to a member, who says yes first. Nothing for a person who owns none.
 */
export function OwnedCommunitiesNotice({ communities }: { communities: OwnedCommunity[] }) {
  const route = useRoute();
  const id = useId();
  if (communities.length === 0) {
    return null;
  }
  const isOne = communities.length === 1;
  const forMembers = hasOtherMembers(communities) ? ' for every member' : '';
  return (
    <Callout
      tone="warning"
      className="mt-4 max-w-xl"
      title={
        isOne ? 'You own a community. It goes with your account' : `You own ${communities.length} communities. They go with your account`
      }
    >
      <p>
        {isOne
          ? `It is deleted${forMembers}, with everything that is in it.`
          : `They are deleted${forMembers}, with everything that is in them.`}
      </p>
      <ul className="mt-2 flex list-disc flex-col gap-2 pl-5 large-text:pl-[20px]">
        {communities.map((community) => (
          <li key={community.cuid}>
            <span id={`${id}-${community.cuid}`}>
              <span dir="auto" className="font-bold">
                {community.name}
              </span>
              , {peopleOf(community)}
            </span>
            {community.asked !== null ? (
              <p>{sentence`You asked ${community.asked} to become the owner. Before a yes, the community still goes with your account.`}</p>
            ) : (
              community.member_count > 1 && (
                <p>
                  <Link
                    href={`${route(COMMUNITY_SETTINGS_URL, { communitySlug: community.slug })}#${OWNER_SECTION_ID}`}
                    className="simple-link"
                    aria-describedby={`${id}-${community.cuid}`}
                  >
                    Give it to a member
                  </Link>
                </p>
              )
            )}
          </li>
        ))}
      </ul>
      {forMembers !== '' && (
        <p className="mt-2">A member becomes the owner only after they say yes. Wait for it before you delete your account.</p>
      )}
    </Callout>
  );
}
