import type { LegalPageSlug } from '../../constants';
import type { UnseenLine } from '../comment.schema';
import type { DateTime } from '../date-time.intf';
import type { InstanceFeature } from '../instance-feature.schema';
import type { Nullable } from '../nullable.intf';
import type { SocialMediaLinkProperty } from '../social-media-link.schema';
import type { ToastAction } from '../toast.intf';
import type { CurrentUser, UserProfile } from '../user.schema';

export interface Auth {
  user: Nullable<CurrentUser>;
}

export type InertiaSharedProps<T = NonNullable<unknown>> = T & {
  jetstream: {
    canManageTwoFactorAuthentication: boolean;
    canUpdatePassword: boolean;
    canUpdateProfileInformation: boolean;
    flash: {
      banner?: string;
      bannerStyle?: 'success' | 'danger' | 'info';
      /**
       * The banner stays until the person closes it (#1396): a long message that they read at their own speed
       */
      bannerSticky?: boolean;
      /**
       * A link under the banner (#1795), for example to the setting that the message names
       */
      bannerAction?: ToastAction;
      [key: string]: string | boolean | ToastAction | undefined;
    };
    hasAccountDeletionFeatures: boolean;
    hasApiFeatures: boolean;
    hasTermsAndPrivacyPolicyFeature: boolean;
    managesProfilePhotos: boolean;
    hasEmailVerification: boolean;
  };
  auth: Auth;
  /**
   * The communities of the signed-in member (#1484): the bell names the community of a notification when there are several
   */
  communityCount?: number;
  /**
   * The person started a program (#1868): the user menu has "Your programs"
   */
  hasPrograms?: boolean;
  /**
   * The "Catch up" card (#1476): the date of the last visit when it was 7 days old or more, else null
   */
  catchUp?: { since: string } | null;
  /**
   * The lines about the page of a post, a resource or an event, and about the first page of its comments, that the member did
   * not see yet (#1393, #1853). WARNING: aligned with App\Support\UnseenOnPage (back-end). NotificationsProvider marks them as
   * seen when the tab is visible
   */
  unseenNotifications?: UnseenLine[];
  // FIXME improve types
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  errorBags: any;
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  errors: any;
  userProfile: UserProfile;
  /**
   * The newsletter form of the footer (#938): it shows only when the instance configures a list
   */
  newsletter?: { enabled: boolean; turnstileSiteKey: string | null };
  /**
   * Sign in with an OpenID Connect provider (#1385): null when the instance has none, so that no page shows a button.
   * `error` and `status` come from the callback, for one request
   */
  oidc?: OpenIdConnectPageProp | null;
  /**
   * The values of this instance (#1653): the contact address, the publisher, the footer and the social links
   */
  instance?: InstancePageProp;
  /**
   * The legal pages that this instance has a text for (#1653), in the order of LEGAL_PAGE_SLUGS. Another page answers 404,
   * so nothing links to it. Without the prop no text exists: no link, and no sentence that names a text.
   */
  legalPages?: LegalPageSlug[];
  /**
   * The features that this instance has (#1908, ADR 0087), the same list as `GET /features`. `useFeature()` reads it. Without
   * the prop there is none.
   */
  features?: InstanceFeature[];
  /**
   * The page view of the statistics (#1316, ADR 0064): null when the instance sets none, and at an address that holds a
   * link token or a signature. apps/knowii/src/statistics.ts sends it
   */
  statistics?: StatisticsPageProp | null;
};

/**
 * Where a page sends its page view (App\Support\Analytics::pageProp()): the event address of the proxy, the site, and the
 * address of the page view, which the server cleans (the origin and the path, and of the query only the campaign keys)
 */
export interface StatisticsPageProp {
  endpoint: string;
  domain: string;
  url: string;
}

/**
 * The values of one instance that the pages show (#1653, ADR 0055). They come from the configuration of the server
 * (App\Support\InstanceValues::pageProp()), never from the code. An empty or null value hides what it feeds.
 */
export interface InstancePageProp {
  /**
   * The name of the operator: who runs this platform. Empty when the instance gives none
   */
  operator: string;
  /**
   * The public contact address of the operator. Empty when the instance gives none
   */
  contactEmail: string;
  /**
   * The name of the publisher, for the line "© <year> <name>." of the footer
   */
  publisher: string | null;
  /**
   * The text after the "©" text of the footer
   */
  footerNote: string | null;
  /**
   * The extra links of the footer, in their order
   */
  footerLinks: { label: string; href: string }[];
  /**
   * The icon links of the footer, in their order
   */
  socialLinks: { property: SocialMediaLinkProperty; href: string }[];
}

export interface OpenIdConnectPageProp {
  label: string;
  error: string | null;
  status: string | null;
}

/**
 * How an account proves a sensitive action (ADR 0078). WARNING: aligned with App\Support\ActionProof (back-end). `password`:
 * the password confirmed a short time ago. `sign_in`: no password, a new sign-in at the provider of the site. `sign_in_link`:
 * no password and no provider account, a new sign-in link of the address of the account.
 */
export type ActionProofKind = 'password' | 'sign_in' | 'sign_in_link';

/**
 * The prop `actionProof` of the pages that hold a sensitive action (the profile, the API tokens)
 */
export interface ActionProofState {
  kind: ActionProofKind;
  /**
   * The label of the provider of the site (the text of its sign-in button), null without a provider
   */
  label: string | null;
  /**
   * Until when the proof of this session holds (ISO 8601), null without a valid proof
   */
  proved_until: string | null;
  /**
   * For one request: the reason of a refused proof, or the words after a sign-in link was sent
   */
  error: string | null;
  status: string | null;
}

/**
 * How an account proves that it wants to be deleted (#1521, ADR 0052). WARNING: aligned with KnowiiAccountDeletionProof
 * (back-end). `password`: the password. `sign_in`: no password, a new sign-in at the provider of the site. `unavailable`:
 * no password and no way to make the proof (the member writes to the operator of the site).
 */
export type AccountDeletionProof = 'password' | 'sign_in' | 'unavailable';

/**
 * The prop `accountDeletion` of the profile page (#1521)
 */
export interface AccountDeletionState {
  proof: AccountDeletionProof;
  /**
   * The label of the provider of the site (the text of its sign-in button), null without a provider
   */
  label: string | null;
  /**
   * Until when the new sign-in lets the member delete the account (ISO 8601), null without a valid proof
   */
  confirmed_until: string | null;
  /**
   * Whether the deletion asks for the code of two-factor authentication
   */
  two_factor: boolean;
  /**
   * For one request, after the return from the provider: the time until which the proof holds, or the reason of a refusal
   */
  status: string | null;
  error: string | null;
  /**
   * For one request: the choice of the box "Also delete my posts, comments and messages" that went with the proof
   */
  delete_content: boolean | null;
  /**
   * For one request: the answer about the replays that went with the proof (#1941)
   */
  replays: ReplaysOfAccount | null;
}

/**
 * What happens with the replays that show a person who deletes their account (#1941, ADR 0104). WARNING: aligned with KnowiiReplaysOfAccount
 */
export type ReplaysOfAccount = 'take_out' | 'leave';

/**
 * A shared community that goes with the account (#1910), in the prop `ownedCommunities` of the profile page. WARNING: aligned with
 * OwnedCommunities::listOf() (back-end)
 */
export interface OwnedCommunity {
  cuid: string;
  name: string;
  slug: string;
  /**
   * With the owner: 1 for a community where nobody else is
   */
  member_count: number;
  /**
   * The name of the member who can still say yes to become the owner, or null
   */
  asked: string | null;
}

/**
 * A provider account that the member connected (#1385): never the identifier at the provider
 */
export interface ConnectedAccount {
  cuid: string;
  issuer: string;
  label: string;
  /**
   * Whether this is the provider of the instance (the one that the sign-in page offers)
   */
  current: boolean;
  linked_at: string;
  last_used_at: string | null;
}

/**
 * What the sign-in provider says that the member owns (#1386, ADR 0047): the keys that were stored at the last read and the
 * date of that read. Only when the instance reads entitlements and the member connected the provider account.
 */
export interface AccountEntitlements {
  keys: string[];
  checked_at: string | null;
}

export interface Session {
  id: number;
  ip_address: string;
  is_current_device: boolean;
  agent: {
    is_desktop: boolean;
    platform: string;
    browser: string;
  };
  last_active: DateTime;
}

export interface ApiToken {
  id: number;
  name: string;
  abilities: string[];
  last_used_ago: Nullable<DateTime>;
  created_at: DateTime;
  updated_at: DateTime;
}

// FIXME use or get rid of
export interface Role {
  description: string;
  key: string;
  name: string;
  permissions: Permission[];
}

/**
 * The abilities of API tokens (ADR 0022, #689). WARNING: aligned with JetstreamServiceProvider.php
 */
export const API_TOKEN_PERMISSIONS = [
  'user:read',
  'user:write',
  'account:delete',
  'communities:read',
  'communities:write',
  'communities:delete',
  'posts:read',
  'posts:write',
  'chat:read',
  'chat:write',
  'messages:read',
  'messages:write',
  'notifications:read',
  'notifications:write',
  'pages:read',
  'pages:write',
  'resources:read',
  'resources:write',
  'resources:create',
  'events:read',
  'events:write',
  'rooms:join',
  'rooms:run',
  'event-answers:read',
  'programs:read',
  'programs:write',
  'groups:read',
  'groups:write',
  'member-tags:read',
  'member-tags:write',
  'invitations:read',
  'invitations:write',
  'invite-links:read',
  'invite-links:write',
  'reports:read',
  'reports:write',
  'moderation:read',
  'moderation:write',
  'identities:read',
  'identities:write',
  'entitlements:read',
  'instance:read',
  'instance:write',
] as const;
export type Permission = (typeof API_TOKEN_PERMISSIONS)[number];

export const API_TOKEN_PERMISSION_LABELS: Record<Permission, string> = {
  'user:read': 'Read your account',
  'user:write': 'Change your account (picture)',
  'account:delete': 'Delete your account',
  'communities:read': 'Read communities, spaces and members',
  'communities:write': 'Manage communities, spaces and members',
  'communities:delete': 'Delete a community that you own',
  'posts:read': 'Read posts, comments and reactions',
  'posts:write': 'Write posts, comments and reactions, upload images',
  'chat:read': 'Read chat messages and threads',
  'chat:write': 'Write chat messages and react to them',
  'messages:read': 'Read your direct messages',
  'messages:write': 'Write direct messages and react to them',
  'notifications:read': 'Read your notifications',
  'notifications:write': 'Mark your notifications as seen or read',
  'pages:read': 'Read the pages of page spaces',
  'pages:write': 'Manage the pages of page spaces',
  'resources:read': 'Read resources and their comments',
  'resources:write': 'Add resources, comment and react on them',
  'resources:create': 'Add resources only',
  'events:read': 'Read the events of events spaces',
  'events:write': 'Create, change, cancel and delete events',
  'rooms:join': 'Join live rooms as you, by your name',
  'rooms:run': 'Open and end live rooms, mute and remove people',
  'event-answers:read': 'Read the answers to the events that you host or manage',
  'programs:read': 'Read the programs of a community',
  'programs:write': 'Create, change, publish and delete programs',
  'groups:read': 'Read access groups and their members',
  'groups:write': 'Manage access groups and their members',
  'member-tags:read': 'Read member tags and the members who have them',
  'member-tags:write': 'Manage member tags and put them on members',
  'invitations:read': 'Read the imports of invitations and their rows, with the email addresses',
  'invitations:write': 'Invite many people from a file',
  'invite-links:read': 'Read the invite links of a community and who joined through them',
  'invite-links:write': 'Create, change and delete the invite links of a community',
  'reports:read': 'Read the reports that you sent, their results, and the decisions about your content',
  'reports:write': 'Report content and withdraw your reports',
  'moderation:read': 'Read the reports of the communities that you moderate',
  'moderation:write': 'Decide on the reports of the communities that you moderate',
  'identities:read': 'Read the provider accounts that you connected',
  'identities:write': 'Disconnect the provider accounts that you connected',
  'entitlements:read': 'Read what your connected account gives access to',
  'instance:read': 'Read the plans of every community, as an administrator of this instance',
  'instance:write': 'Give and end the plans of communities, as an administrator of this instance',
};

/**
 * One sentence under the label of an ability that needs a warning (#1492). Shown as its own choice on the token screen.
 */
export const API_TOKEN_PERMISSION_DESCRIPTIONS: Partial<Record<Permission, string>> = {
  'account:delete': 'Lets this token delete your account for good, with your password. It cannot be undone.',
  'communities:delete':
    'Lets this token delete a community that you own for good, with the content of every member, when it gives the name of the community. It cannot be undone.',
};

/**
 * The lifetimes of a new token, in days, or never (#1267). WARNING: aligned with Constants::API_TOKEN_EXPIRY_CHOICES
 */
export const API_TOKEN_EXPIRY_CHOICES = ['30', '90', '365', 'never'] as const;
export type ApiTokenExpiry = (typeof API_TOKEN_EXPIRY_CHOICES)[number];
export const API_TOKEN_DEFAULT_EXPIRY: ApiTokenExpiry = '90';
export const API_TOKEN_EXPIRY_LABELS: Record<ApiTokenExpiry, string> = {
  '30': '30 days',
  '90': '90 days',
  '365': '1 year',
  never: 'Never',
};

/**
 * A personal access token as Jetstream lists it (API/Index)
 */
export interface ApiToken {
  id: number;
  name: string;
  abilities: string[];
  last_used_ago: string | null;
  created_at: string;
  expires_at: string | null;
}
