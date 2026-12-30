import type { InertiaSharedProps } from '@knowii/common';

/**
 * Whether the pages of a member open for the reader: a signed-in person, with a verified address where the instance asks for one. The
 * server sends another person to the sign-in page or to the check of the address, so nothing leads them there (#1580).
 *
 * An error can come without the shared props (maintenance mode, an API address): nobody is signed in then.
 */
export function opensMemberPages({ auth, jetstream }: Partial<InertiaSharedProps>): boolean {
  return Boolean(auth?.user) && !(jetstream?.hasEmailVerification && auth?.user?.email_verified_at === null);
}

/**
 * The address (slug) of the community that a page is about, when the reader is a member of it. Null for a page of no community, and for a
 * person who only reads its public pages. WARNING: aligned with CommunityResource, which says `is_member` on each page of a community
 */
export function communityOfMember(props: object): string | null {
  const community: unknown = 'community' in props ? props.community : null;
  if (typeof community !== 'object' || community === null || !('is_member' in community) || !('slug' in community)) {
    return null;
  }

  return community.is_member === true && typeof community.slug === 'string' ? community.slug : null;
}
