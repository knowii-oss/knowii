import { z } from 'zod';
import { baseEntitySchema } from './base-entity.schema';
import {
  ALLOWED_COMMUNITY_NAME_CHARACTERS_REGEX,
  MAX_LENGTH_COMMUNITY_DESCRIPTION,
  MAX_LENGTH_COMMUNITY_NAME,
  MIN_LENGTH_COMMUNITY_NAME,
} from '../constants';
import { authorSchema } from './post.schema';
import { moderationGroundSchema } from './report.schema';
import { slugSchema } from './slug.schema';

const communityVisibilitySchema = z.enum(['personal', 'private', 'public'], {
  error: 'Choose the visibility of the community',
});
export type CommunityVisibility = z.infer<typeof communityVisibilitySchema>;

/**
 * Who can join a shared community (#1486): by invitation (the default) or open: anyone with an account joins by themselves.
 * WARNING: aligned with KnowiiCommunityJoinPolicy (back-end)
 */
export const communityJoinPolicySchema = z.enum(['invitation', 'open']);
export type CommunityJoinPolicy = z.infer<typeof communityJoinPolicySchema>;

/**
 * What "open" means, said once, in the settings of the community (#1486)
 */
export const COMMUNITY_OPEN_JOIN_DESCRIPTION = 'Anyone with an account can join this community and read its members-only spaces.';

export const communityVisibilityOptions: Array<{ name: string; visibility: CommunityVisibility }> = [
  { name: 'Personal', visibility: 'personal' },
  { name: 'Private', visibility: 'private' },
  { name: 'Public', visibility: 'public' },
];

/**
 * What each visibility means, for the details page and the settings of a community (#1135, #1500). The visibility of a
 * space decides who reads it (ADR 0044) and the join policy decides who joins (#1486): the visibility of a shared community
 * marks it for a list of public communities, and a public and open one shows its name and "Join" at each page for its members (#1910).
 */
export const COMMUNITY_VISIBILITY_DESCRIPTIONS: Record<CommunityVisibility, string> = {
  personal: 'Only you. A place for your own notes and resources.',
  private: 'Not shown in a list of communities. Each space says who can read it, and "Who can join" says how people join.',
  public:
    'For a list of public communities, which comes later. When "Who can join" is "Open", a link to the community also shows its name and "Join" to anyone with an account. Each space says who can read it.',
};

/**
 * The description that a person reads: a personal community says what it is for and who sees it until its owner writes one (#1575)
 */
export const communityDescription = ({ description, visibility }: { description: string; visibility: CommunityVisibility }): string =>
  visibility === 'personal' && !description ? COMMUNITY_VISIBILITY_DESCRIPTIONS.personal : description;

export const newCommunitySchema = z.object({
  // WARNING: those rules must remain aligned with those in CreateCommunity.php
  name: z
    .string()
    .min(MIN_LENGTH_COMMUNITY_NAME, {
      error: `Use between ${MIN_LENGTH_COMMUNITY_NAME} and ${MAX_LENGTH_COMMUNITY_NAME} characters`,
    })
    .max(MAX_LENGTH_COMMUNITY_NAME, { error: `The name is too long (maximum ${MAX_LENGTH_COMMUNITY_NAME} characters)` })
    .regex(new RegExp(ALLOWED_COMMUNITY_NAME_CHARACTERS_REGEX), {
      error: 'Use only letters, numbers, spaces, hyphens, apostrophes and the sign @',
    }),
  description: z.string().max(MAX_LENGTH_COMMUNITY_DESCRIPTION, {
    error: `Your description is too long (maximum ${MAX_LENGTH_COMMUNITY_DESCRIPTION} characters)`,
  }),
  visibility: communityVisibilitySchema,
});

export type NewCommunity = z.infer<typeof newCommunitySchema>;

/**
 * What a new shared community is on an instance where nobody can choose it (#1910): its first plan has no private community. It names no
 * plan, because each account can open the dialog. WARNING: aligned with PlanGate::newCommunity()
 */
export const OPEN_COMMUNITY = { visibility: 'public', join_policy: 'open' } as const;
export type NewSharedCommunity = typeof OPEN_COMMUNITY;

/**
 * The rights that the owner and the admins switch for the moderators of a community (#1240, ADR 0017).
 * WARNING: aligned with KnowiiModeratorPermission (back-end)
 */
export const MODERATOR_PERMISSIONS = ['manage_spaces', 'manage_members', 'pin_posts', 'delete_content'] as const;
export type ModeratorPermission = (typeof MODERATOR_PERMISSIONS)[number];

/**
 * The words of each right. An instance without programs names none (#1908): `useFeature('programs')`
 */
export const moderatorPermissionLabels = (hasPrograms: boolean): Record<ModeratorPermission, { name: string; description: string }> => ({
  manage_spaces: {
    name: 'Manage spaces',
    description: hasPrograms
      ? 'Create, edit, move and delete space groups, spaces and programs'
      : 'Create, edit, move and delete space groups and spaces',
  },
  manage_members: { name: 'Manage members', description: 'Invite members, change roles below their own, remove members' },
  pin_posts: { name: 'Pin posts', description: 'Pin and unpin posts at the top of a space' },
  delete_content: { name: 'Delete content', description: 'Delete the posts and comments of other members' },
});

export const moderatorPermissionsSchema = z.object({
  manage_spaces: z.boolean(),
  manage_members: z.boolean(),
  pin_posts: z.boolean(),
  delete_content: z.boolean(),
});
export type ModeratorPermissions = z.infer<typeof moderatorPermissionsSchema>;

export const communitySchema = baseEntitySchema
  .extend(newCommunitySchema.shape)
  .extend(slugSchema.shape)
  // member_count: only where the server counts the members (community page, details page, GET community, #1135)
  .extend({
    // Members only: a visitor or an outsider reads the public spaces and gets no moderator rights, no member count and no
    // direct message setting (#1387, ADR 0044)
    moderator_permissions: moderatorPermissionsSchema.optional(),
    member_count: z.number().int().optional(),
    // Who can join (#1486): known to the page and to the API clients, for a member and for someone who is not one
    join_policy: communityJoinPolicySchema.optional(),
    // The community has no free place (#1910). Only when it is true, and only for a person who could join it else
    is_full: z.literal(true).optional(),
    // Until when nobody new can join by themselves (#1910). Only during a pause: for a person who could join it else, in the place of
    // `is_full`, and for the people who can end the pause
    joins_paused_until: z.string().optional(),
    // Search engines may index the public spaces (#1487): for the members only, never part of the public shape
    indexing_enabled: z.boolean().optional(),
    // Whether the current user belongs to the community (#1187): false for a visitor or an outsider
    is_member: z.boolean().optional(),
    // Direct messages (#1186): whether members can write them; what the member did not read (community pages only)
    direct_messages_enabled: z.boolean().optional(),
    unread_direct_messages: z.number().int().optional(),
    // The navigation shows "Programs" (#1862): pages of the community only. A program is published, or the member writes them
    shows_programs: z.boolean().optional(),
    // The open reports that the member may decide on (#1394): pages of the community, for the people who read the queue only
    open_moderation_cases: z.number().int().optional(),
    // The entry "Lesson comments" of the navigation, with the threads that wait for an answer (#1440): for the people who manage a
    // course or a pages space where the comments are on or where some are
    lesson_comments_waiting: z.number().int().optional(),
    // What each rule of a removal forbids, in the words that the author reads (#1480): for the same people. The server gives
    // them, so that no client keeps a copy
    moderation_rules: z.record(moderationGroundSchema, z.string()).optional(),
    // The owner, and whether the owner also runs the platform (#1394): members only, on the pages of the community. The report
    // dialog says that the team cannot decide on the content of the owner
    owner: authorSchema.optional(),
    owner_runs_platform: z.boolean().optional(),
  });

export type Community = z.infer<typeof communitySchema>;

/**
 * The kind of page that a signed-in person who is not a member may not read (#1561): a space (or a post, a page, a
 * resource of it), a page of the community itself (its home, its details, the page of a member), any page for the members of a
 * public and open community (#1910), or the address of a program of an open community (#1883).
 * WARNING: aligned with KnowiiNoAccessKind (back-end)
 */
export type NoAccessKind = 'space' | 'community' | 'open' | 'program';

/**
 * The open question of the owner to a member: "Do you want to become the owner?" (#1910, ADR 0035). For these two people only.
 * WARNING: aligned with OwnershipOfferResource.php
 */
export const ownershipOfferSchema = z.object({
  // An answer sends it: it is never for a newer question
  cuid: z.string(),
  owner: authorSchema,
  member: authorSchema,
  // The owner read that they can become a member, when the team has no free place at the yes. Else they become an admin
  accept_member_role: z.boolean(),
  created_at: z.string(),
  ends_at: z.string(),
  // For the member who is asked only: why they cannot say yes now (null: they can), and the most communities that they can own (null: no limit)
  refusal: z.string().nullable().optional(),
  owned_max: z.number().int().nullable().optional(),
});
export type OwnershipOffer = z.infer<typeof ownershipOfferSchema>;

/**
 * How the last question of the owner ended, for their settings: a no, or no answer. `member` is null when this person deleted the account.
 * WARNING: aligned with CommunityController::endedOwnershipOffer()
 */
export interface EndedOwnershipOffer {
  member: string | null;
  said_no: boolean;
}

/**
 * What a person who is not a member reads of an open community at its door (#1910, #1883): what "Join" needs, and nothing else.
 * No description: without a public page, the managers wrote it for the members.
 * WARNING: aligned with NoAccessException::joinShape()
 */
export type JoinableCommunity = Pick<Community, 'cuid' | 'name' | 'slug' | 'is_full' | 'joins_paused_until'> & { join_policy: 'open' };

/**
 * The props of the page without access (Pages/Communities/NoAccess.tsx, #1561).
 * WARNING: aligned with NoAccessException.php
 */
export type NoAccessPageProps =
  | {
      kind: Exclude<NoAccessKind, 'open' | 'program'>;
      /**
       * The public shape of the community, only when this person may see its public page. Null otherwise: the page then
       * names nothing of the community.
       */
      community: Community | null;
    }
  | { kind: 'open' | 'program'; community: JoinableCommunity };

/**
 * What the home of a community offers first to a person who can do it (#1575). WARNING: aligned with KnowiiCommunityNextStep
 * (back-end)
 */
export type CommunityNextStep = 'first_space' | 'invite';

export interface CommunityPermissions {
  // WARNING: The props defined here must remain aligned with the props defined in CommunityController.php
  canManageCommunity: boolean;
  canManageSpaces: boolean;
  canManageModeratorPermissions: boolean;
  // Owner and admins change who can join (#1486)
  canManageJoinPolicy?: boolean;
  // Owner and admins of a shared community choose what every new member gets (#1398, ADR 0083)
  canManageOnboarding?: boolean;
  // Owner and admins manage the invite links of a shared community (#1391, ADR 0062)
  canManageInviteLinks?: boolean;
  // Owner and admins see how much the files take (#1909)
  canViewStorage?: boolean;
  // Owner and admins read the plan of a shared community (#1910). For everybody else, and without plans, the key is not there
  canViewPlan?: boolean;
  // Owner and admins let search engines index the public spaces (#1487)
  canManageIndexing?: boolean;
  canUpdateCommunity: boolean;
  canDeleteCommunity: boolean;
  // The owner of a shared community gives it to a member (#1339)
  canTransferOwnership?: boolean;

  canAddCommunityMembers: boolean;
  canUpdateCommunityMembers: boolean;
  canRemoveCommunityMembers: boolean;
  // A removal because of what the member wrote or their profile (#1394): the people who decide on reports. Given on
  // the page of the settings only, which has the dialog
  canRemoveMembersForContent?: boolean;

  // Access groups (#1241)
  canManageAccessGroups: boolean;
  canManageAccessGroupMembers: boolean;
  canViewAccessGroups: boolean;
  // Owner and admins of a community that the instance lists give a group by entitlement keys (#1386, ADR 0047)
  canManageEntitlementRules?: boolean;

  // Member tags (#1389, ADR 0060): the owner and the admins define them, the people who manage members put them on
  // members and see every tag
  canManageMemberTags: boolean;
  canAssignMemberTags: boolean;
  canViewMemberTags: boolean;
}
