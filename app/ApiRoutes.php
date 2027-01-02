<?php

namespace App;

/**
 * Centralized definition of the server-side API paths.
 *
 * The relative path constants (e.g. {@see self::COMMUNITY}) are used directly in
 * routes/api.php, inside the {@see self::VERSION} prefix group. Tests (and any
 * other consumer that needs a full, client-facing URL) build paths with
 * {@see self::path()}, which prefixes {@see self::BASE_PATH} and substitutes the
 * route parameters.
 *
 * Goal: avoid hardcoded API path strings across the codebase.
 */
final class ApiRoutes
{
    /**
     * The API version prefix. The outer `api` prefix is added by Laravel's
     * routing configuration (see bootstrap/app.php).
     */
    public const VERSION = 'v1';

    /**
     * The full base path as seen by clients and tests, e.g. `api/v1`.
     */
    public const BASE_PATH = 'api/'.self::VERSION;

    // Route parameter names (must match the route-model-binding variables used
    // by the API controllers).
    public const PARAM_COMMUNITY = 'community';

    public const PARAM_SPACE_GROUP = 'spaceGroup';

    public const PARAM_SPACE = 'space';

    // The space of a lock screen (#1421, ADR 0082): only the lock screen routes name it
    public const PARAM_LOCKED_SPACE = 'lockedSpace';

    public const PARAM_POST = 'post';

    public const PARAM_PAGE = 'page';

    // A free preview (#1881, ADR 0086): each other page answers as one that does not exist (PreviewAccess)
    public const PARAM_PREVIEW_PAGE = 'previewPage';

    public const PARAM_MESSAGE = 'message';

    // Direct messages (#1186): named after Community::conversations() for the scoped binding
    public const PARAM_CONVERSATION = 'conversation';

    public const PARAM_USER_CUID = 'userCuid';

    public const PARAM_COMMENT = 'comment';

    // Named after Space::resources() for the scoped binding
    public const PARAM_RESOURCE = 'resource';

    public const PARAM_RESOURCE_COMMENT = 'comment';

    // Course materials (#1336): named after Space::materials() for the scoped binding
    public const PARAM_MATERIAL = 'material';

    // Events of an events space (#1513): named after Space::events() for the scoped binding
    public const PARAM_EVENT = 'event';

    // The user cuid of a member (#1242)
    public const PARAM_MEMBER = 'member';

    // A report of the current member (#1394, ADR 0081): its cuid
    public const PARAM_REPORT = 'report';

    public const PARAM_REPLAY_REQUEST = 'replayRequest';

    // A moderation case of the queue of the team (#1394): named after Community::moderationCases() for the scoped binding
    public const PARAM_MODERATION_CASE = 'moderationCase';

    // Named after Community::communityInvitations() for the scoped binding
    public const PARAM_INVITATION = 'communityInvitation';

    // Named after Community::invitationImports() for the scoped binding (#1390)
    public const PARAM_INVITATION_IMPORT = 'invitationImport';

    // Named after Community::accessGroups() for the scoped binding (#1241)
    public const PARAM_ACCESS_GROUP = 'accessGroup';

    public const PARAM_ACCESS_GRANT = 'accessGrant';

    // Named after Community::planGrants() for the scoped binding (#1910)
    public const PARAM_PLAN_GRANT = 'planGrant';

    // Named after Community::memberTags() for the scoped binding (#1389)
    public const PARAM_MEMBER_TAG = 'memberTag';

    // Named after Community::programs() for the scoped binding (#1861)
    public const PARAM_PROGRAM = 'program';

    // The cuid of a course for a program (#1863): not a bound space, its answer is the one of ProgramTargets
    public const PARAM_COURSE = 'course';

    // The explicit binding of CohortAccess (#2062)
    public const PARAM_COHORT = 'cohort';

    public const PARAM_PROGRAM_STAGE = 'stage';

    public const PARAM_PROGRAM_STEP = 'step';

    // Named after Community::inviteLinks() for the scoped binding (#1391)
    public const PARAM_INVITE_LINK = 'inviteLink';

    // The token of an invite link, in the path of the routes of the person who opens it (#1391)
    public const PARAM_INVITE_LINK_TOKEN = 'inviteLinkToken';

    // Named after the route parameter of the notification routes
    public const PARAM_NOTIFICATION = 'notification';

    // The cuid of a connected provider account, in the path of the identity routes (#1385)
    public const PARAM_IDENTITY_CUID = 'identityCuid';

    // Paths relative to the version prefix, used in routes/api.php.
    public const USER = 'user';

    // The avatar of the current user (#109)
    public const USER_AVATAR = 'user/avatar';

    // Show or hide when the current user is online (#1187)
    public const USER_ONLINE_STATUS = 'user/online-status';

    // Show or hide the current user in the member list of their communities (#1466)
    public const USER_MEMBER_LIST = 'user/member-list';

    // The open "Getting started" cards of the current user (#1398, ADR 0083)
    public const USER_GETTING_STARTED = 'user/getting-started';

    // The time zone and the notification choices of the current user (#1476, ADR 0048)
    public const USER_TIME_ZONE = 'user/time-zone';

    public const USER_NOTIFICATION_SETTINGS = 'user/notification-settings';

    // The members the current user blocked (#1186)
    public const USER_BLOCKS = 'user/blocks';

    // The emoji that the current member reacts with most (#1204)
    public const USER_FREQUENT_EMOJI = 'user/frequent-emoji';

    public const USER_BLOCK = self::USER_BLOCKS.'/{'.self::PARAM_USER_CUID.'}';

    // The recordings that the current user said yes to, by the event (#1941, ADR 0104)
    public const USER_RECORDINGS = 'user/recordings';

    public const USER_RECORDING = self::USER_RECORDINGS.'/{'.self::PARAM_EVENT.'}';

    // "I am in this replay and did not agree" (#1941)
    public const USER_RECORDING_REQUESTS = self::USER_RECORDING.'/requests';

    // The OpenID Connect provider accounts that the current user connected (#1385, ADR 0045)
    public const USER_IDENTITIES = 'user/identities';

    public const USER_IDENTITY = self::USER_IDENTITIES.'/{'.self::PARAM_IDENTITY_CUID.'}';

    // A change of the email address that waits for its confirmation (#1706, ADR 0058): cancel it, or send its link again
    public const USER_EMAIL_CHANGE = 'user/email-change';

    public const USER_EMAIL_CHANGE_RESEND = 'user/email-change/resend';

    // The entitlement keys of the current user at the sign-in provider (#1386, ADR 0047)
    public const USER_ENTITLEMENTS = 'user/entitlements';

    // "Your events" (#1515, ADR 0053): the events that the current member answered Yes or Replay only, and the ones they host
    public const USER_EVENTS = 'user/events';

    // "Your programs" (#1868): what the member started, in all their communities
    public const USER_PROGRAMS = 'user/programs';

    // "Your cohorts" (#2063): the ones that the member is in or hosts, and the kept places without an answer, in all their communities
    public const USER_COHORTS = 'user/cohorts';

    // The reports that the current member sent, in all their communities (#1394, ADR 0081)
    public const USER_REPORTS = 'user/reports';

    // The decisions of the team of a community about the content or the membership of the current member (#1394, slice R2b)
    public const USER_MODERATION_DECISIONS = 'user/moderation-decisions';

    public const AUTH_LOGIN = 'auth/login';

    public const PING = 'ping';

    // The features of this instance (#1908, ADR 0087): public
    public const FEATURES = 'features';

    public const NEWSLETTER = 'newsletter';

    public const USERS_IS_USERNAME_AVAILABLE = 'users/is-username-available';

    public const COMMUNITIES = 'communities';

    public const COMMUNITY = self::COMMUNITIES.'/{'.self::PARAM_COMMUNITY.'}';

    // Whether a shared community can take a name (#1136)
    public const COMMUNITIES_IS_NAME_AVAILABLE = self::COMMUNITIES.'/is-name-available';

    // The rights of the moderators (#1240)
    public const COMMUNITY_MODERATOR_PERMISSIONS = self::COMMUNITY.'/moderator-permissions';

    // Who can join the community (#1486): by invitation or open
    public const COMMUNITY_JOIN_POLICY = self::COMMUNITY.'/join-policy';

    // Nobody new can join for some days (#1910)
    public const COMMUNITY_JOIN_PAUSE = self::COMMUNITY.'/join-pause';

    // The setting "New members" (#1398, ADR 0083): the access groups of every new member and the landing space
    public const COMMUNITY_ONBOARDING = self::COMMUNITY.'/onboarding';

    // How much the files of the community take (#1909, ADR 0089): the owner and the admins
    public const COMMUNITY_STORAGE = self::COMMUNITY.'/storage';

    // The plan of the community, and how much it uses (#1910, ADR 0090): the owner and the admins
    public const COMMUNITY_PLAN = self::COMMUNITY.'/plan';

    // The "Getting started" card of the current member in the community (#1398, ADR 0083)
    public const COMMUNITY_GETTING_STARTED = self::COMMUNITY.'/getting-started';

    // Search engines may index the public spaces of the community (#1487)
    public const COMMUNITY_INDEXING = self::COMMUNITY.'/indexing';

    // The owner asks a member to become the owner (#1339, #1910), and the yes of this member
    public const COMMUNITY_OWNERSHIP_OFFER = self::COMMUNITY.'/ownership-offer';

    public const COMMUNITY_OWNERSHIP_OFFER_ACCEPTANCE = self::COMMUNITY_OWNERSHIP_OFFER.'/acceptance';

    // The newest posts of the public discussion spaces, for the public page of the community (#1485)
    public const COMMUNITY_NEWEST_POSTS = self::COMMUNITY.'/newest-posts';

    public const COMMUNITY_SPACE_GROUPS = self::COMMUNITY.'/space-groups';

    public const COMMUNITY_SPACE_GROUPS_REORDER = self::COMMUNITY_SPACE_GROUPS.'/reorder';

    public const COMMUNITY_SPACE_GROUP = self::COMMUNITY_SPACE_GROUPS.'/{'.self::PARAM_SPACE_GROUP.'}';

    public const COMMUNITY_SPACE_GROUP_SPACES_REORDER = self::COMMUNITY_SPACE_GROUP.'/spaces/reorder';

    public const COMMUNITY_SPACES = self::COMMUNITY.'/spaces';

    public const COMMUNITY_SPACE = self::COMMUNITY_SPACES.'/{'.self::PARAM_SPACE.'}';

    // The lock screen of a space (#1421, ADR 0082): the only routes with {lockedSpace}, whose binding
    // (SpaceAccess::bindLocked) also lets in a member who sees the space locked
    public const COMMUNITY_SPACE_LOCK_SCREEN = self::COMMUNITY_SPACES.'/{'.self::PARAM_LOCKED_SPACE.'}/lock-screen';

    // Resources of a resources space (ADR 0015)
    public const COMMUNITY_SPACE_RESOURCES = self::COMMUNITY_SPACE.'/resources';

    public const COMMUNITY_SPACE_RESOURCE = self::COMMUNITY_SPACE_RESOURCES.'/{'.self::PARAM_RESOURCE.'}';

    public const COMMUNITY_SPACE_RESOURCE_COMMENTS = self::COMMUNITY_SPACE_RESOURCE.'/comments';

    public const COMMUNITY_SPACE_RESOURCE_CAPTURE = self::COMMUNITY_SPACE_RESOURCE.'/capture';

    public const COMMUNITY_SPACE_RESOURCE_COMMENT = self::COMMUNITY_SPACE_RESOURCE_COMMENTS.'/{'.self::PARAM_RESOURCE_COMMENT.'}';

    public const COMMUNITY_SPACE_RESOURCE_COMMENT_REACTIONS = self::COMMUNITY_SPACE_RESOURCE_COMMENT.'/reactions';

    public const COMMUNITY_SPACE_POSTS = self::COMMUNITY_SPACE.'/posts';

    // Events of events spaces (#1513, ADR 0053)
    public const COMMUNITY_SPACE_EVENTS = self::COMMUNITY_SPACE.'/events';

    public const COMMUNITY_SPACE_EVENT = self::COMMUNITY_SPACE_EVENTS.'/{'.self::PARAM_EVENT.'}';

    public const COMMUNITY_SPACE_EVENT_STATE = self::COMMUNITY_SPACE_EVENT.'/state';

    public const COMMUNITY_SPACE_EVENT_DUPLICATE = self::COMMUNITY_SPACE_EVENT.'/duplicate';

    // The answer of the member to an event, and the answers that the host and the team read (#1515, ADR 0053)
    public const COMMUNITY_SPACE_EVENT_ANSWER = self::COMMUNITY_SPACE_EVENT.'/answer';

    public const COMMUNITY_SPACE_EVENT_ANSWERS = self::COMMUNITY_SPACE_EVENT.'/answers';

    // The replay of an event (#1936, ADR 0096)
    public const COMMUNITY_SPACE_EVENT_REPLAY = self::COMMUNITY_SPACE_EVENT.'/replay';

    // The stored film of a replay, part by part (#1937)
    public const COMMUNITY_SPACE_EVENT_REPLAY_FILM = self::COMMUNITY_SPACE_EVENT_REPLAY.'/film';

    // A newer replay of the event, until it takes the place of the first one (#1941)
    public const COMMUNITY_SPACE_EVENT_REPLAY_NEXT = self::COMMUNITY_SPACE_EVENT_REPLAY.'/next';

    // A person who is in the film of the replay (#1941)
    public const COMMUNITY_SPACE_EVENT_REPLAY_PERSON = self::COMMUNITY_SPACE_EVENT_REPLAY.'/people/{'.self::PARAM_USER_CUID.'}';

    // A person who did not agree to be in the replay (#1941)
    public const COMMUNITY_SPACE_EVENT_REPLAY_REQUEST = self::COMMUNITY_SPACE_EVENT_REPLAY.'/requests/{'.self::PARAM_REPLAY_REQUEST.'}';

    // The live room of an event (#1931, ADR 0092 and 0093)
    public const COMMUNITY_SPACE_EVENT_ROOM = self::COMMUNITY_SPACE_EVENT.'/room';

    public const COMMUNITY_SPACE_EVENT_ROOM_SESSIONS = self::COMMUNITY_SPACE_EVENT_ROOM.'/sessions';

    public const COMMUNITY_SPACE_EVENT_ROOM_END = self::COMMUNITY_SPACE_EVENT_ROOM.'/end';

    public const COMMUNITY_SPACE_EVENT_ROOM_PLACE = self::COMMUNITY_SPACE_EVENT_ROOM.'/place';

    public const COMMUNITY_SPACE_EVENT_ROOM_UNUSED_PLACE = self::COMMUNITY_SPACE_EVENT_ROOM_PLACE.'/unused';

    public const COMMUNITY_SPACE_EVENT_ROOM_PERSON = self::COMMUNITY_SPACE_EVENT_ROOM.'/people/{'.self::PARAM_USER_CUID.'}';

    // Every raised hand of the open room (#1935)
    public const COMMUNITY_SPACE_EVENT_ROOM_HANDS = self::COMMUNITY_SPACE_EVENT_ROOM.'/hands';

    // The small groups of the open room (#2048, ADR 0106)
    public const COMMUNITY_SPACE_EVENT_ROOM_GROUPS = self::COMMUNITY_SPACE_EVENT_ROOM.'/groups';

    // The recording of the open room, and the answer of a person about it (#1939, ADR 0095 and 0101)
    public const COMMUNITY_SPACE_EVENT_ROOM_RECORDING = self::COMMUNITY_SPACE_EVENT_ROOM.'/recording';

    // "Not this time": the open session is not recorded, although the event plans a replay
    public const COMMUNITY_SPACE_EVENT_ROOM_RECORDING_SKIP = self::COMMUNITY_SPACE_EVENT_ROOM_RECORDING.'/skip';

    public const COMMUNITY_SPACE_EVENT_ROOM_ANSWER = self::COMMUNITY_SPACE_EVENT_ROOM.'/answer';

    // The calendar file of an event, for a member (#1515, ADR 0053): one iCalendar file, built at each request
    public const COMMUNITY_SPACE_EVENT_CALENDAR_FILE = self::COMMUNITY_SPACE_EVENT.'/calendar-file';

    // The comments of an event (#1516, ADR 0053), as the comments of a resource. No reaction on the event itself
    public const COMMUNITY_SPACE_EVENT_COMMENTS = self::COMMUNITY_SPACE_EVENT.'/comments';

    public const COMMUNITY_SPACE_EVENT_COMMENT = self::COMMUNITY_SPACE_EVENT_COMMENTS.'/{'.self::PARAM_COMMENT.'}';

    public const COMMUNITY_SPACE_EVENT_COMMENT_REACTIONS = self::COMMUNITY_SPACE_EVENT_COMMENT.'/reactions';

    // The chat of the live sessions of an event (#1935, ADR 0103), as the messages of a chat space. Read also when no room is open
    public const COMMUNITY_SPACE_EVENT_MESSAGES = self::COMMUNITY_SPACE_EVENT.'/messages';

    public const COMMUNITY_SPACE_EVENT_MESSAGE = self::COMMUNITY_SPACE_EVENT_MESSAGES.'/{'.self::PARAM_MESSAGE.'}';

    public const COMMUNITY_SPACE_EVENT_MESSAGE_THREAD = self::COMMUNITY_SPACE_EVENT_MESSAGE.'/thread';

    public const COMMUNITY_SPACE_EVENT_MESSAGE_REACTIONS = self::COMMUNITY_SPACE_EVENT_MESSAGE.'/reactions';

    // The upcoming events of every events space that the reader can read (#1513)
    public const COMMUNITY_EVENTS = self::COMMUNITY.'/events';

    // Messages of chat spaces (#1185)
    public const COMMUNITY_SPACE_MESSAGES = self::COMMUNITY_SPACE.'/messages';

    public const COMMUNITY_SPACE_MESSAGES_READ = self::COMMUNITY_SPACE_MESSAGES.'/read';

    public const COMMUNITY_SPACE_MESSAGE = self::COMMUNITY_SPACE_MESSAGES.'/{'.self::PARAM_MESSAGE.'}';

    public const COMMUNITY_SPACE_MESSAGE_THREAD = self::COMMUNITY_SPACE_MESSAGE.'/thread';

    public const COMMUNITY_SPACE_MESSAGE_REACTIONS = self::COMMUNITY_SPACE_MESSAGE.'/reactions';

    // The follow state of the current member for a chat thread: read, follow, stop following, mute, and the undo of the mute (#1475, #1509, ADR 0042)
    public const COMMUNITY_SPACE_MESSAGE_FOLLOW = self::COMMUNITY_SPACE_MESSAGE.'/follow';

    public const COMMUNITY_SPACE_MESSAGE_MUTE = self::COMMUNITY_SPACE_MESSAGE.'/mute';

    // Pages of page spaces (#1179)
    public const COMMUNITY_SPACE_PAGES = self::COMMUNITY_SPACE.'/pages';

    public const COMMUNITY_SPACE_PAGES_ORDER = self::COMMUNITY_SPACE_PAGES.'/order';

    public const COMMUNITY_SPACE_PAGE = self::COMMUNITY_SPACE_PAGES.'/{'.self::PARAM_PAGE.'}';

    // The mark "Free preview" of a page (#1881, ADR 0086)
    public const COMMUNITY_SPACE_PAGE_FREE_PREVIEW = self::COMMUNITY_SPACE_PAGE.'/free-preview';

    // The comments of a lesson or a page (#1440, ADR 0097), as the comments of an event. No reaction on the page itself
    public const COMMUNITY_SPACE_PAGE_COMMENTS = self::COMMUNITY_SPACE_PAGE.'/comments';

    public const COMMUNITY_SPACE_PAGE_COMMENT = self::COMMUNITY_SPACE_PAGE_COMMENTS.'/{'.self::PARAM_COMMENT.'}';

    public const COMMUNITY_SPACE_PAGE_COMMENT_REACTIONS = self::COMMUNITY_SPACE_PAGE_COMMENT.'/reactions';

    // The switch of the comments of one lesson or page (#1440)
    public const COMMUNITY_SPACE_PAGE_COMMENTS_CLOSED = self::COMMUNITY_SPACE_PAGE.'/comments-closed';

    // The free previews of a community, for each of its members (#1881, ADR 0086)
    public const COMMUNITY_FREE_PREVIEWS = self::COMMUNITY.'/free-previews';

    public const COMMUNITY_FREE_PREVIEW = self::COMMUNITY_FREE_PREVIEWS.'/{'.self::PARAM_PREVIEW_PAGE.'}';

    public const COMMUNITY_FREE_PREVIEW_DONE = self::COMMUNITY_FREE_PREVIEW.'/done';

    public const COMMUNITY_FREE_PREVIEW_MATERIAL_DOWNLOAD = self::COMMUNITY_FREE_PREVIEW.'/materials/{'.self::PARAM_MATERIAL.'}/download';

    // The own mark on a lesson or a page, by its cuid: never a binding to the page
    public const COMMUNITY_OWN_MARK = self::COMMUNITY.'/own-marks/{'.self::PARAM_PAGE.'}';

    // Course progress of the current member (#1304)
    public const COMMUNITY_SPACE_PROGRESS = self::COMMUNITY_SPACE.'/progress';

    public const COMMUNITY_SPACE_PAGE_PROGRESS = self::COMMUNITY_SPACE_PAGE.'/progress';

    // The quiz of a lesson (#1335, ADR 0038)
    public const COMMUNITY_SPACE_PAGE_QUIZ = self::COMMUNITY_SPACE_PAGE.'/quiz';

    public const COMMUNITY_SPACE_PAGE_QUIZ_ATTEMPTS = self::COMMUNITY_SPACE_PAGE_QUIZ.'/attempts';

    public const COMMUNITY_SPACE_POST = self::COMMUNITY_SPACE_POSTS.'/{'.self::PARAM_POST.'}';

    public const COMMUNITY_SPACE_POST_PIN = self::COMMUNITY_SPACE_POST.'/pin';

    // The follow state of the current member for a post thread: read, follow, stop following, mute, and the undo of the mute (#1475, #1509, ADR 0042)
    public const COMMUNITY_SPACE_POST_FOLLOW = self::COMMUNITY_SPACE_POST.'/follow';

    public const COMMUNITY_SPACE_POST_MUTE = self::COMMUNITY_SPACE_POST.'/mute';

    public const COMMUNITY_SPACE_POST_COMMENTS = self::COMMUNITY_SPACE_POST.'/comments';

    public const COMMUNITY_SPACE_POST_COMMENT = self::COMMUNITY_SPACE_POST_COMMENTS.'/{'.self::PARAM_COMMENT.'}';

    public const COMMUNITY_SPACE_POST_REACTIONS = self::COMMUNITY_SPACE_POST.'/reactions';

    public const COMMUNITY_SPACE_POST_COMMENT_REACTIONS = self::COMMUNITY_SPACE_POST_COMMENT.'/reactions';

    // Supplementary materials of course spaces (#1336, ADR 0037)
    public const COMMUNITY_SPACE_MATERIALS = self::COMMUNITY_SPACE.'/materials';

    public const COMMUNITY_SPACE_MATERIALS_ORDER = self::COMMUNITY_SPACE_MATERIALS.'/order';

    public const COMMUNITY_SPACE_MATERIAL = self::COMMUNITY_SPACE_MATERIALS.'/{'.self::PARAM_MATERIAL.'}';

    public const COMMUNITY_SPACE_MATERIAL_DOWNLOAD = self::COMMUNITY_SPACE_MATERIAL.'/download';

    public const MARKDOWN_PREVIEW = 'markdown/preview';

    public const COMMUNITY_MEMBERS = self::COMMUNITY.'/members';

    // The search of a community, one route for each kind of text (#123, ADR 0099). COMMUNITY_MEMBERS is the one of the members
    public const COMMUNITY_SEARCH_POSTS = self::COMMUNITY.'/search/posts';

    public const COMMUNITY_SEARCH_PAGES = self::COMMUNITY.'/search/pages';

    public const COMMUNITY_SEARCH_COMMENTS = self::COMMUNITY.'/search/comments';

    // Member management (#1242)
    public const COMMUNITY_MEMBER = self::COMMUNITY_MEMBERS.'/{'.self::PARAM_MEMBER.'}';

    // The membership of the current user: they leave the community with a DELETE (#1338), and join an open community with
    // a POST (#1486)
    public const COMMUNITY_MEMBERSHIP = self::COMMUNITY.'/membership';

    /** The access groups of the current member, with their reasons (#1452) */
    public const COMMUNITY_MEMBERSHIP_ACCESS = self::COMMUNITY_MEMBERSHIP.'/access';

    // The members whom a manager removed, who cannot join again by themselves, and the action that lifts it (#1486)
    public const COMMUNITY_JOIN_BLOCKS = self::COMMUNITY.'/join-blocks';

    public const COMMUNITY_JOIN_BLOCK = self::COMMUNITY_JOIN_BLOCKS.'/{'.self::PARAM_MEMBER.'}';

    // A member reports an item of the community, and withdraws their report (#1394, ADR 0081)
    public const COMMUNITY_REPORTS = self::COMMUNITY.'/reports';

    public const COMMUNITY_REPORT = self::COMMUNITY_REPORTS.'/{'.self::PARAM_REPORT.'}';

    // The queue of the team: the moderation cases that the person may decide, their count, one case (#1394, slice R2a)
    public const COMMUNITY_MODERATION_CASES = self::COMMUNITY.'/moderation-cases';

    public const COMMUNITY_MODERATION_CASES_COUNT = self::COMMUNITY_MODERATION_CASES.'/count';

    public const COMMUNITY_MODERATION_CASE = self::COMMUNITY_MODERATION_CASES.'/{'.self::PARAM_MODERATION_CASE.'}';

    // The decision of the team on one case (#1394, slice R2b)
    public const COMMUNITY_MODERATION_CASE_DECISION = self::COMMUNITY_MODERATION_CASE.'/decision';

    // The comments of the lessons and of the pages, for the people who manage them, and "No answer needed" on one thread (#1440)
    public const COMMUNITY_LESSON_COMMENTS = self::COMMUNITY.'/lesson-comments';

    public const COMMUNITY_LESSON_COMMENT_SETTLED = self::COMMUNITY_LESSON_COMMENTS.'/{'.self::PARAM_COMMENT.'}/settled';

    public const COMMUNITY_INVITATIONS = self::COMMUNITY.'/invitations';

    public const COMMUNITY_INVITATION = self::COMMUNITY_INVITATIONS.'/{'.self::PARAM_INVITATION.'}';

    // Invitations from a file (#1390, ADR 0061)
    public const COMMUNITY_INVITATION_IMPORTS = self::COMMUNITY.'/invitation-imports';

    public const COMMUNITY_INVITATION_IMPORT = self::COMMUNITY_INVITATION_IMPORTS.'/{'.self::PARAM_INVITATION_IMPORT.'}';

    public const COMMUNITY_INVITATION_IMPORT_ROWS = self::COMMUNITY_INVITATION_IMPORT.'/rows';

    public const COMMUNITY_INVITATION_IMPORT_CONFIRM = self::COMMUNITY_INVITATION_IMPORT.'/confirm';

    public const COMMUNITY_INVITATION_IMPORT_RESEND = self::COMMUNITY_INVITATION_IMPORT.'/resend';

    public const COMMUNITY_UPLOADS = self::COMMUNITY.'/uploads';

    // Access groups (#1241, ADR 0025)
    public const COMMUNITY_ACCESS_GROUPS = self::COMMUNITY.'/access-groups';

    public const COMMUNITY_ACCESS_GROUP = self::COMMUNITY_ACCESS_GROUPS.'/{'.self::PARAM_ACCESS_GROUP.'}';

    public const COMMUNITY_ACCESS_GROUP_MEMBERS = self::COMMUNITY_ACCESS_GROUP.'/members';

    public const COMMUNITY_ACCESS_GROUP_MEMBER = self::COMMUNITY_ACCESS_GROUP_MEMBERS.'/{'.self::PARAM_MEMBER.'}';

    // The reasons of the members for their access groups, one by one (#1452, ADR 0088)
    public const COMMUNITY_ACCESS_GRANTS = self::COMMUNITY.'/access-grants';

    public const COMMUNITY_ACCESS_GRANT = self::COMMUNITY_ACCESS_GRANTS.'/{'.self::PARAM_ACCESS_GRANT.'}';

    // Access groups that open whole space groups (#1422, ADR 0041)
    public const COMMUNITY_ACCESS_GROUP_SPACE_GROUPS = self::COMMUNITY_ACCESS_GROUP.'/space-groups';

    public const COMMUNITY_SPACE_GROUP_ACCESS_GROUPS = self::COMMUNITY_SPACE_GROUP.'/access-groups';

    // The entitlement keys that give an access group (#1386, ADR 0047)
    public const COMMUNITY_ACCESS_GROUP_RULES = self::COMMUNITY_ACCESS_GROUP.'/rules';

    // Member tags (#1389, ADR 0060)
    public const COMMUNITY_MEMBER_TAGS = self::COMMUNITY.'/member-tags';

    public const COMMUNITY_MEMBER_TAG = self::COMMUNITY_MEMBER_TAGS.'/{'.self::PARAM_MEMBER_TAG.'}';

    public const COMMUNITY_MEMBER_TAG_MEMBERS = self::COMMUNITY_MEMBER_TAG.'/members';

    public const COMMUNITY_MEMBER_TAG_MEMBER = self::COMMUNITY_MEMBER_TAG_MEMBERS.'/{'.self::PARAM_MEMBER.'}';

    // Programs (#1861, ADR 0085)
    public const COMMUNITY_PROGRAMS = self::COMMUNITY.'/programs';

    // The order of the catalog (#1868)
    public const COMMUNITY_PROGRAMS_REORDER = self::COMMUNITY_PROGRAMS.'/reorder';

    public const COMMUNITY_PROGRAM = self::COMMUNITY_PROGRAMS.'/{'.self::PARAM_PROGRAM.'}';

    public const COMMUNITY_PROGRAM_PATH = self::COMMUNITY_PROGRAM.'/path';

    public const COMMUNITY_PROGRAM_PUBLISH = self::COMMUNITY_PROGRAM.'/publish';

    public const COMMUNITY_PROGRAM_UNPUBLISH = self::COMMUNITY_PROGRAM.'/unpublish';

    // Nobody new can start it, and the people who started it go on (#1868)
    public const COMMUNITY_PROGRAM_ARCHIVE = self::COMMUNITY_PROGRAM.'/archive';

    // What the managers should know before people start it (#1867)
    public const COMMUNITY_PROGRAM_CHECK = self::COMMUNITY_PROGRAM.'/check';

    // A draft from the lessons of a course (#1865)
    public const COMMUNITY_PROGRAM_FROM_COURSE = self::COMMUNITY_PROGRAMS.'/from-course/{'.self::PARAM_COURSE.'}';

    // What a program can point at (#1863)
    public const COMMUNITY_PROGRAM_TARGETS = self::COMMUNITY.'/program-targets';

    // By the slugs of an address of the community, so that a pasted address becomes a step
    public const COMMUNITY_PROGRAM_TARGETS_AT = self::COMMUNITY_PROGRAM_TARGETS.'/at';

    public const COMMUNITY_PROGRAM_TARGET_COURSE = self::COMMUNITY_PROGRAM_TARGETS.'/course/{'.self::PARAM_COURSE.'}';

    // The progress of the person of the request (#1864)
    public const COMMUNITY_PROGRAM_ENROLMENT = self::COMMUNITY_PROGRAM.'/enrolment';

    public const COMMUNITY_PROGRAM_STEP_MARK = self::COMMUNITY_PROGRAM.'/steps/{'.self::PARAM_PROGRAM_STEP.'}/mark';

    public const COMMUNITY_PROGRAM_STAGE_MARKS = self::COMMUNITY_PROGRAM.'/stages/{'.self::PARAM_PROGRAM_STAGE.'}/marks';

    // "I have the result" of a stage (#1865)
    public const COMMUNITY_PROGRAM_STAGE_RESULT = self::COMMUNITY_PROGRAM.'/stages/{'.self::PARAM_PROGRAM_STAGE.'}/result';

    // The cohorts of a program (#2062, ADR 0108)
    public const COMMUNITY_PROGRAM_COHORTS = self::COMMUNITY_PROGRAM.'/cohorts';

    public const COMMUNITY_PROGRAM_COHORT = self::COMMUNITY_PROGRAM_COHORTS.'/{'.self::PARAM_COHORT.'}';

    public const COMMUNITY_PROGRAM_COHORT_OPEN = self::COMMUNITY_PROGRAM_COHORT.'/open';

    public const COMMUNITY_PROGRAM_COHORT_CLOSE = self::COMMUNITY_PROGRAM_COHORT.'/close';

    public const COMMUNITY_PROGRAM_COHORT_HOSTS = self::COMMUNITY_PROGRAM_COHORT.'/hosts';

    // The steps that are closed for its people, and the spaces that it opens (#2064)
    public const COMMUNITY_PROGRAM_COHORTS_CHECK = self::COMMUNITY_PROGRAM_COHORTS.'/check';

    public const COMMUNITY_PROGRAM_COHORT_CHECK = self::COMMUNITY_PROGRAM_COHORT.'/check';

    public const COMMUNITY_PROGRAM_COHORT_OPEN_SPACES = self::COMMUNITY_PROGRAM_COHORT.'/open-spaces';

    // Its people (#2063)
    public const COMMUNITY_PROGRAM_COHORT_ENTRY = self::COMMUNITY_PROGRAM_COHORT.'/entry';

    public const COMMUNITY_PROGRAM_COHORT_PLACE_DECLINE = self::COMMUNITY_PROGRAM_COHORT.'/place/decline';

    public const COMMUNITY_PROGRAM_COHORT_PLACES = self::COMMUNITY_PROGRAM_COHORT.'/places';

    public const COMMUNITY_PROGRAM_COHORT_PLACE = self::COMMUNITY_PROGRAM_COHORT_PLACES.'/{'.self::PARAM_USER_CUID.'}';

    public const COMMUNITY_PROGRAM_COHORT_PEOPLE = self::COMMUNITY_PROGRAM_COHORT.'/people';

    public const COMMUNITY_PROGRAM_COHORT_PERSON = self::COMMUNITY_PROGRAM_COHORT_PEOPLE.'/{'.self::PARAM_USER_CUID.'}';

    // Invite links (#1391, ADR 0062): the routes of the managers, then the routes of the person who opens a link
    public const COMMUNITY_INVITE_LINKS = self::COMMUNITY.'/invite-links';

    public const COMMUNITY_INVITE_LINK = self::COMMUNITY_INVITE_LINKS.'/{'.self::PARAM_INVITE_LINK.'}';

    public const COMMUNITY_INVITE_LINK_USES = self::COMMUNITY_INVITE_LINK.'/uses';

    public const INVITE_LINK = 'invite-links/{'.self::PARAM_INVITE_LINK_TOKEN.'}';

    public const INVITE_LINK_MEMBERSHIP = self::INVITE_LINK.'/membership';

    // Direct messages (#1186, ADR 0028)
    public const COMMUNITY_CONVERSATIONS = self::COMMUNITY.'/conversations';

    public const COMMUNITY_CONVERSATION = self::COMMUNITY_CONVERSATIONS.'/{'.self::PARAM_CONVERSATION.'}';

    public const COMMUNITY_CONVERSATION_MESSAGES = self::COMMUNITY_CONVERSATION.'/messages';

    public const COMMUNITY_CONVERSATION_READ = self::COMMUNITY_CONVERSATION.'/read';

    // The participation of the current member in a group conversation: DELETE leaves it (ADR 0028)
    public const COMMUNITY_CONVERSATION_PARTICIPATION = self::COMMUNITY_CONVERSATION.'/participation';

    public const COMMUNITY_CONVERSATION_MESSAGE = self::COMMUNITY_CONVERSATION_MESSAGES.'/{'.self::PARAM_MESSAGE.'}';

    public const COMMUNITY_CONVERSATION_MESSAGE_REACTIONS = self::COMMUNITY_CONVERSATION_MESSAGE.'/reactions';

    // Notifications of the current member, in every community (#1474, ADR 0042)
    public const NOTIFICATIONS = 'notifications';

    public const NOTIFICATIONS_COUNT = self::NOTIFICATIONS.'/count';

    public const NOTIFICATIONS_SEEN = self::NOTIFICATIONS.'/seen';

    // "I am caught up" (#1475): the open rows of "Following" are read
    public const NOTIFICATIONS_CAUGHT_UP = self::NOTIFICATIONS.'/caught-up';

    // The email status of the current member (#1478, ADR 0054): the suppression of the address and the groups of email
    public const NOTIFICATIONS_EMAIL_STATUS = self::NOTIFICATIONS.'/email-status';

    // "Try this address again" (#1478)
    public const NOTIFICATIONS_EMAIL_SUPPRESSION = self::NOTIFICATIONS.'/email-suppression';

    // The settings of the notification email of the current member, and "Pause all email" (#1393, ADR 0084)
    public const NOTIFICATIONS_EMAIL_SETTINGS = self::NOTIFICATIONS.'/email-settings';

    public const NOTIFICATIONS_EMAIL_PAUSE = self::NOTIFICATIONS.'/email-pause';

    // "Stop all email from this community", for the current member (#1393, ADR 0084)
    public const COMMUNITY_EMAIL_STOP = self::COMMUNITY.'/email-stop';

    public const NOTIFICATION = self::NOTIFICATIONS.'/{'.self::PARAM_NOTIFICATION.'}';

    public const NOTIFICATION_READ = self::NOTIFICATION.'/read';

    public const NOTIFICATION_UNREAD = self::NOTIFICATION.'/unread';

    // The level that the current member chose for each space of a community, and for one space (#1475, ADR 0042)
    public const COMMUNITY_NOTIFICATION_LEVELS = self::COMMUNITY.'/notification-levels';

    public const COMMUNITY_SPACE_NOTIFICATION_LEVEL = self::COMMUNITY_SPACE.'/notification-level';

    // The data of the "Catch up" card, and the visit of a space (#1476, ADR 0048)
    public const COMMUNITY_CATCH_UP = self::COMMUNITY.'/catch-up';

    public const COMMUNITY_SPACE_VISIT = self::COMMUNITY_SPACE.'/visit';

    // Who is online now (#1187, ADR 0027)
    public const COMMUNITY_ONLINE_MEMBERS = self::COMMUNITY.'/online-members';

    public const COMMUNITY_SPACE_ONLINE_MEMBERS = self::COMMUNITY_SPACE.'/online-members';

    // The routes of the administrators of the instance (#1910, ADR 0090): under this prefix, everybody else gets the answer of an
    // address that does not exist (HideInstanceRoutes)
    public const INSTANCE = 'instance';

    // The plans that were given to a community by hand
    public const INSTANCE_COMMUNITY_PLAN_GRANTS = self::INSTANCE.'/'.self::COMMUNITY.'/plan-grants';

    public const INSTANCE_COMMUNITY_PLAN_GRANT = self::INSTANCE_COMMUNITY_PLAN_GRANTS.'/{'.self::PARAM_PLAN_GRANT.'}';

    // The routes that only mark something as read or seen by the current member (ADR 0073): the pages send them by
    // themselves as the member reads, so they count in the reads of the API, never in its writes
    public const array READ_MARKERS = [
        self::COMMUNITY_SPACE_MESSAGES_READ,
        self::COMMUNITY_CONVERSATION_READ,
        self::COMMUNITY_SPACE_VISIT,
        self::NOTIFICATIONS_SEEN,
        self::NOTIFICATIONS_CAUGHT_UP,
        self::NOTIFICATION_READ,
        self::NOTIFICATION_UNREAD,
    ];

    /**
     * Build a full, client-facing API path from a relative path, substituting
     * any route parameters.
     *
     * Example: ApiRoutes::path(ApiRoutes::COMMUNITY, [ApiRoutes::PARAM_COMMUNITY => $cuid])
     *          => "api/v1/communities/<cuid>"
     *
     * @param  array<string, string|int>  $params  Route parameter values, keyed by parameter name.
     */
    public static function path(string $relativePath, array $params = []): string
    {
        $path = self::BASE_PATH.'/'.$relativePath;

        foreach ($params as $name => $value) {
            $path = str_replace('{'.$name.'}', (string) $value, $path);
        }

        return $path;
    }
}
