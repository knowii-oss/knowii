/**
 * Meta
 */
export const BUILD_TIME = new Date().toISOString();
export const BUILD_TIMESTAMP = Date.now();

/**
 * UI/UX
 */
export const MIN_ACTION_TIME = 250;
// A message about a failure (`error`) has no time: it stays until the person closes it, or until the same action works
export const DEFAULT_TOAST_LIFE = 3000;
// A message that explains why the person is here: they need the time to read it
export const LONG_TOAST_LIFE = 8000;
export const MAX_VISIBLE_TOASTS = 5;
// They stay, so they leave room for the page on a phone, and for the message of what worked
export const MAX_VISIBLE_FAILURES = 3;

/**
 * Themes
 * WARNING: the storage key and the colors MUST remain aligned with the inline theme script in resources/views/app.blade.php
 */
export const THEME_STORAGE_KEY = 'knowii-theme';
export const THEME_BACKGROUND_COLORS = {
  dark: '#303843',
  light: '#f5f7fa',
} as const;
export const DEFAULT_TEXTAREA_ROWS = 3;
export const USER_PROFILE_BIO_TEXTAREA_ROWS = 8;

/**
 * URLs
 */
export const HOME_URL = '/';
export const DASHBOARD_URL = 'dashboard';
export const CONTACT_URL = '/contact';
// The page Help (#1580): for everybody, also without an account
export const HELP_URL = 'help.show';

// Legal
export const TERMS_OF_SERVICE_URL = 'terms-of-service.show';
export const PRIVACY_POLICY_URL = 'privacy-policy.show';
export const DPA_URL = 'dpa.show';
export const IMPRINT_URL = 'imprint.show';
export const CONTENT_POLICY_URL = 'content-policy.show';
// The section "How to report content" of the content policy. WARNING: aligned with LegalPages::withAnchors()
export const CONTENT_POLICY_REPORT_ANCHOR = 'how-to-report-content';
export const SECURITY_URL = 'security.show';

/**
 * The slugs of the legal pages (#1653, ADR 0055): the address of a page, and the prefix of its route name. An instance has
 * a page only when it has the text of that page: the shared prop `legalPages` lists the ones that exist.
 * WARNING: aligned with LegalPages::PAGES (back-end)
 */
export const LEGAL_PAGE_SLUGS = ['privacy-policy', 'terms-of-service', 'dpa', 'imprint', 'content-policy', 'security'] as const;
export type LegalPageSlug = (typeof LEGAL_PAGE_SLUGS)[number];

// User profile
export const USER_PROFILE_URL = 'profile.show';
// The notification settings of the member (#1497)
export const USER_NOTIFICATIONS_URL = 'profile.notifications';
export const USER_PROFILE_INFORMATION_UPDATE_URL = 'user-profile-information.update';
export const USER_PROFILE_PASSWORD_UPDATE_URL = 'user-password.update';

// Communities
export const COMMUNITY_URL = 'communities.show';
export const COMMUNITY_SETTINGS_URL = 'communities.settings';
export const COMMUNITY_ABOUT_URL = 'communities.about';
// "Join" on the page of an invite link (#1391): a POST that reads the link of the session. WARNING: aligned with routes/web.php
export const INVITE_LINK_JOIN_URL = 'invite-links.join';
// API tokens (#689): Jetstream routes
export const API_TOKENS_URL = 'api-tokens.index';
export const API_TOKENS_STORE_URL = 'api-tokens.store';
export const API_TOKENS_UPDATE_URL = 'api-tokens.update';
export const API_TOKENS_DESTROY_URL = 'api-tokens.destroy';

// Spaces
export const SPACE_URL = 'spaces.show';
// The lock screen editor of a space (#1421, ADR 0082, design 6.4)
export const LOCK_SCREEN_EDIT_URL = 'lock-screens.edit';

// Posts
export const POST_URL = 'posts.show';
// A page of a page space (#1179)
export const PAGE_URL = 'pages.show';

// Members
export const MEMBER_URL = 'members.show';
// The member directory of a community (#148)
export const MEMBERS_URL = 'members.index';
// The search of a community (#123, ADR 0099). WARNING: aligned with routes/web.php, and the parameters with SearchController.php
export const SEARCH_URL = 'search.index';
export const SEARCH_KIND_QUERY_PARAM = 'kind';
export const SEARCH_SHOWN_QUERY_PARAM = 'shown';
// The programs of a community and the page of one (#1862, ADR 0085). WARNING: aligned with routes/web.php
export const PROGRAMS_URL = 'programs.index';
export const PROGRAM_URL = 'programs.show';
// The editor, for the people who write the programs (#1863)
export const NEW_PROGRAM_URL = 'programs.create';
export const EDIT_PROGRAM_URL = 'programs.edit';
export const PROGRAM_CONTINUE_URL = 'programs.continue';
// A cohort of a program (#2063)
export const PROGRAM_COHORT_URL = 'programs.cohort';
// For who writes the programs and is in the cohort: the address above gives them the page of the program (#2064)
export const COHORT_HOST_URL = 'programs.cohort.host';
export const NEW_COHORT_URL = 'programs.cohort.create';
export const EDIT_COHORT_URL = 'programs.cohort.edit';
// "Your programs" (#1868): what the person started, in every community
export const MY_PROGRAMS_URL = 'my-programs.index';
// Direct messages (#1186)
export const MESSAGES_URL = 'messages.index';
export const CONVERSATION_URL = 'messages.show';
// The queue of the team and the page of one case (#1394, reports design 6.4). WARNING: aligned with routes/web.php
export const MODERATION_CASES_URL = 'moderation-cases.index';
export const MODERATION_CASE_URL = 'moderation-cases.show';
// The query parameter of the queue that chooses "Open" or "Closed". WARNING: aligned with ModerationCasePageController.php
export const MODERATION_CASES_STATUS_QUERY_PARAM = 'status';
// The cases of one page of the queue, and of each "Load more"
export const MODERATION_CASES_PAGE_SIZE = 20;

// The comments of the lessons that wait for an answer (#1440, ADR 0097). WARNING: aligned with routes/web.php
export const LESSON_COMMENTS_URL = 'lesson-comments.index';
// The query parameters that choose "No answer yet" or "All", and one course. WARNING: aligned with LessonCommentsController.php
export const LESSON_COMMENTS_VIEW_QUERY_PARAM = 'view';
export const LESSON_COMMENTS_SPACE_QUERY_PARAM = 'space';
// The threads of one page of the list, and of each "Load more". WARNING: aligned with Constants.php
export const LESSON_COMMENTS_PAGE_SIZE = 20;
// The largest page of a list of the API. WARNING: aligned with PAGINATION_MAX_LIMIT (Constants.php)
export const LESSON_COMMENTS_MAX_PAGE_SIZE = 100;

// "Your reports" of the account (#1394, reports design 6.3): the reports that the person sent, and the decisions about their
// content. WARNING: aligned with routes/web.php
export const USER_REPORTS_URL = 'user-reports.index';
// `view=decisions`: the second list; `decision=<cuid>`: the first page holds this decision. WARNING: aligned with
// UserReportsPageController.php
export const USER_REPORTS_VIEW_QUERY_PARAM = 'view';
export const USER_REPORTS_DECISION_QUERY_PARAM = 'decision';
// The report that a line or an email about its result opens (#1480)
export const USER_REPORTS_REPORT_QUERY_PARAM = 'report';
export const USER_REPORTS_PAGE_SIZE = 20;

// Resources
export const RESOURCE_URL = 'resources.show';

// Events of an events space (#1514). WARNING: aligned with routes/web.php
export const EVENT_URL = 'events.show';
export const EVENT_CREATE_URL = 'events.create';
export const EVENT_EDIT_URL = 'events.edit';
// The query parameter of the page of an events space that chooses "Upcoming" or "Past". WARNING: aligned with SpaceController.php
export const EVENTS_SCOPE_QUERY_PARAM = 'scope';
// The page "Your events" of the member (#1515): the events that they answered Yes or Replay only, and the ones they host
export const MY_EVENTS_URL = 'events.index';

// Authentication
export const LOGIN_URL = 'login';
// The redirect to the OpenID Connect provider of the instance, when it has one (#1385)
export const OIDC_REDIRECT_URL = 'oidc.redirect';
// A signed-in member connects a provider account: a POST, never a link (#1385)
export const OIDC_CONNECT_URL = 'oidc.connect';
// A signed-in member without a password confirms the deletion of the account with a new sign-in: a POST (#1521)
export const OIDC_CONFIRM_DELETION_URL = 'oidc.confirm-deletion';
// A signed-in member without a password confirms a sensitive action with a new sign-in at the provider: a POST (ADR 0078)
export const OIDC_CONFIRM_URL = 'oidc.confirm';
export const REGISTER_URL = 'register';
// The page of the link of a sign-up: the password, then the account (ADR 0065)
export const REGISTER_LINK_STORE_URL = 'register.link.store';
export const LOGOUT_URL = 'logout';
export const PASSWORD_CONFIRM_URL = 'password.confirm';
// URL for sending password forgotten requests
export const EMAIL_PASSWORD_URL = 'password.email';
export const PASSWORD_CONFIRMATION_URL = 'password.confirmation';
// Sign in with a link sent by email (#703)
export const LOGIN_LINK_STORE_URL = 'login.link.store';
export const LOGIN_LINK_CONSUME_URL = 'login.link.consume';
// A signed-in member without a password and without a provider account asks for a sign-in link to confirm a sensitive action
// (ADR 0078)
export const LOGIN_LINK_CONFIRM_URL = 'login.link.confirm';
// Two-factor authentication (#690): Fortify routes. WARNING: aligned with `php artisan route:list`
export const TWO_FACTOR_ENABLE_URL = 'two-factor.enable';
export const TWO_FACTOR_CONFIRM_URL = 'two-factor.confirm';
export const TWO_FACTOR_DISABLE_URL = 'two-factor.disable';
export const TWO_FACTOR_QR_CODE_URL = 'two-factor.qr-code';
export const TWO_FACTOR_SECRET_KEY_URL = 'two-factor.secret-key';
export const TWO_FACTOR_RECOVERY_CODES_URL = 'two-factor.recovery-codes';
export const TWO_FACTOR_REGENERATE_RECOVERY_CODES_URL = 'two-factor.regenerate-recovery-codes';
export const TWO_FACTOR_LOGIN_URL = 'two-factor.login.store';
// The settings of a second factor that is on ask for a code beside the password (ADR 0078)
export const TWO_FACTOR_CODE_CONFIRM_URL = 'two-factor.code.confirm';
export const TWO_FACTOR_CODE_STATUS_URL = 'two-factor.code.status';
// The state of the proof of the sensitive actions of the session (ADR 0078)
export const ACTION_PROOF_STATUS_URL = 'action-proof.status';
export const PASSWORD_UPDATE_URL = 'password.update';
export const FORGOT_PASSWORD_URL = 'password.request';
// URL for sending email verification requests
export const EMAIL_VERIFICATION_URL = 'verification.send';
export const EMAIL_VERIFICATION_NOTICE_URL = 'verification.notice';
// A change of the email address that waits for its confirmation (#1706): send the link again, cancel the change
export const EMAIL_CHANGE_RESEND_URL = 'email-change.resend';
export const EMAIL_CHANGE_CANCEL_URL = 'email-change.cancel';
export const EMAIL_VERIFICATION_STATUS_LINK_SENT = 'verification-link-sent';
export const DESTROY_OTHER_BROWSER_SESSIONS_URL = 'other-browser-sessions.destroy';
export const DELETE_USER_URL = 'current-user.destroy';

/**
 * Regexes and other constants
 * WARNING: Those MUST remain aligned with those defined in Constants.php on the back-end
 */
export const MIN_LENGTH_USER_USERNAME = 3;
// The shortest new password (ADR 0078). WARNING: aligned with Constants::MIN_LENGTH_USER_PASSWORD
export const MIN_LENGTH_USER_PASSWORD = 12;
export const MAX_LENGTH_USER_USERNAME = 36;
export const ALLOWED_USER_USERNAME_CHARACTERS_REGEX = /^[a-zA-Z0-9-]+$/;

// One line under the name of the member (#1688). WARNING: aligned with MAX_LENGTH_USER_HEADLINE (Constants.php)
export const MAX_LENGTH_USER_HEADLINE = 80;
export const MAX_LENGTH_USER_LOCATION = 128;
export const MAX_LENGTH_USER_BIO = 512;
export const MAX_LENGTH_USER_PHONE = 48;

// The email field and the hidden field of the newsletter form (the names come from the waitlist, removed in #1574).
// WARNING: aligned with Constants.php
export const MAX_LENGTH_WAITLIST_EMAIL = 255;
export const WAITLIST_HONEYPOT_FIELD = 'website';
// The hidden field of the sign-up form (#737). WARNING: aligned with SIGNUP_HONEYPOT_FIELD (Constants.php)
export const SIGNUP_HONEYPOT_FIELD = 'website';
export const USER_PHONE_REGEX = /^[0-9-+()./ ]+$/;

// Community
export const MIN_LENGTH_COMMUNITY_NAME = 3;
export const MAX_LENGTH_COMMUNITY_NAME = 64;
export const MAX_LENGTH_COMMUNITY_DESCRIPTION = 255;
export const ALLOWED_COMMUNITY_NAME_CHARACTERS_REGEX = /^[a-zA-Z0-9-@' ]+$/;

// Space groups and spaces. WARNING: aligned with Constants.php
export const MIN_LENGTH_SPACE_GROUP_NAME = 2;
export const MAX_LENGTH_SPACE_GROUP_NAME = 64;
export const MIN_LENGTH_SPACE_NAME = 2;
export const MAX_LENGTH_SPACE_NAME = 64;
export const MAX_LENGTH_SPACE_DESCRIPTION = 255;
export const MAX_LENGTH_SPACE_EMOJI = 16;
// Link spaces (#1294). WARNING: aligned with MAX_LENGTH_SPACE_URL (Constants.php)
export const MAX_LENGTH_SPACE_URL = 2048;
// The lock screen of a space (#1421, ADR 0082); a way in links to an address of MAX_LENGTH_SPACE_URL at most.
// WARNING: aligned with Constants.php
export const MAX_LENGTH_LOCK_SCREEN_TITLE = 100;
export const MAX_LENGTH_LOCK_SCREEN_BODY = 5000;
export const MAX_LENGTH_LOCK_SCREEN_IMAGE_ALT = 125;
export const MAX_LOCK_SCREEN_WAYS_IN = 5;
export const MAX_LENGTH_WAY_IN_NAME = 80;
export const MAX_LENGTH_WAY_IN_TEXT = 200;
// The free previews of one space (#1881, ADR 0086). WARNING: aligned with Constants.php
export const MAX_FREE_PREVIEWS_PER_SPACE = 20;
// The programs of a community (#1861, ADR 0085); the address of a step has MAX_LENGTH_SPACE_URL at most, an emoji
// MAX_LENGTH_SPACE_EMOJI. WARNING: aligned with Constants.php
export const MAX_PROGRAMS_PER_COMMUNITY = 50;
export const MAX_STAGES_PER_PROGRAM = 12;
export const MAX_STEPS_PER_PROGRAM = 100;
export const MAX_COURSES_PER_PROGRAM = 20;
export const MIN_LENGTH_PROGRAM_TITLE = 3;
export const MAX_LENGTH_PROGRAM_TITLE = 100;
export const MAX_LENGTH_PROGRAM_OUTCOME = 200;
export const MAX_LENGTH_PROGRAM_DESCRIPTION = 1000;
export const MAX_LENGTH_PROGRAM_STAGE_TITLE = 100;
export const MAX_LENGTH_PROGRAM_STAGE_TEXT = 500;
export const MAX_LENGTH_PROGRAM_STAGE_RESULT = 200;
export const MAX_LENGTH_PROGRAM_STEP_TITLE = 120;
export const MAX_LENGTH_PROGRAM_STEP_ONLY_IF = 160;
export const MAX_PROGRAM_STEP_MINUTES = 1440;
export const MAX_PROGRAM_TARGETS = 20;
export const MAX_PROGRAM_TARGET_COURSES = 8;
export const MAX_PROGRAM_TARGETS_OF_A_KIND = 8;
export const MAX_LENGTH_PROGRAM_TARGET_SEARCH = 100;
export const MAX_PROGRAMS_TO_START_HERE = 3;
export const MAX_LENGTH_PROGRAM_START_HERE_FOR = 160;
export const MAX_GROUPS_PER_PROGRAM_DOOR = 20;
export const MAX_LENGTH_PROGRAM_WAY_IN_NAME = 80;
export const MAX_NEXT_PROGRAMS = 3;
export const MAX_LENGTH_PROGRAM_NEXT_FOR_WHOM = 160;
// The cohorts of a program (#2062, ADR 0108). WARNING: aligned with Constants.php
export const MAX_LENGTH_COHORT_TITLE = 100;
export const MAX_PLACES_PER_COHORT = 500;
export const MAX_HOSTS_PER_COHORT = 10;
export const MAX_DAYS_PER_COHORT = 731;
export const MAX_COHORT_PLACES_AT_ONCE = 100;
// How long the hosts read the steps of its people after the last day. WARNING: aligned with Constants::COHORT_DAYS_AFTER_THE_END
export const COHORT_DAYS_AFTER_THE_END = 30;
export const MAX_SPACES_OPENED_AT_ONCE = 50;

// Posts. WARNING: aligned with Constants.php and SpaceController::POSTS_PER_PAGE
export const MIN_LENGTH_POST_TITLE = 3;
export const MAX_LENGTH_POST_TITLE = 200;
export const MAX_LENGTH_POST_BODY = 50000;
// Events of an events space (#1513, ADR 0053). WARNING: aligned with Constants.php
export const MIN_LENGTH_EVENT_TITLE = 3;
export const MAX_LENGTH_EVENT_TITLE = 200;
export const MAX_LENGTH_EVENT_BODY = 20000;
export const MAX_LENGTH_EVENT_MEETING_URL = 2048;
export const MAX_LENGTH_EVENT_PLACE = 255;
export const MAX_LENGTH_EVENT_COVER_ALT = 125;
export const MAX_EVENT_DURATION_HOURS = 24;
// After the event (#1516): the replay link and the notes
export const MAX_LENGTH_EVENT_REPLAY_URL = 2048;
export const MAX_LENGTH_EVENT_NOTES = 20000;
// "I did not agree" to a replay (#1941): what the person writes, and the reason of the team. WARNING: aligned with ReplayRequests::MAX_LENGTH
export const MAX_LENGTH_REPLAY_REQUEST = 300;
// The limit of places of an event (#1515): it counts the Yes answers
export const MIN_EVENT_CAPACITY = 1;
export const MAX_EVENT_CAPACITY = 5000;
// Reports and moderation cases (#1394, ADR 0081). WARNING: aligned with Constants.php
export const REPORT_TEXT_MAX_LENGTH = 1000;
export const MODERATION_NOTE_MAX_LENGTH = 1000;
export const REPORTS_PER_DAY = 10;
export const REPORTS_PER_MINUTE = 5;
export const REPORT_MESSAGE_CONTEXT = 5;
export const MODERATION_CASE_MAX_OPEN_DAYS = 365;
export const MODERATION_CASE_EXCERPT_LENGTH = 200;
// The events of one page of the list of an events space (#1514). WARNING: aligned with SpaceController::EVENTS_PER_PAGE
export const EVENTS_PER_PAGE = 20;
// The programs of one page of "Your programs" (#1868). WARNING: aligned with UserPrograms::PER_PAGE
export const USER_PROGRAMS_PER_PAGE = 20;
// The names of one load of the list of the answers of an event, for its host, the owner and the admins (#1515)
export const EVENT_ANSWERS_PER_PAGE = 20;
// "Next events" on the home and on the public page of a community (#1514). WARNING: aligned with Constants::NEXT_EVENTS
export const NEXT_EVENTS = 3;
// Chat messages (#1185). WARNING: aligned with Constants.php
export const MAX_LENGTH_CHAT_MESSAGE = 10000;
// The members of a conversation, the author included (#1186). WARNING: aligned with Conversation::MAX_PARTICIPANTS
export const MAX_CONVERSATION_PARTICIPANTS = 10;
export const POSTS_PER_PAGE = 20;
export const POST_EDITOR_ROWS = 12;
export const MAX_LENGTH_COMMENT_BODY = 10000;
// The comments of one page, the replies counted (ADR 0073). WARNING: aligned with Constants::COMMENTS_PER_PAGE
export const COMMENTS_PER_PAGE = 100;
export const COMMENT_EDITOR_ROWS = 4;

// Image uploads. WARNING: aligned with Constants.php
export const MAX_UPLOAD_SIZE_BYTES = 10 * 1024 * 1024;
export const MAX_LENGTH_UPLOAD_ALT = 500;
// Several images (#1207): how many go in at a time, and how many one post, comment, message or page holds
export const MAX_IMAGES_PER_INSERT = 10;
export const MAX_IMAGES_PER_CONTENT = 20;

// Lesson quizzes (#1335, ADR 0038). WARNING: aligned with Constants.php
export const MIN_QUIZ_QUESTIONS = 1;
export const MAX_QUIZ_QUESTIONS = 50;
export const MIN_QUIZ_CHOICES = 2;
export const MAX_QUIZ_CHOICES = 8;
export const MAX_LENGTH_QUIZ_PROMPT = 2000;
export const MAX_LENGTH_QUIZ_EXPLANATION = 2000;
export const MAX_LENGTH_QUIZ_CHOICE = 300;
export const DEFAULT_QUIZ_PASS_MARK = 70;

// Course materials (#1336). WARNING: aligned with Constants.php and CourseMaterials.php
export const MIN_LENGTH_COURSE_MATERIAL_TITLE = 1;
export const MAX_LENGTH_COURSE_MATERIAL_TITLE = 120;
export const MAX_COURSE_MATERIALS_PER_TARGET = 20;
// The default of the instance (COURSE_MATERIALS_MAX_MB): the server has the last word
export const MAX_COURSE_MATERIAL_SIZE_BYTES = 50 * 1024 * 1024;
export const COURSE_MATERIAL_EXTENSIONS = [
  'pdf',
  'zip',
  'epub',
  'json',
  'txt',
  'md',
  'csv',
  'docx',
  'xlsx',
  'pptx',
  'odt',
  'ods',
  'odp',
  'png',
  'jpg',
  'jpeg',
  'webp',
] as const;
export const ACCEPTED_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'] as const;

// Community resource
export const MIN_LENGTH_COMMUNITY_RESOURCE_NAME = 3;
export const MAX_LENGTH_COMMUNITY_RESOURCE_NAME = 64;
export const ALLOWED_COMMUNITY_RESOURCE_NAME_CHARACTERS_REGEX = /^[a-zA-Z0-9-@,' ]+$/;

export const MAX_LENGTH_COMMUNITY_RESOURCE_DESCRIPTION = 255;
// WARNING: aligned with SpaceController::RESOURCES_PER_PAGE
export const RESOURCES_PER_PAGE = 24;

/**
 * API
 */
export const API_BASE_PATH = '/api/v1';

// The features of the instance (#1908). WARNING: aligned with ApiRoutes::FEATURES
export const FEATURES_API_PATH = `${API_BASE_PATH}/features`;

// Newsletter of the footer (#938)
export const NEWSLETTER_API_PATH = `${API_BASE_PATH}/newsletter`;

// Users
export const USERS_API_BASE_PATH = `${API_BASE_PATH}/users`;
export const USERS_API_IS_USERNAME_AVAILABLE_PATH = `${USERS_API_BASE_PATH}/is-username-available`;

// Communities
export const USER_AVATAR_API_PATH = `${API_BASE_PATH}/user/avatar`;
// Show or hide when the current user is online (#1187)
export const USER_ONLINE_STATUS_API_PATH = `${API_BASE_PATH}/user/online-status`;
// Show or hide the current user in the member list of their communities (#1466)
export const USER_MEMBER_LIST_API_PATH = `${API_BASE_PATH}/user/member-list`;
// The open "Getting started" cards of the current user (#1398, ADR 0083). WARNING: aligned with ApiRoutes.php
export const USER_GETTING_STARTED_API_PATH = `${API_BASE_PATH}/user/getting-started`;
// The members the current user blocked (#1186)
// The time zone and the pop-up switch of the member (#1476, ADR 0048)
export const USER_TIME_ZONE_API_PATH = `${API_BASE_PATH}/user/time-zone`;
export const USER_NOTIFICATION_SETTINGS_API_PATH = `${API_BASE_PATH}/user/notification-settings`;
export const USER_BLOCKS_API_PATH = `${API_BASE_PATH}/user/blocks`;
// The provider accounts that the member connected (#1385, ADR 0045)
export const USER_IDENTITIES_API_PATH = `${API_BASE_PATH}/user/identities`;
export const USER_FREQUENT_EMOJI_API_PATH = `${API_BASE_PATH}/user/frequent-emoji`;
// "Your events" of the member, in all their communities (#1515). WARNING: aligned with ApiRoutes::USER_EVENTS
export const USER_EVENTS_API_PATH = `${API_BASE_PATH}/user/events`;
// The recordings that the member said yes to, by the event, and "Take me out" (#1941). WARNING: aligned with ApiRoutes::USER_RECORDINGS
export const USER_RECORDINGS_API_PATH = `${API_BASE_PATH}/user/recordings`;
export const USER_RECORDING_API_PATH = `${USER_RECORDINGS_API_PATH}/{eventCuid}`;
export const USER_RECORDING_REQUESTS_API_PATH = `${USER_RECORDING_API_PATH}/requests`;
// "Your programs" of the member, in all their communities (#1868). WARNING: aligned with ApiRoutes::USER_PROGRAMS
export const USER_PROGRAMS_API_PATH = `${API_BASE_PATH}/user/programs`;
// "Your cohorts" (#2063). WARNING: aligned with ApiRoutes::USER_COHORTS
export const USER_COHORTS_API_PATH = `${API_BASE_PATH}/user/cohorts`;
// The reports that the member sent, in all their communities (#1394, ADR 0081). WARNING: aligned with ApiRoutes::USER_REPORTS
export const USER_REPORTS_API_PATH = `${API_BASE_PATH}/user/reports`;
// The decisions about the content or the membership of the member (#1394, slice R2b). WARNING: aligned with ApiRoutes::USER_MODERATION_DECISIONS
export const USER_MODERATION_DECISIONS_API_PATH = `${API_BASE_PATH}/user/moderation-decisions`;
export const COMMUNITY_API_BASE_PATH = `${API_BASE_PATH}/communities`;
// Whether a shared community can take a name (#1136). WARNING: aligned with ApiRoutes.php
export const COMMUNITY_API_IS_NAME_AVAILABLE_PATH = `${COMMUNITY_API_BASE_PATH}/is-name-available`;

export const COMMUNITY_API_PATH_PARAM_COMMUNITY = '{communityCuid}';
export const COMMUNITY_API_PATH = `${API_BASE_PATH}/communities/${COMMUNITY_API_PATH_PARAM_COMMUNITY}`;

// Space groups and spaces (#1173). WARNING: aligned with ApiRoutes.php
export const SPACE_API_PARAM_COMMUNITY = COMMUNITY_API_PATH_PARAM_COMMUNITY;
export const SPACE_API_PARAM_SPACE_GROUP = '{spaceGroupCuid}';
export const SPACE_API_PARAM_SPACE = '{spaceCuid}';
// Moderator rights (#1240)
export const COMMUNITY_MODERATOR_PERMISSIONS_API_PATH = `${COMMUNITY_API_PATH}/moderator-permissions`;
// The owner asks a member to become the owner (#1339, #1910), and the yes of this member
export const COMMUNITY_OWNERSHIP_OFFER_API_PATH = `${COMMUNITY_API_PATH}/ownership-offer`;
export const COMMUNITY_OWNERSHIP_OFFER_ACCEPTANCE_API_PATH = `${COMMUNITY_OWNERSHIP_OFFER_API_PATH}/acceptance`;
export const COMMUNITY_SPACE_GROUPS_API_PATH = `${COMMUNITY_API_PATH}/space-groups`;
export const COMMUNITY_SPACE_GROUPS_REORDER_API_PATH = `${COMMUNITY_SPACE_GROUPS_API_PATH}/reorder`;
export const COMMUNITY_SPACE_GROUP_API_PATH = `${COMMUNITY_SPACE_GROUPS_API_PATH}/${SPACE_API_PARAM_SPACE_GROUP}`;
export const COMMUNITY_SPACE_GROUP_SPACES_REORDER_API_PATH = `${COMMUNITY_SPACE_GROUP_API_PATH}/spaces/reorder`;
export const COMMUNITY_SPACES_API_PATH = `${COMMUNITY_API_PATH}/spaces`;
export const COMMUNITY_SPACE_API_PATH = `${COMMUNITY_SPACES_API_PATH}/${SPACE_API_PARAM_SPACE}`;
// Who is online now (#1187, ADR 0027)
export const COMMUNITY_ONLINE_MEMBERS_API_PATH = `${COMMUNITY_API_PATH}/online-members`;
export const COMMUNITY_SPACE_ONLINE_MEMBERS_API_PATH = `${COMMUNITY_SPACE_API_PATH}/online-members`;

// Resources of resources spaces (ADR 0015)
export const COMMUNITY_SPACE_RESOURCES_API_PATH = `${COMMUNITY_SPACE_API_PATH}/resources`;
export const SPACE_API_PARAM_RESOURCE = '{resourceCuid}';
export const COMMUNITY_SPACE_RESOURCE_API_PATH = `${COMMUNITY_SPACE_RESOURCES_API_PATH}/${SPACE_API_PARAM_RESOURCE}`;
// Comments on resources (#1034)
// Start the capture again (ADR 0018)
export const COMMUNITY_SPACE_RESOURCE_CAPTURE_API_PATH = `${COMMUNITY_SPACE_RESOURCE_API_PATH}/capture`;
export const COMMUNITY_SPACE_RESOURCE_COMMENTS_API_PATH = `${COMMUNITY_SPACE_RESOURCE_API_PATH}/comments`;
export const COMMUNITY_SPACE_RESOURCE_COMMENT_API_PATH = `${COMMUNITY_SPACE_RESOURCE_COMMENTS_API_PATH}/{commentCuid}`;

// Posts (#1174)
export const SPACE_API_PARAM_POST = '{postCuid}';
export const COMMUNITY_SPACE_POSTS_API_PATH = `${COMMUNITY_SPACE_API_PATH}/posts`;
export const COMMUNITY_SPACE_POST_API_PATH = `${COMMUNITY_SPACE_POSTS_API_PATH}/${SPACE_API_PARAM_POST}`;
// Events of events spaces (#1513, ADR 0053). WARNING: aligned with ApiRoutes.php
export const SPACE_API_PARAM_EVENT = '{eventCuid}';
export const COMMUNITY_SPACE_EVENTS_API_PATH = `${COMMUNITY_SPACE_API_PATH}/events`;
export const COMMUNITY_SPACE_EVENT_API_PATH = `${COMMUNITY_SPACE_EVENTS_API_PATH}/${SPACE_API_PARAM_EVENT}`;
export const COMMUNITY_SPACE_EVENT_STATE_API_PATH = `${COMMUNITY_SPACE_EVENT_API_PATH}/state`;
export const COMMUNITY_SPACE_EVENT_DUPLICATE_API_PATH = `${COMMUNITY_SPACE_EVENT_API_PATH}/duplicate`;
// The answer of the member to an event, and the answers that the host and the team read (#1515)
export const COMMUNITY_SPACE_EVENT_ANSWER_API_PATH = `${COMMUNITY_SPACE_EVENT_API_PATH}/answer`;
export const COMMUNITY_SPACE_EVENT_ANSWERS_API_PATH = `${COMMUNITY_SPACE_EVENT_API_PATH}/answers`;
// The replay of an event (#1936)
export const COMMUNITY_SPACE_EVENT_REPLAY_API_PATH = `${COMMUNITY_SPACE_EVENT_API_PATH}/replay`;
// Its stored film (#1937), part by part. The server writes the whole address in the replay
export const COMMUNITY_SPACE_EVENT_REPLAY_FILM_API_PATH = `${COMMUNITY_SPACE_EVENT_REPLAY_API_PATH}/film`;
// A newer replay of the event, until it takes the place of the first one (#1941)
export const COMMUNITY_SPACE_EVENT_REPLAY_NEXT_API_PATH = `${COMMUNITY_SPACE_EVENT_REPLAY_API_PATH}/next`;
// A person who is in that film (#1941): the team takes them out
export const COMMUNITY_SPACE_EVENT_REPLAY_PERSON_API_PATH = `${COMMUNITY_SPACE_EVENT_REPLAY_API_PATH}/people/{userCuid}`;
// A person who did not agree to be in it (#1941): the team answers
export const COMMUNITY_SPACE_EVENT_REPLAY_REQUEST_API_PATH = `${COMMUNITY_SPACE_EVENT_REPLAY_API_PATH}/requests/{replayRequest}`;
// The live room of an event (#1931, ADR 0092)
export const COMMUNITY_SPACE_EVENT_ROOM_API_PATH = `${COMMUNITY_SPACE_EVENT_API_PATH}/room`;
export const COMMUNITY_SPACE_EVENT_ROOM_SESSIONS_API_PATH = `${COMMUNITY_SPACE_EVENT_ROOM_API_PATH}/sessions`;
export const COMMUNITY_SPACE_EVENT_ROOM_END_API_PATH = `${COMMUNITY_SPACE_EVENT_ROOM_API_PATH}/end`;
export const COMMUNITY_SPACE_EVENT_ROOM_PLACE_API_PATH = `${COMMUNITY_SPACE_EVENT_ROOM_API_PATH}/place`;
export const COMMUNITY_SPACE_EVENT_ROOM_UNUSED_PLACE_API_PATH = `${COMMUNITY_SPACE_EVENT_ROOM_PLACE_API_PATH}/unused`;
export const COMMUNITY_SPACE_EVENT_ROOM_PERSON_API_PATH = `${COMMUNITY_SPACE_EVENT_ROOM_API_PATH}/people/{userCuid}`;
export const COMMUNITY_SPACE_EVENT_ROOM_HANDS_API_PATH = `${COMMUNITY_SPACE_EVENT_ROOM_API_PATH}/hands`;
export const COMMUNITY_SPACE_EVENT_ROOM_GROUPS_API_PATH = `${COMMUNITY_SPACE_EVENT_ROOM_API_PATH}/groups`;
// The limits of the small groups (#2048). WARNING: aligned with Constants.php
export const ROOM_GROUPS = { minPeople: 4, maxGroups: 10, maxMinutes: 60, minSize: 2, maxSize: 8 } as const;
export const COMMUNITY_SPACE_EVENT_ROOM_RECORDING_API_PATH = `${COMMUNITY_SPACE_EVENT_ROOM_API_PATH}/recording`;
// "Not this time", about the recording that the event plans
export const COMMUNITY_SPACE_EVENT_ROOM_RECORDING_SKIP_API_PATH = `${COMMUNITY_SPACE_EVENT_ROOM_RECORDING_API_PATH}/skip`;
export const COMMUNITY_SPACE_EVENT_ROOM_ANSWER_API_PATH = `${COMMUNITY_SPACE_EVENT_ROOM_API_PATH}/answer`;
// The calendar file of an event, for a member (#1515): a plain link downloads it
export const COMMUNITY_SPACE_EVENT_CALENDAR_FILE_API_PATH = `${COMMUNITY_SPACE_EVENT_API_PATH}/calendar-file`;
// The comments of an event (#1516), as the comments of a resource. No reaction on the event itself
export const COMMUNITY_SPACE_EVENT_COMMENTS_API_PATH = `${COMMUNITY_SPACE_EVENT_API_PATH}/comments`;
export const COMMUNITY_SPACE_EVENT_COMMENT_API_PATH = `${COMMUNITY_SPACE_EVENT_COMMENTS_API_PATH}/{commentCuid}`;
export const COMMUNITY_SPACE_EVENT_COMMENT_REACTIONS_API_PATH = `${COMMUNITY_SPACE_EVENT_COMMENT_API_PATH}/reactions`;
export const COMMUNITY_EVENTS_API_PATH = `${COMMUNITY_API_PATH}/events`;
// Messages of chat spaces (#1185)
export const SPACE_API_PARAM_MESSAGE = '{messageCuid}';
export const COMMUNITY_SPACE_MESSAGES_API_PATH = `${COMMUNITY_SPACE_API_PATH}/messages`;
export const COMMUNITY_SPACE_MESSAGES_READ_API_PATH = `${COMMUNITY_SPACE_MESSAGES_API_PATH}/read`;
export const COMMUNITY_SPACE_MESSAGE_API_PATH = `${COMMUNITY_SPACE_MESSAGES_API_PATH}/${SPACE_API_PARAM_MESSAGE}`;
export const COMMUNITY_SPACE_MESSAGE_THREAD_API_PATH = `${COMMUNITY_SPACE_MESSAGE_API_PATH}/thread`;
export const COMMUNITY_SPACE_MESSAGE_REACTIONS_API_PATH = `${COMMUNITY_SPACE_MESSAGE_API_PATH}/reactions`;
// The chat of the live sessions of an event (#1935, ADR 0103), as the messages of a chat space
export const COMMUNITY_SPACE_EVENT_MESSAGES_API_PATH = `${COMMUNITY_SPACE_EVENT_API_PATH}/messages`;
export const COMMUNITY_SPACE_EVENT_MESSAGE_API_PATH = `${COMMUNITY_SPACE_EVENT_MESSAGES_API_PATH}/${SPACE_API_PARAM_MESSAGE}`;
export const COMMUNITY_SPACE_EVENT_MESSAGE_THREAD_API_PATH = `${COMMUNITY_SPACE_EVENT_MESSAGE_API_PATH}/thread`;
export const COMMUNITY_SPACE_EVENT_MESSAGE_REACTIONS_API_PATH = `${COMMUNITY_SPACE_EVENT_MESSAGE_API_PATH}/reactions`;
// Direct messages (#1186, ADR 0028)
export const CONVERSATION_API_PARAM_CONVERSATION = '{conversationCuid}';
export const COMMUNITY_CONVERSATIONS_API_PATH = `${COMMUNITY_API_PATH}/conversations`;
export const COMMUNITY_CONVERSATION_API_PATH = `${COMMUNITY_CONVERSATIONS_API_PATH}/${CONVERSATION_API_PARAM_CONVERSATION}`;
export const COMMUNITY_CONVERSATION_MESSAGES_API_PATH = `${COMMUNITY_CONVERSATION_API_PATH}/messages`;
export const COMMUNITY_CONVERSATION_READ_API_PATH = `${COMMUNITY_CONVERSATION_API_PATH}/read`;
export const COMMUNITY_CONVERSATION_PARTICIPATION_API_PATH = `${COMMUNITY_CONVERSATION_API_PATH}/participation`;
export const COMMUNITY_CONVERSATION_MESSAGE_API_PATH = `${COMMUNITY_CONVERSATION_MESSAGES_API_PATH}/${SPACE_API_PARAM_MESSAGE}`;
export const COMMUNITY_CONVERSATION_MESSAGE_REACTIONS_API_PATH = `${COMMUNITY_CONVERSATION_MESSAGE_API_PATH}/reactions`;
// Notifications of the current member, in every community (#1474, #1484, ADR 0042)
export const NOTIFICATION_API_PARAM_NOTIFICATION = '{notificationCuid}';
export const NOTIFICATIONS_API_PATH = `${API_BASE_PATH}/notifications`;
export const NOTIFICATIONS_COUNT_API_PATH = `${NOTIFICATIONS_API_PATH}/count`;
export const NOTIFICATIONS_SEEN_API_PATH = `${NOTIFICATIONS_API_PATH}/seen`;
export const NOTIFICATION_API_PATH = `${NOTIFICATIONS_API_PATH}/${NOTIFICATION_API_PARAM_NOTIFICATION}`;
export const NOTIFICATION_READ_API_PATH = `${NOTIFICATION_API_PATH}/read`;
export const NOTIFICATION_UNREAD_API_PATH = `${NOTIFICATION_API_PATH}/unread`;
// "I am caught up" (#1497): the open rows of "Following" are read
export const NOTIFICATIONS_CAUGHT_UP_API_PATH = `${NOTIFICATIONS_API_PATH}/caught-up`;
// The email status of the current member and "Try this address again" (#1478). WARNING: aligned with ApiRoutes
export const NOTIFICATIONS_EMAIL_STATUS_API_PATH = `${NOTIFICATIONS_API_PATH}/email-status`;
export const NOTIFICATIONS_EMAIL_SUPPRESSION_API_PATH = `${NOTIFICATIONS_API_PATH}/email-suppression`;
// The settings of the notification email and "Pause all email" (#1393). WARNING: aligned with ApiRoutes
export const NOTIFICATIONS_EMAIL_SETTINGS_API_PATH = `${NOTIFICATIONS_API_PATH}/email-settings`;
export const NOTIFICATIONS_EMAIL_PAUSE_API_PATH = `${NOTIFICATIONS_API_PATH}/email-pause`;
// "Stop all email from this community", for the current member (#1393). WARNING: aligned with ApiRoutes
export const COMMUNITY_EMAIL_STOP_API_PATH = `${COMMUNITY_API_PATH}/email-stop`;
// WARNING: aligned with App\Enums\KnowiiNotificationEmailRhythm and App\Enums\KnowiiNotificationEmailPause
export const NOTIFICATION_EMAIL_RHYTHMS = ['soon', 'twice_a_day', 'never'] as const;
export const NOTIFICATION_EMAIL_PAUSES = ['two_weeks', 'one_month'] as const;
// The data of the "Catch up" card, and the visit of a space (#1476, ADR 0048)
export const COMMUNITY_CATCH_UP_API_PATH = `${COMMUNITY_API_PATH}/catch-up`;
export const COMMUNITY_SPACE_VISIT_API_PATH = `${COMMUNITY_SPACE_API_PATH}/visit`;
// The page "Notifications" of the member (#1476)
export const NOTIFICATIONS_URL = 'notifications.index';
// The levels of the current member for the spaces of a community, and for one space (#1497)
export const COMMUNITY_NOTIFICATION_LEVELS_API_PATH = `${COMMUNITY_API_PATH}/notification-levels`;
export const COMMUNITY_SPACE_NOTIFICATION_LEVEL_API_PATH = `${COMMUNITY_SPACE_API_PATH}/notification-level`;
// The lock screen of a space and its switch "show locked" (#1421, ADR 0082)
export const COMMUNITY_SPACE_LOCK_SCREEN_API_PATH = `${COMMUNITY_SPACE_API_PATH}/lock-screen`;
// The follow state of a post thread and of a chat thread: read (GET), follow (PUT), stop following (DELETE), mute (PUT /mute) and its undo (DELETE /mute)
export const COMMUNITY_SPACE_POST_FOLLOW_API_PATH = `${COMMUNITY_SPACE_POST_API_PATH}/follow`;
export const COMMUNITY_SPACE_POST_MUTE_API_PATH = `${COMMUNITY_SPACE_POST_API_PATH}/mute`;
export const COMMUNITY_SPACE_MESSAGE_FOLLOW_API_PATH = `${COMMUNITY_SPACE_MESSAGE_API_PATH}/follow`;
export const COMMUNITY_SPACE_MESSAGE_MUTE_API_PATH = `${COMMUNITY_SPACE_MESSAGE_API_PATH}/mute`;
// Notifications per page (WARNING: aligned with Constants::NOTIFICATIONS_PER_PAGE)
export const NOTIFICATIONS_PER_PAGE = 20;
// Pages of page spaces (#1179)
export const SPACE_API_PARAM_PAGE = '{pageCuid}';
export const COMMUNITY_SPACE_PAGES_API_PATH = `${COMMUNITY_SPACE_API_PATH}/pages`;
export const COMMUNITY_SPACE_PAGES_ORDER_API_PATH = `${COMMUNITY_SPACE_PAGES_API_PATH}/order`;
export const COMMUNITY_SPACE_PAGE_API_PATH = `${COMMUNITY_SPACE_PAGES_API_PATH}/${SPACE_API_PARAM_PAGE}`;
// Course progress of the current member (#1304)
export const COMMUNITY_SPACE_PROGRESS_API_PATH = `${COMMUNITY_SPACE_API_PATH}/progress`;
// Supplementary materials of course spaces (#1336). WARNING: aligned with ApiRoutes.php
export const SPACE_API_PARAM_MATERIAL = '{materialCuid}';
export const COMMUNITY_SPACE_MATERIALS_API_PATH = `${COMMUNITY_SPACE_API_PATH}/materials`;
export const COMMUNITY_SPACE_MATERIALS_ORDER_API_PATH = `${COMMUNITY_SPACE_MATERIALS_API_PATH}/order`;
export const COMMUNITY_SPACE_MATERIAL_API_PATH = `${COMMUNITY_SPACE_MATERIALS_API_PATH}/${SPACE_API_PARAM_MATERIAL}`;
export const COMMUNITY_SPACE_MATERIAL_DOWNLOAD_API_PATH = `${COMMUNITY_SPACE_MATERIAL_API_PATH}/download`;
export const COMMUNITY_SPACE_PAGE_PROGRESS_API_PATH = `${COMMUNITY_SPACE_PAGE_API_PATH}/progress`;
// The comments of a lesson or a page, and their switch (#1440)
export const COMMUNITY_SPACE_PAGE_COMMENTS_API_PATH = `${COMMUNITY_SPACE_PAGE_API_PATH}/comments`;
export const COMMUNITY_SPACE_PAGE_COMMENT_API_PATH = `${COMMUNITY_SPACE_PAGE_COMMENTS_API_PATH}/{commentCuid}`;
export const COMMUNITY_SPACE_PAGE_COMMENT_REACTIONS_API_PATH = `${COMMUNITY_SPACE_PAGE_COMMENT_API_PATH}/reactions`;
export const COMMUNITY_SPACE_PAGE_COMMENTS_CLOSED_API_PATH = `${COMMUNITY_SPACE_PAGE_API_PATH}/comments-closed`;
// The free previews (#1881, ADR 0086): the mark of a page, what every member reads, and the own mark of a member
export const COMMUNITY_SPACE_PAGE_FREE_PREVIEW_API_PATH = `${COMMUNITY_SPACE_PAGE_API_PATH}/free-preview`;
export const COMMUNITY_FREE_PREVIEWS_API_PATH = `${COMMUNITY_API_PATH}/free-previews`;
export const COMMUNITY_FREE_PREVIEW_API_PATH = `${COMMUNITY_FREE_PREVIEWS_API_PATH}/${SPACE_API_PARAM_PAGE}`;
export const COMMUNITY_FREE_PREVIEW_DONE_API_PATH = `${COMMUNITY_FREE_PREVIEW_API_PATH}/done`;
export const COMMUNITY_OWN_MARK_API_PATH = `${COMMUNITY_API_PATH}/own-marks/${SPACE_API_PARAM_PAGE}`;
// The quiz of a lesson (#1335). WARNING: aligned with ApiRoutes.php
export const COMMUNITY_SPACE_PAGE_QUIZ_API_PATH = `${COMMUNITY_SPACE_PAGE_API_PATH}/quiz`;
export const COMMUNITY_SPACE_PAGE_QUIZ_ATTEMPTS_API_PATH = `${COMMUNITY_SPACE_PAGE_QUIZ_API_PATH}/attempts`;
export const COMMUNITY_SPACE_POST_PIN_API_PATH = `${COMMUNITY_SPACE_POST_API_PATH}/pin`;

// Markdown preview (same rendering as the saved content)
export const MARKDOWN_PREVIEW_API_PATH = `${API_BASE_PATH}/markdown/preview`;

// Comments (#1175)
export const SPACE_API_PARAM_COMMENT = '{commentCuid}';
export const COMMUNITY_SPACE_POST_COMMENTS_API_PATH = `${COMMUNITY_SPACE_POST_API_PATH}/comments`;
export const COMMUNITY_SPACE_POST_COMMENT_API_PATH = `${COMMUNITY_SPACE_POST_COMMENTS_API_PATH}/${SPACE_API_PARAM_COMMENT}`;

// Members (#1177: mention autocomplete, #1242: member management). WARNING: aligned with ApiRoutes.php
export const COMMUNITY_MEMBERS_API_PATH = `${COMMUNITY_API_PATH}/members`;
export const COMMUNITY_API_PARAM_MEMBER = '{memberCuid}';
export const COMMUNITY_MEMBER_API_PATH = `${COMMUNITY_MEMBERS_API_PATH}/${COMMUNITY_API_PARAM_MEMBER}`;

// The search of a community, one route for each kind of text (#123, ADR 0099). WARNING: aligned with ApiRoutes.php
export const COMMUNITY_SEARCH_POSTS_API_PATH = `${COMMUNITY_API_PATH}/search/posts`;
export const COMMUNITY_SEARCH_PAGES_API_PATH = `${COMMUNITY_API_PATH}/search/pages`;
export const COMMUNITY_SEARCH_COMMENTS_API_PATH = `${COMMUNITY_API_PATH}/search/comments`;

// The membership of the current user: DELETE to leave the community (#1338), POST to join an open community (#1486)
export const COMMUNITY_MEMBERSHIP_API_PATH = `${COMMUNITY_API_PATH}/membership`;
// The newest reasons for access that ended, for each member of a group (#1452). WARNING: aligned with AccessReasonFor::MAX_ENDED
export const MAX_ENDED_ACCESS_REASONS = 20;
// The access groups of the current user in the community, with their reasons (#1452). WARNING: aligned with ApiRoutes.php
export const COMMUNITY_MEMBERSHIP_ACCESS_API_PATH = `${COMMUNITY_MEMBERSHIP_API_PATH}/access`;
// Who can join the community, and the people whom a manager removed (#1486). WARNING: aligned with ApiRoutes.php
export const COMMUNITY_JOIN_POLICY_API_PATH = `${COMMUNITY_API_PATH}/join-policy`;
// Nobody new for some days (#1910): PUT starts it, DELETE ends it. WARNING: aligned with ApiRoutes.php and Constants::JOIN_PAUSE_DAYS
export const COMMUNITY_JOIN_PAUSE_API_PATH = `${COMMUNITY_API_PATH}/join-pause`;
export const JOIN_PAUSE_DAYS = 7;
// The `metadata.reason` of a join during a pause. WARNING: aligned with JoinPausedException::REASON
export const JOINS_PAUSED_REASON = 'joins_paused';
// The setting "New members" (#1398, ADR 0083): the access groups of every new member and the landing space. WARNING: aligned with ApiRoutes.php
export const COMMUNITY_ONBOARDING_API_PATH = `${COMMUNITY_API_PATH}/onboarding`;
// How much the files of the community take (#1909)
export const COMMUNITY_STORAGE_API_PATH = `${COMMUNITY_API_PATH}/storage`;
// The plan of the community, and how much it uses (#1910). WARNING: aligned with ApiRoutes.php
export const COMMUNITY_PLAN_API_PATH = `${COMMUNITY_API_PATH}/plan`;
// The "Getting started" card of the current member (#1398, ADR 0083). WARNING: aligned with ApiRoutes.php
export const COMMUNITY_GETTING_STARTED_API_PATH = `${COMMUNITY_API_PATH}/getting-started`;
// Search engines may index the public spaces (#1487). WARNING: aligned with ApiRoutes.php
export const COMMUNITY_INDEXING_API_PATH = `${COMMUNITY_API_PATH}/indexing`;
export const COMMUNITY_JOIN_BLOCKS_API_PATH = `${COMMUNITY_API_PATH}/join-blocks`;
export const COMMUNITY_JOIN_BLOCK_API_PATH = `${COMMUNITY_JOIN_BLOCKS_API_PATH}/{memberCuid}`;
// A member reports an item, and withdraws their report (#1394, ADR 0081). WARNING: aligned with ApiRoutes.php
export const COMMUNITY_REPORTS_API_PATH = `${COMMUNITY_API_PATH}/reports`;
export const COMMUNITY_API_PARAM_REPORT = '{reportCuid}';
export const COMMUNITY_REPORT_API_PATH = `${COMMUNITY_REPORTS_API_PATH}/${COMMUNITY_API_PARAM_REPORT}`;
// The comments of the lessons, for the people who manage them (#1440). WARNING: aligned with ApiRoutes::COMMUNITY_LESSON_COMMENTS
export const COMMUNITY_LESSON_COMMENTS_API_PATH = `${COMMUNITY_API_PATH}/lesson-comments`;
export const COMMUNITY_LESSON_COMMENT_SETTLED_API_PATH = `${COMMUNITY_LESSON_COMMENTS_API_PATH}/{commentCuid}/settled`;
// The queue of the team (#1394). WARNING: aligned with ApiRoutes::COMMUNITY_MODERATION_CASES
export const COMMUNITY_MODERATION_CASES_API_PATH = `${COMMUNITY_API_PATH}/moderation-cases`;
export const COMMUNITY_MODERATION_CASES_COUNT_API_PATH = `${COMMUNITY_MODERATION_CASES_API_PATH}/count`;
export const COMMUNITY_API_PARAM_MODERATION_CASE = '{moderationCaseCuid}';
export const COMMUNITY_MODERATION_CASE_API_PATH = `${COMMUNITY_MODERATION_CASES_API_PATH}/${COMMUNITY_API_PARAM_MODERATION_CASE}`;
// The decision of the team on one case (#1394, slice R2b). WARNING: aligned with ApiRoutes::COMMUNITY_MODERATION_CASE_DECISION
export const COMMUNITY_MODERATION_CASE_DECISION_API_PATH = `${COMMUNITY_MODERATION_CASE_API_PATH}/decision`;
export const COMMUNITY_INVITATIONS_API_PATH = `${COMMUNITY_API_PATH}/invitations`;
export const COMMUNITY_API_PARAM_INVITATION = '{invitationCuid}';
export const COMMUNITY_INVITATION_API_PATH = `${COMMUNITY_INVITATIONS_API_PATH}/${COMMUNITY_API_PARAM_INVITATION}`;
// The largest page of the pending invitations (#1390). WARNING: aligned with MAX_INVITATIONS_PAGE_LIMIT (Constants.php)
export const MAX_INVITATIONS_PAGE_LIMIT = 1000;
// The pending invitations of the settings load this many at a time (#1390)
export const INVITATIONS_PAGE_SIZE = 20;
// Invitations from a file (#1390, ADR 0061). WARNING: aligned with ApiRoutes.php and Constants.php
export const COMMUNITY_INVITATION_IMPORTS_API_PATH = `${COMMUNITY_API_PATH}/invitation-imports`;
export const COMMUNITY_API_PARAM_INVITATION_IMPORT = '{invitationImport}';
export const COMMUNITY_INVITATION_IMPORT_API_PATH = `${COMMUNITY_INVITATION_IMPORTS_API_PATH}/${COMMUNITY_API_PARAM_INVITATION_IMPORT}`;
export const COMMUNITY_INVITATION_IMPORT_ROWS_API_PATH = `${COMMUNITY_INVITATION_IMPORT_API_PATH}/rows`;
export const COMMUNITY_INVITATION_IMPORT_CONFIRM_API_PATH = `${COMMUNITY_INVITATION_IMPORT_API_PATH}/confirm`;
export const COMMUNITY_INVITATION_IMPORT_RESEND_API_PATH = `${COMMUNITY_INVITATION_IMPORT_API_PATH}/resend`;
export const MAX_INVITATION_IMPORT_ROWS = 1000;
export const MAX_INVITATION_IMPORT_KILOBYTES = 1024;
export const MAX_INVITATION_IMPORT_COLUMNS = 20;
export const MAX_INVITATION_IMPORT_CELL_LENGTH = 1000;
export const INVITATION_IMPORT_RESEND_AFTER_DAYS = 3;
export const INVITATION_IMPORTS_PER_MINUTE = 5;
// The reason in the metadata of a 409: a file finds no room. WARNING: aligned with StorageFullException::REASON
export const STORAGE_FULL_REASON = 'storage_full';
// The reason in the metadata of a 503: the place of the files does not answer. WARNING: aligned with StorageUnavailableException::REASON
export const STORAGE_UNAVAILABLE_REASON = 'storage_unavailable';
// The reasons in the metadata of a 403 (#1910): the plan of the community does not give it, for a person who reads the plan and for
// everybody else, or a number is reached, for every reader. WARNING: aligned with PlanRefusalException.php
export const PLAN_REQUIRED_REASON = 'plan_required';
export const NOT_AVAILABLE_REASON = 'not_available';
export const LIMIT_REACHED_REASON = 'limit_reached';
// The page "Storage" of a community (#1909, routes/web.php)
export const COMMUNITY_STORAGE_URL = 'communities.storage';
// The page "Plan" of a community (#1910, routes/web.php)
export const COMMUNITY_PLAN_URL = 'communities.plan';
// The web pages of the invitations from a file (routes/web.php)
export const INVITATION_IMPORTS_URL = 'invitation-imports.index';
export const INVITATION_IMPORT_URL = 'invitation-imports.show';
// The file that the page "Invite from a file" offers as a template (public/templates)
export const INVITATION_IMPORT_TEMPLATE_PATH = '/templates/invitations.csv';
// The members of one page of the member management and of the member directory (#148). WARNING: aligned with
// COMMUNITY_MEMBERS_PAGE_SIZE (Constants.php)
export const COMMUNITY_MEMBERS_PAGE_SIZE = 20;
// The search text of a member list: the server keeps its first characters (#148). WARNING: aligned with
// MEMBER_SEARCH_MAX_LENGTH (Constants.php)
export const MEMBER_SEARCH_MAX_LENGTH = 100;
// The results that one "Load more" of the search adds, the results of each kind when the page shows them all (#123), and the most that
// a question gives. WARNING: aligned with SEARCH_PAGE_SIZE and SEARCH_FIRST_RESULTS (Constants.php), and MOST (SearchLists.php)
export const SEARCH_PAGE_SIZE = 20;
export const SEARCH_FIRST_RESULTS = 3;
export const SEARCH_MOST = 500;
// The signs of a question that its address holds. The server reads the first 100 of them, and a web server refuses an address of more than 8 KB
export const SEARCH_QUESTION_MAX_LENGTH = 500;

// Access groups (#1241, ADR 0025). WARNING: aligned with ApiRoutes.php and Constants.php
export const COMMUNITY_ACCESS_GROUPS_API_PATH = `${COMMUNITY_API_PATH}/access-groups`;
export const COMMUNITY_API_PARAM_ACCESS_GROUP = '{accessGroupCuid}';
export const COMMUNITY_ACCESS_GROUP_API_PATH = `${COMMUNITY_ACCESS_GROUPS_API_PATH}/${COMMUNITY_API_PARAM_ACCESS_GROUP}`;
export const COMMUNITY_ACCESS_GROUP_MEMBERS_API_PATH = `${COMMUNITY_ACCESS_GROUP_API_PATH}/members`;
export const COMMUNITY_ACCESS_GROUP_MEMBER_API_PATH = `${COMMUNITY_ACCESS_GROUP_MEMBERS_API_PATH}/${COMMUNITY_API_PARAM_MEMBER}`;
// The reasons of the members for their access groups, one by one (#1452, ADR 0088)
export const COMMUNITY_API_PARAM_ACCESS_GRANT = '{accessGrantCuid}';
export const COMMUNITY_ACCESS_GRANTS_API_PATH = `${COMMUNITY_API_PATH}/access-grants`;
export const COMMUNITY_ACCESS_GRANT_API_PATH = `${COMMUNITY_ACCESS_GRANTS_API_PATH}/${COMMUNITY_API_PARAM_ACCESS_GRANT}`;
export const COMMUNITY_ACCESS_GROUP_SPACE_GROUPS_API_PATH = `${COMMUNITY_ACCESS_GROUP_API_PATH}/space-groups`;
// The entitlement keys that give an access group (#1386, ADR 0047)
export const COMMUNITY_ACCESS_GROUP_RULES_API_PATH = `${COMMUNITY_ACCESS_GROUP_API_PATH}/rules`;
// WARNING: aligned with Constants.php (MAX_LENGTH_ENTITLEMENT_KEY, ENTITLEMENT_KEY_PATTERN, MAX_ENTITLEMENT_RULES_PER_GROUP)
export const MAX_LENGTH_ENTITLEMENT_KEY = 100;
export const ENTITLEMENT_KEY_PATTERN = /^[A-Za-z0-9._-]+$/;
export const MAX_ENTITLEMENT_RULES_PER_GROUP = 20;
// Programs (#1861, ADR 0085). WARNING: aligned with ApiRoutes.php
export const COMMUNITY_PROGRAMS_API_PATH = `${COMMUNITY_API_PATH}/programs`;
export const COMMUNITY_PROGRAMS_REORDER_API_PATH = `${COMMUNITY_PROGRAMS_API_PATH}/reorder`;
export const COMMUNITY_API_PARAM_PROGRAM = '{programCuid}';
export const COMMUNITY_PROGRAM_API_PATH = `${COMMUNITY_PROGRAMS_API_PATH}/${COMMUNITY_API_PARAM_PROGRAM}`;
export const COMMUNITY_PROGRAM_PATH_API_PATH = `${COMMUNITY_PROGRAM_API_PATH}/path`;
export const COMMUNITY_PROGRAM_PUBLISH_API_PATH = `${COMMUNITY_PROGRAM_API_PATH}/publish`;
export const COMMUNITY_PROGRAM_UNPUBLISH_API_PATH = `${COMMUNITY_PROGRAM_API_PATH}/unpublish`;
export const COMMUNITY_PROGRAM_ARCHIVE_API_PATH = `${COMMUNITY_PROGRAM_API_PATH}/archive`;
export const COMMUNITY_PROGRAM_CHECK_API_PATH = `${COMMUNITY_PROGRAM_API_PATH}/check`;
export const COMMUNITY_PROGRAM_TARGETS_API_PATH = `${COMMUNITY_API_PATH}/program-targets`;
export const COMMUNITY_PROGRAM_TARGETS_AT_API_PATH = `${COMMUNITY_PROGRAM_TARGETS_API_PATH}/at`;
export const COMMUNITY_API_PARAM_COURSE = '{courseCuid}';
export const COMMUNITY_PROGRAM_FROM_COURSE_API_PATH = `${COMMUNITY_PROGRAMS_API_PATH}/from-course/${COMMUNITY_API_PARAM_COURSE}`;
export const COMMUNITY_PROGRAM_TARGET_COURSE_API_PATH = `${COMMUNITY_PROGRAM_TARGETS_API_PATH}/course/${COMMUNITY_API_PARAM_COURSE}`;
export const COMMUNITY_PROGRAM_ENROLMENT_API_PATH = `${COMMUNITY_PROGRAM_API_PATH}/enrolment`;
export const COMMUNITY_API_PARAM_PROGRAM_STEP = '{stepCuid}';
export const COMMUNITY_PROGRAM_STEP_MARK_API_PATH = `${COMMUNITY_PROGRAM_API_PATH}/steps/${COMMUNITY_API_PARAM_PROGRAM_STEP}/mark`;
export const COMMUNITY_API_PARAM_PROGRAM_STAGE = '{stageCuid}';
export const COMMUNITY_PROGRAM_STAGE_MARKS_API_PATH = `${COMMUNITY_PROGRAM_API_PATH}/stages/${COMMUNITY_API_PARAM_PROGRAM_STAGE}/marks`;
export const COMMUNITY_PROGRAM_STAGE_RESULT_API_PATH = `${COMMUNITY_PROGRAM_API_PATH}/stages/${COMMUNITY_API_PARAM_PROGRAM_STAGE}/result`;
// The cohorts of a program (#2062, ADR 0108)
export const COMMUNITY_PROGRAM_COHORTS_API_PATH = `${COMMUNITY_PROGRAM_API_PATH}/cohorts`;
export const COMMUNITY_API_PARAM_COHORT = '{cohortCuid}';
export const COMMUNITY_PROGRAM_COHORT_API_PATH = `${COMMUNITY_PROGRAM_COHORTS_API_PATH}/${COMMUNITY_API_PARAM_COHORT}`;
export const COMMUNITY_PROGRAM_COHORT_OPEN_API_PATH = `${COMMUNITY_PROGRAM_COHORT_API_PATH}/open`;
export const COMMUNITY_PROGRAM_COHORT_CLOSE_API_PATH = `${COMMUNITY_PROGRAM_COHORT_API_PATH}/close`;
export const COMMUNITY_PROGRAM_COHORT_HOSTS_API_PATH = `${COMMUNITY_PROGRAM_COHORT_API_PATH}/hosts`;
// The steps that are closed for its people, and the spaces that it opens (#2064)
export const COMMUNITY_PROGRAM_COHORTS_CHECK_API_PATH = `${COMMUNITY_PROGRAM_COHORTS_API_PATH}/check`;
export const COMMUNITY_PROGRAM_COHORT_CHECK_API_PATH = `${COMMUNITY_PROGRAM_COHORT_API_PATH}/check`;
export const COMMUNITY_PROGRAM_COHORT_OPEN_SPACES_API_PATH = `${COMMUNITY_PROGRAM_COHORT_API_PATH}/open-spaces`;
// Its people (#2063)
export const COMMUNITY_PROGRAM_COHORT_ENTRY_API_PATH = `${COMMUNITY_PROGRAM_COHORT_API_PATH}/entry`;
export const COMMUNITY_PROGRAM_COHORT_PLACE_DECLINE_API_PATH = `${COMMUNITY_PROGRAM_COHORT_API_PATH}/place/decline`;
export const COMMUNITY_PROGRAM_COHORT_PLACES_API_PATH = `${COMMUNITY_PROGRAM_COHORT_API_PATH}/places`;
export const COMMUNITY_PROGRAM_COHORT_PEOPLE_API_PATH = `${COMMUNITY_PROGRAM_COHORT_API_PATH}/people`;
// Member tags (#1389, ADR 0060). WARNING: aligned with ApiRoutes.php and Constants.php
export const COMMUNITY_MEMBER_TAGS_API_PATH = `${COMMUNITY_API_PATH}/member-tags`;
export const COMMUNITY_API_PARAM_MEMBER_TAG = '{memberTagCuid}';
export const COMMUNITY_MEMBER_TAG_API_PATH = `${COMMUNITY_MEMBER_TAGS_API_PATH}/${COMMUNITY_API_PARAM_MEMBER_TAG}`;
export const COMMUNITY_MEMBER_TAG_MEMBERS_API_PATH = `${COMMUNITY_MEMBER_TAG_API_PATH}/members`;
export const COMMUNITY_MEMBER_TAG_MEMBER_API_PATH = `${COMMUNITY_MEMBER_TAG_MEMBERS_API_PATH}/${COMMUNITY_API_PARAM_MEMBER}`;
// The query parameter of the filter of the member list by a tag (T3, #1389)
export const COMMUNITY_MEMBERS_PARAM_MEMBER_TAG = 'memberTag';
export const MIN_LENGTH_MEMBER_TAG_NAME = 2;
export const MAX_LENGTH_MEMBER_TAG_NAME = 32;
export const MAX_MEMBER_TAGS_PER_COMMUNITY = 100;
export const MAX_MEMBER_TAGS_PER_MEMBER = 20;
export const MIN_LENGTH_ACCESS_GROUP_NAME = 2;
export const MAX_LENGTH_ACCESS_GROUP_NAME = 64;
export const MAX_LENGTH_ACCESS_GROUP_DESCRIPTION = 500;
// WARNING: aligned with MAX_ACCESS_GROUPS_PER_COMMUNITY (Constants.php)
export const MAX_ACCESS_GROUPS_PER_COMMUNITY = 50;
// The dates of an access (#1452, ADR 0088). WARNING: aligned with MAX_ACCESS_DAYS and MAX_ACCESS_YEARS (Constants.php)
export const MAX_ACCESS_DAYS = 365;
export const MAX_ACCESS_YEARS = 10;
// Invite links (#1391, ADR 0062). WARNING: aligned with ApiRoutes.php and Constants.php
export const COMMUNITY_INVITE_LINKS_API_PATH = `${COMMUNITY_API_PATH}/invite-links`;
export const COMMUNITY_API_PARAM_INVITE_LINK = '{inviteLinkCuid}';
export const COMMUNITY_INVITE_LINK_API_PATH = `${COMMUNITY_INVITE_LINKS_API_PATH}/${COMMUNITY_API_PARAM_INVITE_LINK}`;
export const COMMUNITY_INVITE_LINK_USES_API_PATH = `${COMMUNITY_INVITE_LINK_API_PATH}/uses`;
export const INVITE_LINK_API_PARAM_TOKEN = '{inviteLinkToken}';
export const INVITE_LINK_API_PATH = `${API_BASE_PATH}/invite-links/${INVITE_LINK_API_PARAM_TOKEN}`;
export const INVITE_LINK_MEMBERSHIP_API_PATH = `${INVITE_LINK_API_PATH}/membership`;
export const MIN_LENGTH_INVITE_LINK_NAME = 2;
export const MAX_LENGTH_INVITE_LINK_NAME = 64;
export const MAX_INVITE_LINKS_PER_COMMUNITY = 50;
export const MAX_INVITE_LINK_USES = 10000;
export const INVITE_LINK_READS_PER_MINUTE = 20;
export const MENTION_SUGGESTIONS_LIMIT = 8;

// Image uploads (#1178)
export const COMMUNITY_UPLOADS_API_PATH = `${COMMUNITY_API_PATH}/uploads`;
