import { z } from 'zod';
import { SOCIAL_MEDIA_LINK_PROPERTIES, socialMediaLinksSchema } from './social-media-link.schema';

/**
 * The account of the page (`auth.user`): the own shape of UserResource and the two values of the setup of the second
 * factor (App\Http\Resources\PageAccountResource). `two_factor_enabled`: a secret exists, also before its confirmation
 */
export const currentUserSchema = z.object({
  cuid: z.string(),
  name: z.string(),
  email: z.email(),
  username: z.string(),
  // Null without an avatar (#109)
  avatar_url: z.string().nullable().optional(),
  two_factor_enabled: z.boolean(),
  // #1187: false when the member hides when they are online. Absent on old sessions: shown
  show_online_status: z.boolean().optional(),
  // #1466: false when the member hides from the member list of their communities. Absent on old sessions: shown
  show_in_member_list: z.boolean().optional(),
  // #1476: the IANA zone of the member, null when not known (the zone of the instance applies). Only the member reads it
  time_zone: z.string().nullable().optional(),
  // #1476: false when the member does not want pop-ups. Absent on old sessions: shown
  notification_popups: z.boolean().optional(),
  two_factor_confirmed_at: z.coerce.date().nullable(),
  email_verified_at: z.coerce.date().nullable(),
  // #1706: the new address that waits for its confirmation, and the time of the request. Null when none. Only the member reads it
  pending_email: z.email().nullable().optional(),
  pending_email_requested_at: z.coerce.date().nullable().optional(),
  created_at: z.coerce.date(),
});

export type CurrentUser = z.infer<typeof currentUserSchema>;

/**
 * Whether the second factor of the account is on: a secret that was confirmed. A secret that waits for its confirmation
 * (`two_factor_enabled` without `two_factor_confirmed_at`) is not on: only the setup form shows it
 */
export const secondFactorIsOn = (
  account: Pick<CurrentUser, 'two_factor_enabled' | 'two_factor_confirmed_at'> | null | undefined,
): boolean => account?.two_factor_enabled === true && account.two_factor_confirmed_at !== null;

export const userProfileSchema = z
  .object({
    name: z.string(),
    username: z.string().nullable(),
    // One line of plain text under the name (#1688). Null when the member wrote none
    headline: z.string().nullable(),
    bio: z.string().nullable(),
    location: z.string().nullable(),
    phone: z.string().nullable(),
    // What the other members see (#1076). The shared Inertia prop holds the stored choices (null: the defaults)
    field_visibility: z.record(z.string(), z.boolean()).nullable().optional(),
  })
  .extend(socialMediaLinksSchema.shape);

export type UserProfile = z.infer<typeof userProfileSchema>;

/**
 * The profile fields that a member shows to or hides from the other members (#1076, ADR 0020).
 * WARNING: aligned with ProfileFieldVisibility.php
 */
export const PROFILE_VISIBILITY_FIELDS = ['headline', 'bio', 'location', 'phone', ...SOCIAL_MEDIA_LINK_PROPERTIES] as const;
export type ProfileVisibilityField = (typeof PROFILE_VISIBILITY_FIELDS)[number];
export type ProfileFieldVisibility = Record<ProfileVisibilityField, boolean>;

/**
 * Every field with the stored choice, or its default: shown, except the phone.
 */
export const resolveProfileFieldVisibility = (stored: Record<string, boolean> | null | undefined): ProfileFieldVisibility => {
  const visibility = Object.fromEntries(PROFILE_VISIBILITY_FIELDS.map((field) => [field, field !== 'phone'])) as ProfileFieldVisibility;
  for (const field of PROFILE_VISIBILITY_FIELDS) {
    const value = stored?.[field];
    if (typeof value === 'boolean') {
      visibility[field] = value;
    }
  }
  return visibility;
};
