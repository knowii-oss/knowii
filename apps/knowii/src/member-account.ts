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
