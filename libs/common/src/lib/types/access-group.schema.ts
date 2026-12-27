import { z } from 'zod';
import {
  ENTITLEMENT_KEY_PATTERN,
  MAX_LENGTH_ACCESS_GROUP_DESCRIPTION,
  MAX_LENGTH_ACCESS_GROUP_NAME,
  MAX_LENGTH_ENTITLEMENT_KEY,
  MIN_LENGTH_ACCESS_GROUP_NAME,
} from '../constants';
import { authorSchema } from './post.schema';
import { programStateSchema } from './program.schema';

/**
 * An access group (#1241, ADR 0025): a named group of members that opens the spaces with the "groups" visibility.
 * WARNING: aligned with AccessGroupResource.php
 */
export const accessGroupSchema = z.object({
  cuid: z.string(),
  name: z.string(),
  description: z.string(),
  members_count: z.number().int().optional(),
  spaces_count: z.number().int().optional(),
  // The space groups that the group opens whole (#1422, ADR 0041)
  space_groups_count: z.number().int().optional(),
  space_groups: z.array(z.object({ cuid: z.string(), name: z.string() })).optional(),
  // The entitlement keys that give the group (#1386, ADR 0047): only for those who manage the groups, in a community that may use rules
  entitlement_keys: z.array(z.string()).optional(),
  // Every new member gets the group (#1398, ADR 0083): the setting "New members" writes it
  for_new_members: z.boolean(),
  // The programs that its people can start (#1867), and whether another group can start each one too: only for the people who
  // write the programs
  programs: z
    .array(z.object({ cuid: z.string(), title: z.string(), slug: z.string(), state: programStateSchema, has_another_group: z.boolean() }))
    .optional(),
  created_at: z.string(),
});
export type AccessGroup = z.infer<typeof accessGroupSchema>;

const namedSchema = z.object({ cuid: z.string(), name: z.string() });

/**
 * One reason why a person is in a group (#1452, ADR 0088). The server decides who reads what: a field that the reader may not
 * see is null, and `other` is a reason that they may only know of. WARNING: aligned with AccessReasonFor.php
 */
export const accessReasonSchema = z.object({
  cuid: z.string().nullable(),
  kind: z.enum(['manual', 'invitation', 'invite_link', 'new_member', 'rule', 'other']),
  granted_by: namedSchema.nullable(),
  invite_link: namedSchema.nullable(),
  // The name of the sign-in provider whose account gives the reason
  account: z.string().nullable(),
  starts_at: z.string().nullable(),
  ends_at: z.string().nullable(),
  note: z.string().nullable(),
  // "Remove from the group" ends it
  removable: z.boolean(),
  ended_at: z.string().nullable(),
  ended_by: namedSchema.nullable(),
});
export type AccessReason = z.infer<typeof accessReasonSchema>;

/**
 * A member of a group with the reasons that hold, and the newest ones that ended (at most MAX_ENDED_ACCESS_REASONS). WARNING:
 * aligned with AccessGroupMembershipResource.php
 */
export const accessGroupMemberSchema = authorSchema.extend({
  reasons: z.array(accessReasonSchema),
  ended_reasons: z.array(accessReasonSchema),
  // The end of the access: the latest end of the reasons, null while one has none
  ends_at: z.string().nullable(),
  // The owner and the admins read every space, with or without the group
  reads_every_space: z.boolean(),
});
export type AccessGroupMember = z.infer<typeof accessGroupMemberSchema>;

/**
 * One group of the current member, with their own reasons that hold
 */
export const ownAccessSchema = z.object({
  group: namedSchema,
  // `had`: a length that the person had before, so a second one gave nothing
  state: z.enum(['holds', 'starts', 'ended', 'had']),
  // The start, the end, or the moment when it ended
  at: z.string().nullable(),
  // A reason that holds, or that starts later, came for a number of days: a leave and a new join do not give them again
  once: z.boolean(),
  reasons: z.array(accessReasonSchema),
});
export type OwnAccess = z.infer<typeof ownAccessSchema>;

/**
 * A group that opens a locked space: the reader had it, or it opens for them later. WARNING: aligned with
 * AccessReasonFor::ofLockedSpace()
 */
export type LockedAccess = Pick<OwnAccess, 'group' | 'state' | 'at'>;

/**
 * The entitlement keys of a group, one per line or separated by commas or spaces, as the editor takes them
 */
export function parseEntitlementKeys(text: string): string[] {
  const keys: string[] = [];
  for (const key of text.split(/[\s,]+/)) {
    if (key !== '' && !keys.includes(key)) {
      keys.push(key);
    }
  }
  return keys;
}

/**
 * The first problem of a list of entitlement keys, or null. WARNING: aligned with SetAccessGroupRules.php
 */
export function entitlementKeysError(keys: string[], max: number): string | null {
  if (keys.length > max) {
    return `Use at most ${max} codes`;
  }
  for (const key of keys) {
    if (key.length > MAX_LENGTH_ENTITLEMENT_KEY) {
      return `A code is too long (maximum ${MAX_LENGTH_ENTITLEMENT_KEY} characters)`;
    }
    if (!ENTITLEMENT_KEY_PATTERN.test(key)) {
      return 'A code holds letters, digits, dots, dashes and underscores only';
    }
  }
  return null;
}

/**
 * A space group that an access group opens whole (#1422). WARNING: aligned with SpaceGroupResource.php (the fields
 * that this screen reads)
 */
export const accessGroupSpaceGroupSchema = z.object({
  cuid: z.string(),
  name: z.string(),
  position: z.number().int(),
});
export type AccessGroupSpaceGroup = z.infer<typeof accessGroupSpaceGroupSchema>;

// WARNING: aligned with AccessGroupInputRules.php
export const accessGroupFormSchema = z.object({
  name: z
    .string()
    .trim()
    .min(MIN_LENGTH_ACCESS_GROUP_NAME, {
      error: `Use between ${MIN_LENGTH_ACCESS_GROUP_NAME} and ${MAX_LENGTH_ACCESS_GROUP_NAME} characters`,
    })
    .max(MAX_LENGTH_ACCESS_GROUP_NAME, { error: `The name is too long (maximum ${MAX_LENGTH_ACCESS_GROUP_NAME} characters)` }),
  description: z.string().max(MAX_LENGTH_ACCESS_GROUP_DESCRIPTION, {
    error: `The description is too long (maximum ${MAX_LENGTH_ACCESS_GROUP_DESCRIPTION} characters)`,
  }),
});
export type AccessGroupForm = z.infer<typeof accessGroupFormSchema>;

/**
 * Who to add to a group: exactly one of the user cuid, the username or the email address
 */
export type AccessGroupMemberInput = ({ member: string } | { username: string } | { email: string }) & { ends_at?: string | null };

/**
 * Where the opening of a space comes from (#1422, ADR 0041): a group given to the space itself, or a group given to
 * its space group.
 */
export type AccessSource = 'space' | 'space_group';

export const ACCESS_SOURCE_LABELS: Record<AccessSource, string> = {
  space: 'this space',
  space_group: 'its space group',
};

export interface OpeningAccessGroup {
  cuid: string;
  name: string;
  sources: AccessSource[];
}

/**
 * The access groups that open a space, with where each comes from. `directCuids` are the groups given to the space,
 * `spaceGroupCuid` is its space group. WARNING: aligned with Space::openingAccessGroupIds() (the server decides)
 */
export function openingAccessGroups(groups: AccessGroup[], directCuids: string[], spaceGroupCuid: string): OpeningAccessGroup[] {
  const opening: OpeningAccessGroup[] = [];
  for (const group of groups) {
    const sources: AccessSource[] = [];
    if (directCuids.includes(group.cuid)) {
      sources.push('space');
    }
    if ((group.space_groups ?? []).some((spaceGroup) => spaceGroup.cuid === spaceGroupCuid)) {
      sources.push('space_group');
    }
    if (sources.length > 0) {
      opening.push({ cuid: group.cuid, name: group.name, sources });
    }
  }
  return opening;
}

/**
 * Whether the access groups of a space group open its spaces (the rule "a groups space needs a group", #1422)
 */
export function spaceGroupHasAccessGroups(groups: AccessGroup[], spaceGroupCuid: string): boolean {
  return groups.some((group) => (group.space_groups ?? []).some((spaceGroup) => spaceGroup.cuid === spaceGroupCuid));
}

/**
 * Who gains and who loses a "groups" space when it is saved with another space group (and maybe other groups of its
 * own): the groups that open it after and not before gain it, the groups that opened it before and not after lose it.
 */
export function accessChangeOnMove(
  groups: AccessGroup[],
  before: { directCuids: string[]; spaceGroupCuid: string },
  after: { directCuids: string[]; spaceGroupCuid: string },
): { gain: OpeningAccessGroup[]; lose: OpeningAccessGroup[] } {
  const opened = openingAccessGroups(groups, before.directCuids, before.spaceGroupCuid);
  const opens = openingAccessGroups(groups, after.directCuids, after.spaceGroupCuid);
  return {
    gain: opens.filter((group) => !opened.some((other) => other.cuid === group.cuid)),
    lose: opened.filter((group) => !opens.some((other) => other.cuid === group.cuid)),
  };
}
