import { z } from 'zod';
import { baseEntitySchema } from './base-entity.schema';
import {
  MAX_LENGTH_SPACE_DESCRIPTION,
  MAX_LENGTH_SPACE_EMOJI,
  MAX_LENGTH_SPACE_GROUP_NAME,
  MAX_LENGTH_SPACE_NAME,
  MAX_LENGTH_SPACE_URL,
  MIN_LENGTH_SPACE_GROUP_NAME,
  MIN_LENGTH_SPACE_NAME,
} from '../constants';
import { safeHttpUrl } from '../utils/safe-url.fn';

/**
 * Space groups and spaces (#1173, ADR 0012).
 * WARNING: the enums are aligned with KnowiiSpaceType, KnowiiSpaceVisibility and KnowiiSpacePostingPolicy (back-end)
 */
export const SPACE_TYPES = ['discussion', 'chat', 'pages', 'course', 'resources', 'link', 'events'] as const;
export const spaceTypeSchema = z.enum(SPACE_TYPES);
export type SpaceType = z.infer<typeof spaceTypeSchema>;

export const SPACE_VISIBILITIES = ['public', 'members', 'groups'] as const;
export const spaceVisibilitySchema = z.enum(SPACE_VISIBILITIES);
export type SpaceVisibility = z.infer<typeof spaceVisibilitySchema>;

export const SPACE_POSTING_POLICIES = ['members', 'moderators'] as const;
export const spacePostingPolicySchema = z.enum(SPACE_POSTING_POLICIES);
export type SpacePostingPolicy = z.infer<typeof spacePostingPolicySchema>;

export const SPACE_TYPE_LABELS: Record<SpaceType, { name: string; description: string; emoji: string }> = {
  discussion: { name: 'Discussion', description: 'Posts with comments and reactions', emoji: '💬' },
  chat: { name: 'Chat', description: 'Real-time messages with threads', emoji: '⚡' },
  pages: { name: 'Pages', description: 'Guides and notes, in a fixed order', emoji: '📄' },
  course: { name: 'Course', description: 'Ordered lessons with videos', emoji: '🎓' },
  resources: { name: 'Resources', description: 'Useful links: articles, videos, books, tools', emoji: '🔗' },
  // #1294, ADR 0026: a navigation item that opens a page outside Knowii
  link: { name: 'Link', description: 'Opens a page outside Knowii: website, shop, booking page', emoji: '↗️' },
  // #1513, ADR 0053: dated events with a host, a time zone and a meeting address
  events: { name: 'Events', description: 'Dated events, with a host and a place to meet', emoji: '📅' },
};

export const SPACE_VISIBILITY_LABELS: Record<SpaceVisibility, string> = {
  public: 'Public: anyone can read',
  members: 'Members only',
  // #1241, ADR 0025: the members of the chosen access groups, the owner and the admins
  groups: 'Access groups only',
};

/**
 * Who reads the spaces of a personal community, whatever their visibility: it has one member (#1575)
 */
export const PERSONAL_SPACE_READERS = 'Only you';

/**
 * Who can post in a new space at first. The team plans the events (#1513, ADR 0053); a personal community has one person
 */
export const firstPostingPolicy = (type: SpaceType, personal: boolean): SpacePostingPolicy =>
  type === 'events' && !personal ? 'moderators' : 'members';

export const SPACE_POSTING_POLICY_LABELS: Record<SpacePostingPolicy, string> = {
  members: 'All members can post',
  // The server also lets the owner and the admins post (SpacePolicy::contribute)
  moderators: 'Only the team can post (owner, admins, moderators)',
};

// Letters, digits and markup are not an emoji. WARNING: aligned with SpaceInputRules.php
const NOT_AN_EMOJI_REGEX = /[\p{L}\p{N}<>]/u;

export const spaceGroupFormSchema = z.object({
  name: z
    .string()
    .trim()
    .min(MIN_LENGTH_SPACE_GROUP_NAME, { error: `Use between ${MIN_LENGTH_SPACE_GROUP_NAME} and ${MAX_LENGTH_SPACE_GROUP_NAME} characters` })
    .max(MAX_LENGTH_SPACE_GROUP_NAME, { error: `The name is too long (maximum ${MAX_LENGTH_SPACE_GROUP_NAME} characters)` }),
});
export type SpaceGroupForm = z.infer<typeof spaceGroupFormSchema>;

export const spaceFormSchema = z.object({
  // WARNING: those rules must remain aligned with SpaceInputRules.php
  name: z
    .string()
    .trim()
    .min(MIN_LENGTH_SPACE_NAME, { error: `Use between ${MIN_LENGTH_SPACE_NAME} and ${MAX_LENGTH_SPACE_NAME} characters` })
    .max(MAX_LENGTH_SPACE_NAME, { error: `The name is too long (maximum ${MAX_LENGTH_SPACE_NAME} characters)` }),
  description: z.string().max(MAX_LENGTH_SPACE_DESCRIPTION, {
    error: `The description is too long (maximum ${MAX_LENGTH_SPACE_DESCRIPTION} characters)`,
  }),
  emoji: z
    .string()
    .max(MAX_LENGTH_SPACE_EMOJI, { error: 'Use one emoji' })
    .refine((value) => !NOT_AN_EMOJI_REGEX.test(value), { error: 'Use one emoji, not text' }),
  type: spaceTypeSchema,
  visibility: spaceVisibilitySchema,
  posting_policy: spacePostingPolicySchema,
  space_group_cuid: z.string().min(1, { error: 'Choose a space group' }),
  // Cuids of the access groups of a "groups" space (#1241)
  access_groups: z.array(z.string()),
  // Link spaces only (#1294): the page that the navigation opens. Empty for the other types
  url: z
    .string()
    .trim()
    .max(MAX_LENGTH_SPACE_URL, { error: `The URL is too long (maximum ${MAX_LENGTH_SPACE_URL} characters)` }),
  // What members get by default (#1497): the form of an existing space sets it, a new space has the built-in default
  default_notification_level: z.enum(['all', 'mine']).optional(),
  // A course and a pages space (#1440): whether members comment on the lessons or the pages
  comments_enabled: z.boolean(),
});
export type SpaceForm = z.infer<typeof spaceFormSchema>;

/**
 * What the API accepts to create a space: the URL only for a link space. Without a space group, the space goes to the first one,
 * or to a new one in a community that has none (#1575)
 */
export type SpaceCreateInput = Omit<
  SpaceForm,
  'url' | 'default_notification_level' | 'comments_enabled' | 'space_group_cuid' | 'access_groups'
> & {
  space_group_cuid?: string;
  access_groups?: string[];
  url?: string;
  comments_enabled?: boolean;
};

// A "groups" space needs at least one group (#1241). WARNING: aligned with SpaceAccessGroups.php
// A link space needs an http or https URL (#1294). WARNING: aligned with SpaceInputRules.php
// A group given to the space group of the space counts (#1422, ADR 0041): `spaceGroupHasAccessGroups` tells it
export function createSpaceFormWithGroupsSchema(spaceGroupHasAccessGroups: (spaceGroupCuid: string) => boolean) {
  return spaceFormSchema
    .refine((form) => form.visibility !== 'groups' || form.access_groups.length > 0 || spaceGroupHasAccessGroups(form.space_group_cuid), {
      error: 'Choose at least one access group',
      path: ['access_groups'],
    })
    .refine((form) => form.type !== 'link' || safeHttpUrl(form.url) !== null, {
      error: 'Use an address that starts with http:// or https://',
      path: ['url'],
    });
}

export const spaceFormWithGroupsSchema = createSpaceFormWithGroupsSchema(() => false);

export const spaceSchema = baseEntitySchema.extend({
  name: z.string(),
  slug: z.string(),
  description: z.string(),
  emoji: z.string(),
  type: spaceTypeSchema,
  // Link spaces (#1294): the page that the navigation opens; null for the other types
  url: z.string().nullable().optional(),
  visibility: spaceVisibilitySchema,
  posting_policy: spacePostingPolicySchema,
  // The place in the space group, for the people who manage the spaces only. The server sends the lists in this order
  position: z.number().int().optional(),
  // Chat spaces in the navigation of a member: the messages not read yet (#1185)
  unread_count: z.number().int().optional(),
  // The dot of the navigation (#1476): something new since the last visit. For a member only (absent for a visitor and an outsider)
  has_new: z.boolean().optional(),
  // The level that applies to the member (#1476): none for a link space. For a member only
  notification_level: z.enum(['all', 'mine', 'none']).optional(),
  space_group_cuid: z.string(),
  // The groups that open a "groups" space (#1241)
  access_groups: z.array(z.object({ cuid: z.string(), name: z.string() })).optional(),
  // What the members who did not choose get (#1497): null is the built-in default. For the people who manage the spaces only
  default_notification_level: z.enum(['all', 'mine']).nullable().optional(),
  // Whether members comment on its lessons or pages (#1440). For the people who manage the spaces, and on the page of a lesson
  // for the people who manage the lessons
  comments_enabled: z.boolean().optional(),
  // The members without access see the space with a lock (#1421, ADR 0082). For the people who manage the spaces only
  show_locked: z.boolean().optional(),
  // How many of its lessons or pages are free previews (#1881, ADR 0086). For the people who manage the spaces
  free_previews_count: z.number().int().optional(),
  // A space that the reader reads (#1421, ADR 0082). The server always sends it; a locked entry is a LockedSpace
  locked: z.literal(false).optional(),
});
export type Space = z.infer<typeof spaceSchema>;

/**
 * The locked shape of a space (#1421, ADR 0082): what a member who sees the space locked learns of it, and nothing
 * else. WARNING: aligned with LockedSpaceResource (back-end)
 */
export const lockedSpaceSchema = z.strictObject({
  cuid: z.string(),
  name: z.string(),
  slug: z.string(),
  emoji: z.string(),
  type: spaceTypeSchema,
  space_group_cuid: z.string(),
  locked: z.literal(true),
});
export type LockedSpace = z.infer<typeof lockedSpaceSchema>;

export const spaceGroupSchema = baseEntitySchema.extend({
  name: z.string(),
  // The place in the navigation, for the people who manage the spaces only. The server sends the lists in this order
  position: z.number().int().optional(),
  // Only the spaces that the current user reads
  spaces: z.array(spaceSchema).optional(),
});
export type SpaceGroup = z.infer<typeof spaceGroupSchema>;

/**
 * An entry of the navigation: a space that the reader reads, or the locked shape of a space that the reader sees locked.
 * Tell them apart with `locked === true`
 */
export const navigationSpaceSchema = z.union([lockedSpaceSchema, spaceSchema]);
export type NavigationSpace = z.infer<typeof navigationSpaceSchema>;

/**
 * A space group of the navigation (the `spaceGroups` prop of the community pages, `GET .../space-groups?include=locked`)
 */
export const navigationSpaceGroupSchema = spaceGroupSchema.extend({
  spaces: z.array(navigationSpaceSchema).optional(),
});
export type NavigationSpaceGroup = z.infer<typeof navigationSpaceGroupSchema>;

/**
 * The emoji of a space that the reader sees locked (#1421, design 6.1): the emoji of the space, else the emoji of its type.
 * A link space without an emoji gets none: the emoji of its type says "opens a page outside Knowii", and a locked entry
 * opens the lock page (design 6.1, point 4). Empty: no emoji
 */
export function lockedSpaceEmoji(space: Pick<LockedSpace, 'emoji' | 'type'>): string {
  if (space.emoji !== '') {
    return space.emoji;
  }
  return space.type === 'link' ? '' : SPACE_TYPE_LABELS[space.type].emoji;
}

/**
 * Whether an entry of the navigation is a space that the reader sees locked
 */
export function isLockedSpace(space: NavigationSpace): space is LockedSpace {
  return space.locked === true;
}

export interface SpacePermissions {
  // WARNING: aligned with SpaceController.php
  canManageSpaces: boolean;
  canContribute: boolean;
  canModerate: boolean;
  canReact: boolean;
  // Page spaces (#1179): the owner, the admins and the moderators
  canManagePages: boolean;
}

/**
 * Move an item one step up or down in a list, for keyboard-friendly reordering. Returns a new list.
 */
export function moveItem<T>(items: readonly T[], index: number, direction: -1 | 1): T[] {
  const target = index + direction;
  const copy = [...items];
  if (index < 0 || index >= items.length || target < 0 || target >= items.length) {
    return copy;
  }
  const [item] = copy.splice(index, 1);
  if (item !== undefined) {
    copy.splice(target, 0, item);
  }
  return copy;
}
