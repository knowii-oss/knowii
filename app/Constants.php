<?php

namespace App;

class Constants
{
    public const int MIN_LENGTH_USER_USERNAME = 3;

    public const int MAX_LENGTH_USER_USERNAME = 36;

    public const string ALLOWED_USER_USERNAME_INPUT_CHARACTERS = 'a-zA-Z-\s '; // Used to allow providing user name as input to derive the username. There, spaces are allowed

    public const string ALLOWED_USER_USERNAME_CHARACTERS_REGEX = '/^[a-zA-Z0-9-]+$/';

    public const int MAX_LENGTH_USER_NAME = 255;

    public const int MAX_LENGTH_USER_EMAIL = 255;

    public const int MAX_LENGTH_WAITLIST_EMAIL = 255;

    // Name of the hidden field that only bots fill in. WARNING: aligned with WAITLIST_HONEYPOT_FIELD (libs/common constants.ts)
    public const string WAITLIST_HONEYPOT_FIELD = 'website';

    // The sign-up form has the same kind of hidden field (#737)
    public const string SIGNUP_HONEYPOT_FIELD = 'website';

    // Requests of the newsletter form allowed per minute and per IP address (the waitlist form that also used it is gone, #1574)
    public const int WAITLIST_MAX_REQUESTS_PER_MINUTE = 5;

    // Cloudflare documents a maximum length of 2048 characters for Turnstile tokens
    public const int MAX_LENGTH_TURNSTILE_TOKEN = 2048;

    // One line under the name of the member (#1688). WARNING: aligned with MAX_LENGTH_USER_HEADLINE (constants.ts)
    public const int MAX_LENGTH_USER_HEADLINE = 80;

    public const int MAX_LENGTH_USER_BIO = 512;

    public const int MAX_LENGTH_USER_LOCATION = 128;

    public const int MAX_LENGTH_USER_PHONE = 48;

    public const string USER_PHONE_REGEX = '/^[0-9\-+().\/ ]+$/';

    public const int MAX_LENGTH_SLUG = 128;

    // A cuid as an input names a row: lower case letters and digits, a letter first (GeneratesCuid makes 24 of them)
    public const string CUID_PATTERN = '/\A[a-z][a-z0-9]{1,31}\z/';

    public const int MIN_LENGTH_COMMUNITY_NAME = 3;

    public const int MAX_LENGTH_COMMUNITY_NAME = 64;

    public const int MAX_LENGTH_COMMUNITY_DESCRIPTION = 255;

    public const string ALLOWED_COMMUNITY_NAME_CHARACTERS_REGEX = '/^[a-zA-Z0-9-@\' ]+$/';

    public const int MIN_LENGTH_COMMUNITY_RESOURCE_NAME = 3;

    public const int MAX_LENGTH_COMMUNITY_RESOURCE_NAME = 64;

    public const string ALLOWED_COMMUNITY_RESOURCE_NAME_CHARACTERS_REGEX = '/^[a-zA-Z0-9-@,\' ]+$/';

    public const int MAX_LENGTH_COMMUNITY_RESOURCE_DESCRIPTION = 255;

    // Space groups and spaces (#1173). WARNING: aligned with constants.ts (libs/common)
    public const int MIN_LENGTH_SPACE_GROUP_NAME = 2;

    public const int MAX_LENGTH_SPACE_GROUP_NAME = 64;

    public const int MIN_LENGTH_SPACE_NAME = 2;

    public const int MAX_LENGTH_SPACE_NAME = 64;

    public const int MAX_LENGTH_SPACE_DESCRIPTION = 255;

    public const int MAX_LENGTH_SPACE_EMOJI = 16;

    // The space group of a first space, when the request names none (#1575)
    public const string FIRST_SPACE_GROUP_NAME = 'Spaces';

    // Limits the size of a community navigation
    public const int MAX_SPACE_GROUPS_PER_COMMUNITY = 50;

    public const int MAX_SPACES_PER_COMMUNITY = 200;

    // Why a community has a plan or an exemption, and why it ended (#1910): one line that its owner reads
    public const int MAX_LENGTH_PLAN_REASON = 500;

    // Pages of one pages space or course (ADR 0073)
    public const int MAX_PAGES_PER_SPACE = 500;

    // The free previews of one space (#1881, ADR 0086). WARNING: aligned with constants.ts (libs/common)
    public const int MAX_FREE_PREVIEWS_PER_SPACE = 20;

    /**
     * The validation rule of every web address that a person writes: an absolute http or https address. The pages show an
     * address as a link only when it is one (`safeHttpUrl()`), and `validation.url` gives the words of the error
     */
    public const string RULE_WEB_ADDRESS = 'url:http,https';

    // WARNING: aligned with MAX_LENGTH_SPACE_URL (constants.ts)
    public const int MAX_LENGTH_SPACE_URL = 2048;

    // The lock screen of a space (#1421, ADR 0082); a way in links to an address of MAX_LENGTH_SPACE_URL at most.
    // WARNING: aligned with constants.ts (libs/common)
    public const int MAX_LENGTH_LOCK_SCREEN_TITLE = 100;

    public const int MAX_LENGTH_LOCK_SCREEN_BODY = 5000;

    public const int MAX_LENGTH_LOCK_SCREEN_IMAGE_ALT = 125;

    public const int MAX_LOCK_SCREEN_WAYS_IN = 5;

    public const int MAX_LENGTH_WAY_IN_NAME = 80;

    public const int MAX_LENGTH_WAY_IN_TEXT = 200;

    // The programs of a community (#1861, ADR 0085); the address of a step has MAX_LENGTH_SPACE_URL at most, an emoji
    // MAX_LENGTH_SPACE_EMOJI. WARNING: aligned with constants.ts (libs/common)
    public const int MAX_PROGRAMS_PER_COMMUNITY = 50;

    // The programs that a community marks "Start here" (#1864)
    public const int MAX_PROGRAMS_TO_START_HERE = 3;

    // A program with one stage shows no stage (#1865)
    public const int MAX_STAGES_PER_PROGRAM = 12;

    public const int MAX_STEPS_PER_PROGRAM = 100;

    // The steps that are a whole course (#1865)
    public const int MAX_COURSES_PER_PROGRAM = 20;

    // The lessons of the courses of one stage, in the body that takes "I know this already" back
    public const int MAX_LESSONS_TO_TAKE_BACK = self::MAX_COURSES_PER_PROGRAM * self::MAX_PAGES_PER_SPACE;

    // The cohorts of a program (#2062, ADR 0108). WARNING: aligned with libs/common/src/lib/constants.ts
    public const int MAX_LENGTH_COHORT_TITLE = 100;

    public const int MAX_PLACES_PER_COHORT = 500;

    public const int MAX_HOSTS_PER_COHORT = 10;

    public const int MAX_DAYS_PER_COHORT = 731;

    // Kept places in one request (#2063)
    public const int MAX_COHORT_PLACES_AT_ONCE = 100;

    // The spaces that one request opens for a cohort (#2064), and the people whom the check names as the ones who can
    public const int MAX_SPACES_OPENED_AT_ONCE = 50;

    public const int MAX_OPENERS_NAMED = 10;

    // After this many days from the last day, the hosts read nothing of a person any more, and the rows of who left and of the kept places go
    // (#2063). The notice and the privacy policies say the number, so no configuration changes it
    public const int COHORT_DAYS_AFTER_THE_END = 30;

    public const int MIN_LENGTH_PROGRAM_TITLE = 3;

    public const int MAX_LENGTH_PROGRAM_TITLE = 100;

    public const int MAX_LENGTH_PROGRAM_OUTCOME = 200;

    public const int MAX_LENGTH_PROGRAM_DESCRIPTION = 1000;

    public const int MAX_LENGTH_PROGRAM_START_HERE_FOR = 160;

    // The access groups of the door of a program, and the words of the link for the people outside it (#1867). Its web address
    // has MAX_LENGTH_SPACE_URL at most
    public const int MAX_GROUPS_PER_PROGRAM_DOOR = 20;

    public const int MAX_LENGTH_PROGRAM_WAY_IN_NAME = 80;

    // The programs that come after one, and the words that say for whom each one is (#1868)
    public const int MAX_NEXT_PROGRAMS = 3;

    public const int MAX_LENGTH_PROGRAM_NEXT_FOR_WHOM = 160;

    public const int MAX_LENGTH_PROGRAM_STAGE_TITLE = 100;

    public const int MAX_LENGTH_PROGRAM_STAGE_TEXT = 500;

    public const int MAX_LENGTH_PROGRAM_STAGE_RESULT = 200;

    public const int MAX_LENGTH_PROGRAM_STEP_TITLE = 120;

    public const int MAX_LENGTH_PROGRAM_STEP_ONLY_IF = 160;

    // One day
    public const int MAX_PROGRAM_STEP_MINUTES = 1440;

    // The picker of the steps (#1863): the courses and the pages of one answer, the courses among them, the text of a search
    public const int MAX_PROGRAM_TARGETS = 20;

    public const int MAX_PROGRAM_TARGET_COURSES = 8;

    // The events, the resources and the whole spaces of one answer of the picker, each (#1865)
    public const int MAX_PROGRAM_TARGETS_OF_A_KIND = 8;

    public const int MAX_LENGTH_PROGRAM_TARGET_SEARCH = 100;

    // The time to read a text: a saved article, a page of a program
    public const int READING_WORDS_PER_MINUTE = 200;

    // Posts (#1174). WARNING: aligned with constants.ts (libs/common)
    public const int MIN_LENGTH_POST_TITLE = 3;

    public const int MAX_LENGTH_POST_TITLE = 200;

    public const int MAX_LENGTH_POST_BODY = 50000;

    // Events of an events space (#1513, ADR 0053). WARNING: aligned with constants.ts (libs/common)
    public const int MIN_LENGTH_EVENT_TITLE = 3;

    public const int MAX_LENGTH_EVENT_TITLE = 200;

    public const int MAX_LENGTH_EVENT_BODY = 20000;

    public const int MAX_LENGTH_EVENT_MEETING_URL = 2048;

    public const int MAX_LENGTH_EVENT_PLACE = 255;

    public const int MAX_LENGTH_EVENT_COVER_ALT = 125;

    // An event ends at most this many hours after its start
    public const int MAX_EVENT_DURATION_HOURS = 24;

    // After the event (#1516): the replay link and the notes. WARNING: aligned with constants.ts (libs/common)
    public const int MAX_LENGTH_EVENT_REPLAY_URL = 2048;

    // So many days after the end, a planned replay that did not come is not available (#1936, ADR 0096)
    public const int EVENT_REPLAY_WAIT_DAYS = 7;

    public const int MAX_LENGTH_EVENT_NOTES = 20000;

    // The limit of places of an event (#1515): it counts the Yes answers. The migration holds the same numbers in a check
    public const int MIN_EVENT_CAPACITY = 1;

    public const int MAX_EVENT_CAPACITY = 5000;

    // Reports and moderation cases (#1394, ADR 0081). WARNING: aligned with constants.ts (libs/common). The migration holds
    // the two lengths in checks
    public const int REPORT_TEXT_MAX_LENGTH = 1000;

    public const int MODERATION_NOTE_MAX_LENGTH = 1000;

    // New reports of a member in one community in 24 hours; a withdrawn report still counts
    public const int REPORTS_PER_DAY = 10;

    public const int REPORTS_PER_MINUTE = 5;

    // "Your reports" (slice R3): the rows of one page, and the longest first page, when a link opens an older decision
    public const int USER_REPORTS_PAGE_SIZE = 20;

    public const int USER_REPORTS_MAX_FIRST_PAGE = 100;

    // The earlier messages of the two people of a report on a direct message that the team reads (slice R2c)
    public const int REPORT_MESSAGE_CONTEXT = 5;

    // An open case that waited this many days closes as "Not decided" (slice R2b)
    public const int MODERATION_CASE_MAX_OPEN_DAYS = 365;

    // One account gets at most this many emails of each kind about a decision on a report in any 24 hours (#1480, ADR 0081):
    // the decisions about its content, and the results of its reports. Over it, the message is in the application only
    public const int MODERATION_MAILS_PER_ACCOUNT_PER_DAY = 10;

    // An email about a decision on a report is tried for this many hours after it was queued: it tells a person their
    // rights, so it goes late rather than never
    public const int MODERATION_MAIL_RETRY_HOURS = 24;

    // The characters of the copy that a line of the queue of the team shows, as plain text (slice R2a)
    public const int MODERATION_CASE_EXCERPT_LENGTH = 200;

    // The cases of the first page of the queue of the team, and of each "Load more" of the page (slice R4)
    public const int MODERATION_CASES_PAGE_SIZE = 20;

    // The threads of the first page of the list of the lesson comments, and of each "Load more" (#1440)
    public const int LESSON_COMMENTS_PAGE_SIZE = 20;

    // Chat messages (#1185). WARNING: aligned with constants.ts
    public const int MAX_LENGTH_CHAT_MESSAGE = 10000;

    public const int CHAT_MESSAGES_PER_PAGE = 50;

    public const int CHAT_MESSAGES_PER_MINUTE = 30;

    public const int MAX_LENGTH_COMMENT_BODY = 10000;

    // Comments created per minute and per user
    public const int COMMENTS_PER_MINUTE = 10;

    // Reaction toggles per minute and per user
    public const int REACTIONS_PER_MINUTE = 60;

    // Image uploads (#1178). WARNING: aligned with constants.ts (libs/common)
    public const int MAX_UPLOAD_SIZE_KILOBYTES = 10240;

    // The largest image in pixels (ADR 0073), checked from the header of the file before the decode: the decode of the largest
    // one and its copies stay within the memory of one request
    public const int MAX_UPLOAD_IMAGE_PIXELS = 25_000_000;

    // Longest side after the resize
    public const int MAX_UPLOAD_IMAGE_DIMENSION = 2000;

    // Avatars (#109): square, this many pixels on each side
    public const int AVATAR_SIZE = 256;

    public const int UPLOAD_IMAGE_QUALITY = 82;

    // Smaller versions of an uploaded image (#1207, ADR 0040): widths in pixels, in increasing order
    public const int UPLOAD_IMAGE_SIZE_SMALL = 640;

    public const int UPLOAD_IMAGE_SIZE_MEDIUM = 1280;

    public const array UPLOAD_IMAGE_SIZES = [self::UPLOAD_IMAGE_SIZE_SMALL, self::UPLOAD_IMAGE_SIZE_MEDIUM];

    // Largest page or image that the server downloads from an external address (#1231)
    public const int MAX_FETCH_SIZE_BYTES = 10 * 1024 * 1024;

    // Capture of resources (ADR 0018): a plain HTTP fetch in a queued job
    public const int CAPTURE_TIMEOUT_SECONDS = 15;

    // Redirects followed by one fetch: each one is checked and pinned like the first address
    public const int CAPTURE_MAX_REDIRECTS = 5;

    // Time to open the connection of one fetch
    public const int CAPTURE_CONNECT_TIMEOUT_SECONDS = 5;

    // Time for all the images of one capture together: the cover, the icon and the images of the article
    public const int CAPTURE_IMAGES_SECONDS = 45;

    // Time of one capture job: the page, the images, the parse. Below the retry_after of the queue (90 seconds)
    public const int CAPTURE_JOB_TIMEOUT_SECONDS = 80;

    // Longest captured article that is stored, in characters: a longer one is cut at the last paragraph before it
    public const int MAX_CAPTURE_MARKDOWN_LENGTH = 200_000;

    // The agent names the project, not one instance (#1653)
    public const string CAPTURE_USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36 Knowii/1.0 (+https://github.com/knowii-oss/knowii)';

    // Images of a captured article stored by Knowii (ADR 0018): the first ones, the others become their alternative text
    public const int CAPTURE_MAX_IMAGES = 20;

    // Manual captures ("Save a copy of the page") per member and per minute
    public const int CAPTURES_PER_MINUTE = 6;

    // Stored resource images (#1063): largest side in pixels
    public const int RESOURCE_COVER_MAX_DIMENSION = 800;

    public const int RESOURCE_FAVICON_MAX_DIMENSION = 64;

    public const int MAX_LENGTH_UPLOAD_ALT = 500;

    /**
     * When `uploads:prune` runs each day, in the time zone of the application: the page "Storage" says in which night an image goes
     */
    public const string UPLOADS_PRUNE_TIME = '03:30';

    /**
     * A storage with a limit is nearly full from this share of it (#1909)
     */
    public const int STORAGE_NEARLY_FULL_PERCENT = 80;

    /**
     * The managers are told again only after the use was under this share of the limit (#1909)
     */
    public const int STORAGE_ALERT_AGAIN_PERCENT = 70;

    /**
     * The largest files that the page "Storage" and the API show (#1909)
     */
    public const int MAX_LARGEST_FILES = 20;

    // Images in one post, comment, message or page (#1207). WARNING: aligned with constants.ts
    public const int MAX_IMAGES_PER_CONTENT = 20;

    // Course materials (#1336). WARNING: aligned with constants.ts
    public const int MIN_LENGTH_COURSE_MATERIAL_TITLE = 1;

    public const int MAX_LENGTH_COURSE_MATERIAL_TITLE = 120;

    // For the whole course, for one section or for one lesson
    public const int MAX_COURSE_MATERIALS_PER_TARGET = 20;

    // Lesson quizzes (#1335, ADR 0038). WARNING: aligned with constants.ts
    public const int MIN_QUIZ_QUESTIONS = 1;

    public const int MAX_QUIZ_QUESTIONS = 50;

    public const int MIN_QUIZ_CHOICES = 2;

    public const int MAX_QUIZ_CHOICES = 8;

    public const int MAX_LENGTH_QUIZ_PROMPT = 2000;

    public const int MAX_LENGTH_QUIZ_EXPLANATION = 2000;

    public const int MAX_LENGTH_QUIZ_CHOICE = 300;

    // Percent of correct answers needed to pass, when the manager gives none
    public const int DEFAULT_QUIZ_PASS_MARK = 70;

    // Quiz attempts per minute and per user: trying again at once is normal, guessing in a loop is not
    public const int QUIZ_ATTEMPTS_PER_MINUTE = 20;

    public const int UPLOADS_PER_MINUTE = 20;

    // The search of a community (#123, ADR 0099): one budget for each account, for the page and the API together
    public const int SEARCHES_PER_MINUTE = 30;

    // The results of one answer of the search, and of one "Load more" of its page. WARNING: aligned with SEARCH_PAGE_SIZE (constants.ts)
    public const int SEARCH_PAGE_SIZE = 20;

    public const int SEARCH_MAX_PAGE_SIZE = 50;

    // The results of each kind when the search page shows them all
    public const int SEARCH_FIRST_RESULTS = 3;

    public const int INVITATIONS_PER_MINUTE = 10;

    // Adds and removals of a member of an access group per minute and per user, together: the numbers of the invitations
    public const int ACCESS_GROUP_MEMBER_CHANGES_PER_MINUTE = self::INVITATIONS_PER_MINUTE;

    // Adds and removals of a member tag on a member per minute and per user, together
    public const int MEMBER_TAG_MEMBER_CHANGES_PER_MINUTE = self::INVITATIONS_PER_MINUTE;

    // Requests of the password reset form per hour and per IP address, for any address: one person never reaches it
    public const int PASSWORD_RESETS_PER_IP_PER_HOUR = 20;

    // Requests of the sign-in link form per hour and per IP address, for any address: one person never reaches it
    public const int SIGN_IN_LINKS_PER_IP_PER_HOUR = 20;

    // Requests of the sign-up form per hour and per IP address, for any address: one person never reaches it
    public const int SIGN_UPS_PER_IP_PER_HOUR = 20;

    // Requests of the page of the link of a sign-up per minute and per IP address: the numbers of a sign-in link
    public const int SIGN_UP_LINKS_PER_MINUTE = 5;

    // Requests of the page of a password reset (`POST /reset-password`) per minute and per IP address: the numbers of the
    // page of the link of a sign-up
    public const int PASSWORD_UPDATES_PER_MINUTE = 5;

    // Sign-ins with a password (the web and the API) per minute and per IP address alone, for any addresses, beside the
    // limit per address and IP address
    public const int SIGN_INS_PER_IP_PER_MINUTE = 30;

    // Account mails of each kind per recipient address and per day (App\Support\AccountMailCaps): the sign-in link, the
    // sign-up mail, the password reset mail, the mail of a change of the address. The link that proves a sensitive action
    // (ADR 0078) has the same numbers, per account
    public const int ACCOUNT_MAILS_PER_ADDRESS_PER_DAY = 10;

    // After the cap of the day, one more account mail of the same kind goes to the address at most once in these hours
    public const int ACCOUNT_MAILS_OVER_THE_CAP_GAP_HOURS = 3;

    // A password reset link is replaced by a new one only after these seconds: a request before sends no mail, and the link
    // of the first mail keeps working
    public const int PASSWORD_RESET_LINK_SECONDS = 300;

    // The largest page of the pending invitations (#1390): a file adds up to 1000 of them. WARNING: aligned with constants.ts
    public const int MAX_INVITATIONS_PAGE_LIMIT = 1000;

    // Invitations from a CSV file (#1390, ADR 0061). WARNING: aligned with constants.ts
    // The data rows of one file, its size, its columns and the characters of one cell
    public const int MAX_INVITATION_IMPORT_ROWS = 1000;

    public const int MAX_INVITATION_IMPORT_KILOBYTES = 1024;

    public const int MAX_INVITATION_IMPORT_COLUMNS = 20;

    public const int MAX_INVITATION_IMPORT_CELL_LENGTH = 1000;

    // The audience file of the operator command `communities:import-audience` (#1396, ADR 0079). Server only: no client
    // reads the file. Its size, its data rows and the cells of one record
    public const int MAX_AUDIENCE_FILE_KILOBYTES = 20480;

    public const int MAX_AUDIENCE_FILE_ROWS = 100000;

    public const int MAX_AUDIENCE_FILE_COLUMNS = 200;

    // "Invite again the people who did not join": this many days after the confirm at the earliest
    public const int INVITATION_IMPORT_RESEND_AFTER_DAYS = 3;

    // Uploads, confirms and sends again per minute and per user
    public const int INVITATION_IMPORTS_PER_MINUTE = 5;

    // Access groups (#1241, ADR 0025). WARNING: aligned with access-group.schema.ts
    public const int MIN_LENGTH_ACCESS_GROUP_NAME = 2;

    public const int MAX_LENGTH_ACCESS_GROUP_NAME = 64;

    public const int MAX_LENGTH_ACCESS_GROUP_DESCRIPTION = 500;

    public const int MAX_ACCESS_GROUPS_PER_COMMUNITY = 50;

    // The dates of an access (#1452, ADR 0088). WARNING: aligned with constants.ts. The columns `access_days` hold 1 to 365
    public const int MAX_ACCESS_DAYS = 365;

    // The latest start or end that a manager gives by hand, from now
    public const int MAX_ACCESS_YEARS = 10;

    // The reminder before the end of an access (#1452, design 4.4): days before the end, for an access of at least that many days
    // of the calendar, and for a shorter one. A still shorter one has none
    public const int ACCESS_REMINDER_DAYS = 7;

    public const int ACCESS_REMINDER_FROM_DAYS = 14;

    public const int SHORT_ACCESS_REMINDER_DAYS = 2;

    public const int SHORT_ACCESS_REMINDER_FROM_DAYS = 3;

    // The hour of the reminder, for the person
    public const int ACCESS_REMINDER_HOUR = 8;

    // A new end has no reminder in its first minutes: a manager can still correct it
    public const int ACCESS_REMINDER_WAIT_MINUTES = 10;

    // Member tags (#1389, ADR 0060). WARNING: aligned with constants.ts. The name column holds 32 characters
    public const int MIN_LENGTH_MEMBER_TAG_NAME = 2;

    public const int MAX_LENGTH_MEMBER_TAG_NAME = 32;

    public const int MAX_MEMBER_TAGS_PER_COMMUNITY = 100;

    // The tags of one member in one community. An invitation or an invite link holds as many at most (#1390, #1391)
    public const int MAX_MEMBER_TAGS_PER_MEMBER = 20;

    // Invite links (#1391, ADR 0062). WARNING: aligned with constants.ts. The name column holds 64 characters
    public const int MIN_LENGTH_INVITE_LINK_NAME = 2;

    public const int MAX_LENGTH_INVITE_LINK_NAME = 64;

    // The links of one community, whatever their state
    public const int MAX_INVITE_LINKS_PER_COMMUNITY = 50;

    // The largest maximum number of joins of one link
    public const int MAX_INVITE_LINK_USES = 10000;

    // The openings of a link, the reads of its page and the API reads of the person per minute, each in its own limiter, per
    // account or per IP address of a visitor
    public const int INVITE_LINK_READS_PER_MINUTE = 20;

    // Lifetimes of a personal API token, in days, or "never" (#1267, ADR 0022)
    // WARNING: aligned with API_TOKEN_EXPIRY_CHOICES (jetstream-inertia.intf.ts)
    public const array API_TOKEN_EXPIRY_CHOICES = ['30', '90', '365', 'never'];

    public const string API_TOKEN_DEFAULT_EXPIRY = '90';

    // Community name checks (#1136) per minute and per user: the forms send one after each pause in the typing
    public const int NAME_CHECKS_PER_MINUTE = 60;

    // Joins of an open community (#1486) per minute and per user
    public const int JOINS_PER_MINUTE = 10;

    // How long nobody new can join a community, after an owner or an admin asks for it (#1910). WARNING: aligned with constants.ts
    public const int JOIN_PAUSE_DAYS = 7;

    // How long a member can answer the question of the owner about a new owner, and how many questions an account asks in a day: each one
    // sends an email (#1910)
    public const int OWNERSHIP_QUESTION_DAYS = 7;

    public const int OWNERSHIP_QUESTIONS_PER_DAY = 5;

    // How long the settings say to the owner that the member said no or did not answer
    public const int OWNERSHIP_ENDS_DAYS = 30;

    // Questions about a new owner (#1339) per minute, per session or per API token: each one checks the password of the owner
    public const int OWNERSHIP_TRANSFERS_PER_MINUTE = 5;

    // Deletions of the own account through the API (#1492) per minute, per session or per API token: each one checks the
    // password
    public const int ACCOUNT_DELETIONS_PER_MINUTE = 3;

    // Wrong codes of two-factor authentication per account, for every place that checks a code together (App\Support\
    // SecondFactorTries): the challenge of the sign-in, the API sign-in, the deletion of the account, the question to a
    // new owner. Per minute AND per hour
    public const int SECOND_FACTOR_TRIES_PER_MINUTE = 5;

    public const int SECOND_FACTOR_TRIES_PER_HOUR = 10;

    // Wrong codes of two-factor authentication per account in 24 hours (from the first one) that also close the second step
    // as a lock of the series (ADR 0076)
    public const int SECOND_FACTOR_TRIES_PER_DAY = 20;

    // The locks of the second step of an account in a row (ADR 0076): the first one lasts until the end of the hour of its
    // count, each next one twice as long as the one before (2 hours, 4, 8, 16), at most these hours
    public const int SECOND_FACTOR_LOCK_MAX_HOURS = 24;

    // A series of locks ends after these hours without a lock (and at once with a change or a reset of the password)
    public const int SECOND_FACTOR_LOCK_SERIES_END_HOURS = 24;

    // The challenge of the second factor of a web sign-in ends after these minutes: the person signs in again
    public const int SECOND_FACTOR_CHALLENGE_MINUTES = 10;

    // Wrong current passwords for every place that asks for the current password together (App\Support\PasswordTries):
    // per session that a sign-in made, per account for the sessions that the "Remember me" cookie made, and per account
    // for the API tokens. After them a session ends, and the tokens wait until the minutes are over
    public const int PASSWORD_TRIES = 5;

    public const int PASSWORD_TRIES_MINUTES = 15;

    // Confirmations of the password per minute and per account, over all its sessions and tokens (ADR 0067): a limit per
    // account beside the count of the wrong passwords per session
    public const int PASSWORD_CONFIRMATIONS_PER_ACCOUNT_PER_MINUTE = 30;

    // Creations of an API token and changes of its abilities per minute and per account (ADR 0022)
    public const int API_TOKEN_CHANGES_PER_MINUTE = 10;

    // Links that confirm a sensitive action of a signed-in account without a password (ADR 0078), per account: per minute AND
    // per hour. Each one can send a mail
    public const int PROOF_LINKS_PER_MINUTE = 3;

    public const int PROOF_LINKS_PER_HOUR = 10;

    // The shortest new password (ADR 0078). A password of before that is shorter still signs in
    public const int MIN_LENGTH_USER_PASSWORD = 12;

    // The link of a change of the email address (#1706): send it again, cancel the change, open it. Per minute and per user,
    // for the web and the API together. A link is a mail
    public const int EMAIL_CHANGES_PER_MINUTE = 6;

    // Changes of the email address in the profile form per day and per account: each one sends a mail to a new address
    public const int EMAIL_CHANGES_PER_DAY = 5;

    // The mails "This address already has an account" of a change of the address, per recipient and hour (ADR 0058): one a
    // minute at most too
    public const int EMAIL_ADDRESS_HAS_ACCOUNT_MAILS_PER_HOUR = 5;

    // Markdown preview requests (editor) per minute and per user
    public const int MARKDOWN_PREVIEWS_PER_MINUTE = 60;

    // Member lists per minute and per user (#148, ADR 0056): the member directory, and the API list that the directory, the
    // member management and the member fields read. A search sends one after each pause in the typing
    public const int MEMBER_LISTS_PER_MINUTE = 60;

    // The members of one page of the member directory (#148). WARNING: aligned with COMMUNITY_MEMBERS_PAGE_SIZE (constants.ts)
    public const int COMMUNITY_MEMBERS_PAGE_SIZE = 20;

    // The search text of a member list: the server keeps its first characters (#148). WARNING: aligned with
    // MEMBER_SEARCH_MAX_LENGTH (constants.ts)
    public const int MEMBER_SEARCH_MAX_LENGTH = 100;

    // Posts created per minute and per user
    public const int POSTS_PER_MINUTE = 5;

    // New events and copies of events per member (#1513)
    public const int EVENTS_PER_MINUTE = 5;

    // Changes of the state of an event per member (#1932): a host publishes some copies in a row, and tries again when the live rooms
    // are not free
    public const int EVENT_STATES_PER_MINUTE = 20;

    // Answers to events, and clears of an answer, per member (#1515)
    public const int EVENT_ANSWERS_PER_MINUTE = 30;

    // The calendar files of events (#1515): a member adds a few events to a calendar, a script reads more, not hundreds
    public const int CALENDAR_FILES_PER_MINUTE = 30;

    // Starts and ends of a sign-in with the OpenID Connect provider per minute and per IP address (#1385)
    public const int OIDC_REQUESTS_PER_MINUTE = 10;

    // Calls of the sign-in provider to the entitlements webhook per minute and per IP address (#1386, ADR 0047). The provider
    // joins the changes of one person into one call, and retries with a growing delay
    public const int OIDC_ENTITLEMENT_EVENTS_PER_MINUTE = 120;

    // Calls of the mail provider to its webhook per minute and per IP address (#1478, ADR 0054). Mail events come in bursts:
    // a send to 400 members gives 400 deliveries in a minute. A call over the limit is retried later by the provider
    public const int MAIL_WEBHOOK_EVENTS_PER_MINUTE = 600;

    // The time of a webhook call of the mail provider may differ from the clock of the server by this many seconds at most
    // (#1478): an older or a newer call is refused, so that a captured call cannot be sent again later
    public const int MAIL_WEBHOOK_TOLERANCE_SECONDS = 300;

    // The largest body of a webhook call of the mail provider (#1478): a real report is a few KB
    public const int MAIL_WEBHOOK_MAX_BODY_BYTES = 262144;

    // Places in a live room per minute and per member (#1931): a page that lost its connection asks for a new one
    public const int ROOM_PLACES_PER_MINUTE = 10;

    // The same for the small groups of a session (#2048): to a group, from one to the next, and back
    public const int ROOM_GROUP_PLACES_PER_MINUTE = 30;

    // The limits of the small groups (#2048). WARNING: aligned with ROOM_GROUPS in constants.ts (libs/common)
    public const array ROOM_GROUPS = ['min_people' => 4, 'max_groups' => 10, 'max_minutes' => 60, 'min_size' => 2, 'max_size' => 8];

    /**
     * The word that a device gives itself in a live room
     */
    public const int ROOM_DEVICE_MAX_LENGTH = 64;

    // Cameras and screens turned on and off, and hands raised and lowered, in the live rooms, per minute and per member (#1933, #1935)
    public const int ROOM_CAMERAS_PER_MINUTE = 30;

    // Answers about the recording of a live room, per minute and per member (#1939): a page tries a no again until it is confirmed
    public const int ROOM_ANSWERS_PER_MINUTE = 120;

    // Recordings started, per minute and per member (#1939)
    public const int ROOM_RECORDINGS_PER_MINUTE = 10;

    // Microphones and screens turned off, hands lowered and people removed, in the live rooms, per minute and per member (#1931, #1935)
    public const int ROOM_PEOPLE_PER_MINUTE = 30;

    // Calls of the media server to its webhook per minute and per IP address (#1931, ADR 0092)
    public const int ROOMS_WEBHOOK_EVENTS_PER_MINUTE = 600;

    // The largest body of a webhook call of the media server (#1931): a real message is a few KB
    public const int ROOMS_WEBHOOK_MAX_BODY_BYTES = 65536;

    // Soft bounces in a row (no delivery in between) that stop the notification email of an address, like a hard bounce (#1478)
    public const int EMAIL_SOFT_BOUNCES_TO_SUPPRESS = 3;

    // Calls of the stop links of the notification emails per minute and per IP address, for the three routes together (#1478).
    // The limit runs before the check of the signature. The one-click stops of all the members of a mailbox provider come
    // from few addresses, so it is the number of the webhook of the mail provider (#1393, ADR 0084)
    public const int MAIL_STOP_PER_ADDRESS_PER_MINUTE = 600;

    // Calls of one stop link per minute, from any address (#1393): a person needs a few
    public const int MAIL_STOP_PER_LINK_PER_MINUTE = 10;

    // The undo of the stop page works for this many hours after the stop (#1393, ADR 0084); after that, the settings
    public const int MAIL_STOP_UNDO_HOURS = 24;

    // "Soon, then together" (#1393, ADR 0084, design 6.2): the first email of a day goes this many minutes after its oldest item
    public const int NOTIFICATION_MAIL_SOON_MINUTES = 10;

    // An item that no email could hold in this many hours waits no more: the list of the notifications has it (#1393)
    public const int NOTIFICATION_MAIL_ITEM_MAX_AGE_HOURS = 24;

    // What one notification email shows (#1393, design 5.6): this many items, then "and 7 more"; a text up to this length, cut
    // at the end of a word; and about two lines of what the item answers
    public const int NOTIFICATION_MAIL_ITEMS_SHOWN = 20;

    public const int NOTIFICATION_MAIL_TEXT_MAX_LENGTH = 1500;

    public const int NOTIFICATION_MAIL_QUOTE_MAX_LENGTH = 160;

    // The emails about replies, mentions and direct messages in one local day of an account, at most (#1393)
    public const int NOTIFICATION_MAILS_PER_LOCAL_DAY = 2;

    // The weekly budget of an account (#1393, ADR 0084, design 6.5): all its notification emails in any 7 x 24 hours. One
    // place is kept for the weekly summary
    public const int NOTIFICATION_MAILS_PER_WEEK = 7;

    public const int NOTIFICATION_MAIL_BUDGET_HOURS = 168;

    // The emails about new reports of an account (#1480, ADR 0081): this many minutes between two of them, and this many in any
    // 7 x 24 hours. The weekly budget counts them too, so the other notification emails keep their places
    public const int NEW_REPORT_MAIL_GAP_MINUTES = 60;

    public const int NEW_REPORT_MAILS_PER_WEEK = 3;

    // The delivery log stays at least this many days, whatever the configuration says (#1393, ADR 0084): the weekly budget of the
    // notification email reads the last 7 days of it
    public const int MAIL_DELIVERIES_MIN_RETENTION_DAYS = 8;

    // An entitlement key (free text of a rule, or a key that the provider sends): letters, digits, dot, dash and underscore
    public const int MAX_LENGTH_ENTITLEMENT_KEY = 100;

    public const string ENTITLEMENT_KEY_PATTERN = '/^[A-Za-z0-9._-]+$/';

    // At most this many keys are kept for a person, and this many keys are given to an access group (#1386)
    public const int MAX_ENTITLEMENTS_PER_USER = 200;

    public const int MAX_ENTITLEMENT_RULES_PER_GROUP = 20;

    // Reads of the public spaces per minute and per IP address, for visitors (#1387, ADR 0044). Signed-in requests are not limited here
    public const int PUBLIC_READS_PER_MINUTE = 60;

    // Every route of the API has a limit (ADR 0073): per account and per minute, the reads (GET, HEAD) and the writes apart.
    // A visitor has PUBLIC_READS_PER_MINUTE per IP address for every route of the API
    public const int API_READS_PER_MINUTE = 600;

    // The parts of the stored films (#1937), counted apart: a film can be hundreds of parts of 2 MB, and the pages of the
    // person who watches it keep their reads
    public const int REPLAY_FILM_PARTS_PER_MINUTE = 300;

    public const int API_WRITES_PER_MINUTE = 120;

    // The pages that visitors read (ADR 0073): per IP address and per minute, for a request without an account
    public const int PUBLIC_PAGES_PER_MINUTE = 120;

    // Largest request body (ADR 0073), except on the upload routes, which check their files themselves
    public const int MAX_REQUEST_BODY_BYTES = 1024 * 1024;

    // The public page of a community shows this many of the newest posts of its public discussion spaces (#1485)
    public const int PUBLIC_NEWEST_POSTS = 10;

    // The beginning of a post in a list, in characters: the list of a space and the public page of a community (#1593)
    public const int POST_EXCERPT_LENGTH = 200;

    // "Next events" on the home and on the public page of a community (#1514). WARNING: aligned with NEXT_EVENTS (constants.ts)
    public const int NEXT_EVENTS = 3;

    // Pagination (ADR 0011: limit and offset, defaults of the NBB guide)
    public const int PAGINATION_DEFAULT_LIMIT = 10;

    public const int PAGINATION_MAX_LIMIT = 100;

    // The comments of a post, a resource or an event in one page, the replies counted (ADR 0073). WARNING: aligned with
    // COMMENTS_PER_PAGE (constants.ts)
    public const int COMMENTS_PER_PAGE = 100;

    // Notifications (#1474, ADR 0042): the queues of the worker (it reads broadcasts, notifications, default, in this order)
    public const string QUEUE_BROADCASTS = 'broadcasts';

    public const string QUEUE_NOTIFICATIONS = 'notifications';

    // Captures of resources (ADR 0018): a queue of their own, read by a worker of its own, so that a long list of captures
    // never delays a live update, a notification or an account mail
    public const string QUEUE_CAPTURES = 'captures';

    // Email delivery (#1477, ADR 0054): the queue of the notification mail, read by a worker of its own. Code reads
    // config('mail.queue'), which defaults to this name (MAIL_QUEUE=default puts the mail on the first worker)
    public const string QUEUE_MAIL = 'mail';

    // A notification mail is tried for this many hours after it was due (queued, or the end of its delay), whatever the
    // tries of the worker: in that time a release by the rate limiter never fails it. After it, the mail is not sent late:
    // the worker fails the job
    public const int MAIL_NOTIFICATION_RETRY_HOURS = 2;

    // One attempt of a job of the mail queue runs at most this long: the default timeout of `queue:work`, that the mail
    // worker uses. SendInvitationImportMail sets it on the job, so the time holds also with another worker command
    public const int MAIL_JOB_TIMEOUT_SECONDS = 60;

    // A row of an import of invitations that stays `queued` counts as not sent (#1390, ADR 0061) this many minutes
    // after the retries of its mail and one attempt of its job are over: a job that started before the end of its
    // retries ends first
    public const int INVITATION_IMPORT_STALE_MARGIN_MINUTES = 15;

    // mail:check-budget warns the operator once a month when this share of the monthly quota is used (design 6.14.12)
    public const int MAIL_BUDGET_ALERT_PERCENT = 80;

    // app:health fails when a job of the mail queue waits for longer than this and no job of that queue ended in the same
    // time: the mail worker does not run
    public const int MAIL_QUEUE_STALE_MINUTES = 10;

    // `app:health` names a scheduler without a run for this long (#1452)
    public const int SCHEDULER_STALE_MINUTES = 5;

    // `app:health` names the backups when the newest whole snapshot is older than this (#1182): a night, and 2 hours for a run that is
    // late or long
    public const int BACKUP_STALE_HOURS = 26;

    // A page of the list of notifications
    public const int NOTIFICATIONS_PER_PAGE = 20;

    // The list folds a row into "Older" and the count forgets it after this many days without news
    public const int NOTIFICATIONS_FOLD_DAYS = 14;

    // "Catch up" (#1476, ADR 0048): the card shows after this many days away, holds this many lines at most, and looks back
    // this many days at most. The old date waits in the session under this key
    public const int CATCH_UP_AWAY_DAYS = 7;

    public const int CATCH_UP_MAX_LINES = 5;

    public const int CATCH_UP_MAX_DAYS_BACK = 366;

    public const string SESSION_CATCH_UP_SINCE = 'catch_up_since';

    // Storm cap: a member gets at most this many unread mention rows from the same author in the window
    public const int NOTIFICATIONS_MENTION_CAP = 3;

    public const int NOTIFICATIONS_MENTION_CAP_MINUTES = 60;

    // An item older than this at the moment of the event gives no notification (imports that forgot to be silent)
    public const int NOTIFICATIONS_ITEM_MAX_AGE_MINUTES = 15;

    public const int NOTIFICATIONS_EXCERPT_LENGTH = 300;

    // The authors that a bundled row names, the others are counted
    public const int NOTIFICATIONS_MAX_ACTORS = 3;

    // Rows that one request marks as seen
    public const int NOTIFICATIONS_SEEN_MAX = 100;

    // A new post waits this long before its fan-out to the members at "Everything": edits and deletions inside the wait tell nobody (#1475, design 6.11)
    public const int NOTIFICATIONS_POST_FANOUT_DELAY_MINUTES = 5;

    // The fan-out reads its recipients in chunks of this size, one queued job per chunk (#1475, design 6.14)
    public const int NOTIFICATIONS_FANOUT_CHUNK = 500;

    // The reminders of an event for the members who said Yes, before its start (#1482, ADR 0080, events design 8.3)
    public const int EVENT_REMINDER_LONG_MINUTES = 24 * 60;

    public const int EVENT_REMINDER_SHORT_MINUTES = 60;

    /**
     * @var list<string>
     */
    public const array SOCIAL_MEDIA_LINK_PROPERTIES = [
        'social_link_x',
        'social_link_website',
        'social_link_newsletter',
        'social_link_mastodon',
        'social_link_bluesky',
        'social_link_threads_dot_net',
        'social_link_linkedin',
        'social_link_facebook',
        'social_link_instagram',
        'social_link_reddit',
        'social_link_medium',
        'social_link_substack',
        'social_link_hackernews',
        'social_link_hashnode',
        'social_link_dev_dot_to',
        'social_link_youtube',
        'social_link_tiktok',
        'social_link_twitch',
        'social_link_gumroad',
        'social_link_buymeacoffee',
        'social_link_patreon',
        'social_link_producthunt',
        'social_link_github',
        'social_link_gitlab',
        'social_link_wikipedia',
        'social_link_google_scholar',
        'social_link_orcid',
        'social_link_kofi',
    ];

    // The values of one instance (#1653, ADR 0055). Outside production, an operator and a contact address that are not
    // set get these placeholders (config/legal.php). In production they count as not set: the instance refuses to start
    public const string INSTANCE_PLACEHOLDER_OPERATOR = 'Example Operator';

    public const string INSTANCE_PLACEHOLDER_CONTACT_EMAIL = 'contact@example.com';

    // The address of the first user of the seeder when SEED_ADMIN_EMAIL is empty
    public const string INSTANCE_DEFAULT_SEED_ADMIN_EMAIL = 'admin@example.com';

    /**
     * The artisan commands that refuse to start in production while a required value of the instance is missing: the
     * long-running processes. The other commands run (key:generate, the caches, migrate, app:health)
     *
     * @var list<string>
     */
    public const array INSTANCE_CHECKED_COMMANDS = ['queue:work', 'queue:listen', 'schedule:work', 'schedule:run', 'reverb:start'];

    // WebSockets
    public const string WS_CHANNEL_COMMUNITY_PARAM_COMMUNITY_CUID = '{communityCuid}';

    public const string WS_CHANNEL_COMMUNITY = 'community.{communityCuid}';

    public const string WS_CHANNEL_COMMUNITY_SPACE_PARAM_COMMUNITY_CUID = '{communityCuid}';

    public const string WS_CHANNEL_COMMUNITY_SPACE_PARAM_SPACE_CUID = '{spaceCuid}';

    public const string WS_CHANNEL_COMMUNITY_SPACE = 'community.{communityCuid}.space.{spaceCuid}';

    // Presence channels (#1187, ADR 0027). WARNING: aligned with use-presence.ts
    public const string WS_CHANNEL_COMMUNITY_ONLINE = 'community.{communityCuid}.online';

    public const string WS_CHANNEL_COMMUNITY_SPACE_PRESENCE = 'community.{communityCuid}.space.{spaceCuid}.presence';

    // Direct messages (#1186, ADR 0028). WARNING: aligned with use-socket.ts and use-presence.ts
    public const string WS_CHANNEL_CONVERSATION_PARAM_CONVERSATION_CUID = '{conversationCuid}';

    public const string WS_CHANNEL_CONVERSATION = 'conversation.{conversationCuid}';

    public const string WS_CHANNEL_CONVERSATION_PRESENCE = 'conversation.{conversationCuid}.presence';

    // The events of one member (their conversations changed)
    public const string WS_CHANNEL_USER_PARAM_USER_CUID = '{userCuid}';

    public const string WS_CHANNEL_USER = 'user.{userCuid}';

    // The protocol refuses an event for more channels
    public const int WS_MAX_CHANNELS_PER_EVENT = 100;

    // The chat of one session of a live event (#1935, ADR 0103). A connection that outlives the session hears nothing of the next one
    public const string WS_CHANNEL_SESSION_CHAT_PARAM_COMMUNITY_CUID = '{communityCuid}';

    public const string WS_CHANNEL_SESSION_CHAT_PARAM_EVENT_CUID = '{eventCuid}';

    public const string WS_CHANNEL_SESSION_CHAT_PARAM_SESSION_CUID = '{sessionCuid}';

    public const string WS_CHANNEL_SESSION_CHAT = 'community.{communityCuid}.event.{eventCuid}.session.{sessionCuid}';

    public const string WS_CHANNEL_EVENT_ROOM_PARAM_COMMUNITY_CUID = '{communityCuid}';

    public const string WS_CHANNEL_EVENT_ROOM_PARAM_EVENT_CUID = '{eventCuid}';

    public const string WS_CHANNEL_EVENT_ROOM = 'community.{communityCuid}.event.{eventCuid}.room';

    // At most this many members in an online list (API and pages)
    public const int MAX_ONLINE_MEMBERS_LISTED = 100;
}
