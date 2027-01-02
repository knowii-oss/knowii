<?php

use App\ApiRoutes;
use App\Http\Controllers\API\AccessGrantApiController;
use App\Http\Controllers\API\AccessGroupApiController;
use App\Http\Controllers\API\CatchUpApiController;
use App\Http\Controllers\API\ChatMessageApiController;
use App\Http\Controllers\API\CohortApiController;
use App\Http\Controllers\API\CohortPeopleApiController;
use App\Http\Controllers\API\CohortSpacesApiController;
use App\Http\Controllers\API\CommentApiController;
use App\Http\Controllers\API\CommunityApiController;
use App\Http\Controllers\API\CommunityInvitationApiController;
use App\Http\Controllers\API\CommunityJoinBlockApiController;
use App\Http\Controllers\API\CommunityPlanApiController;
use App\Http\Controllers\API\CommunityResourceApiController;
use App\Http\Controllers\API\CommunityResourceCommentApiController;
use App\Http\Controllers\API\CommunityStorageApiController;
use App\Http\Controllers\API\ConversationApiController;
use App\Http\Controllers\API\CourseMaterialApiController;
use App\Http\Controllers\API\EmailStatusApiController;
use App\Http\Controllers\API\EventAnswerApiController;
use App\Http\Controllers\API\EventApiController;
use App\Http\Controllers\API\EventCalendarFileApiController;
use App\Http\Controllers\API\EventCommentApiController;
use App\Http\Controllers\API\EventMessageApiController;
use App\Http\Controllers\API\EventReplayApiController;
use App\Http\Controllers\API\EventRoomApiController;
use App\Http\Controllers\API\EventRoomRecordingApiController;
use App\Http\Controllers\API\FeatureApiController;
use App\Http\Controllers\API\FreePreviewApiController;
use App\Http\Controllers\API\GettingStartedApiController;
use App\Http\Controllers\API\IndexingApiController;
use App\Http\Controllers\API\InstancePlanGrantApiController;
use App\Http\Controllers\API\InvitationImportApiController;
use App\Http\Controllers\API\InviteLinkApiController;
use App\Http\Controllers\API\InviteLinkJoinApiController;
use App\Http\Controllers\API\JoinPauseApiController;
use App\Http\Controllers\API\JoinPolicyApiController;
use App\Http\Controllers\API\LessonProgressApiController;
use App\Http\Controllers\API\LessonQuestionApiController;
use App\Http\Controllers\API\LoginApiController;
use App\Http\Controllers\API\MarkdownApiController;
use App\Http\Controllers\API\MemberApiController;
use App\Http\Controllers\API\MemberTagApiController;
use App\Http\Controllers\API\ModerationCaseApiController;
use App\Http\Controllers\API\ModerationDecisionApiController;
use App\Http\Controllers\API\ModeratorPermissionApiController;
use App\Http\Controllers\API\NewsletterApiController;
use App\Http\Controllers\API\NotificationApiController;
use App\Http\Controllers\API\NotificationEmailSettingsApiController;
use App\Http\Controllers\API\NotificationLevelApiController;
use App\Http\Controllers\API\OnboardingApiController;
use App\Http\Controllers\API\OnlineMemberApiController;
use App\Http\Controllers\API\OwnershipOfferApiController;
use App\Http\Controllers\API\OwnMarkApiController;
use App\Http\Controllers\API\PageApiController;
use App\Http\Controllers\API\PageCommentApiController;
use App\Http\Controllers\API\PageFreePreviewApiController;
use App\Http\Controllers\API\PingApiController;
use App\Http\Controllers\API\PostApiController;
use App\Http\Controllers\API\ProgramApiController;
use App\Http\Controllers\API\ProgramProgressApiController;
use App\Http\Controllers\API\ProgramTargetApiController;
use App\Http\Controllers\API\QuizApiController;
use App\Http\Controllers\API\ReactionApiController;
use App\Http\Controllers\API\ReportApiController;
use App\Http\Controllers\API\SearchApiController;
use App\Http\Controllers\API\SpaceApiController;
use App\Http\Controllers\API\SpaceGroupApiController;
use App\Http\Controllers\API\SpaceLockScreenApiController;
use App\Http\Controllers\API\SpaceVisitApiController;
use App\Http\Controllers\API\ThreadFollowApiController;
use App\Http\Controllers\API\UploadApiController;
use App\Http\Controllers\API\UserApiController;
use App\Http\Controllers\API\UserBlockApiController;
use App\Http\Controllers\API\UserEntitlementApiController;
use App\Http\Controllers\API\UserEventApiController;
use App\Http\Controllers\API\UserIdentityApiController;
use App\Http\Controllers\API\UserProgramApiController;
use App\Http\Controllers\API\UserRecordingApiController;
use Illuminate\Support\Facades\Route;

Route::prefix(ApiRoutes::VERSION)->group(function () {
    // Auth
    // The limiter of the web login (email + IP): no unlimited guessing of passwords or codes (#1256)
    Route::post(ApiRoutes::AUTH_LOGIN, [LoginApiController::class, 'login'])->middleware('throttle:login');

    // Utils
    Route::get(ApiRoutes::PING, [PingApiController::class, 'ping']);
    // The features of this instance (public, #1908, ADR 0087)
    Route::get(ApiRoutes::FEATURES, [FeatureApiController::class, 'index'])->middleware('throttle:public-reads');

    // Newsletter of the footer (public, rate limited, #938)
    Route::post(ApiRoutes::NEWSLETTER, [NewsletterApiController::class, 'subscribe'])->middleware('throttle:newsletter');

    // What visitors may read (#1387, ADR 0044): the public spaces. The request goes on without an account (a session or a token
    // still sign in, and an unverified account is refused), each route keeps its gate (SpacePolicy::view: a chat space is
    // never readable without an account) and its token abilities, and visitors are limited per IP address. Who reacted, chat
    // messages, online members, member search, quizzes, the download of a course material and every write need an account
    Route::middleware(['auth.optional', 'throttle:public-reads'])->scopeBindings()->group(function () {
        // The public page of a community (#1485): the community in its cut shape, the navigation of its public spaces, and
        // the newest posts of its public discussion spaces. A member gets the full community and their own navigation
        Route::get(ApiRoutes::COMMUNITY, [CommunityApiController::class, 'show'])->middleware('ability:communities:read');
        Route::get(ApiRoutes::COMMUNITY_SPACE_GROUPS, [SpaceGroupApiController::class, 'index'])->middleware('ability:communities:read');
        Route::get(ApiRoutes::COMMUNITY_NEWEST_POSTS, [PostApiController::class, 'newest'])->middleware('ability:posts:read');
        // Spaces
        Route::get(ApiRoutes::COMMUNITY_SPACE, [SpaceApiController::class, 'show'])->middleware('ability:communities:read');
        // Posts and comments of discussion spaces
        Route::get(ApiRoutes::COMMUNITY_SPACE_POSTS, [PostApiController::class, 'index'])->middleware('ability:posts:read');
        Route::get(ApiRoutes::COMMUNITY_SPACE_POST, [PostApiController::class, 'show'])->middleware('ability:posts:read');
        Route::get(ApiRoutes::COMMUNITY_SPACE_POST_COMMENTS, [CommentApiController::class, 'index'])->middleware('ability:posts:read');
        // Pages and lessons
        Route::get(ApiRoutes::COMMUNITY_SPACE_PAGES, [PageApiController::class, 'index'])->middleware('ability:pages:read');
        Route::get(ApiRoutes::COMMUNITY_SPACE_PAGE, [PageApiController::class, 'show'])->middleware('ability:pages:read');
        // The comments of a lesson or a page (#1440): of a lesson with a graded quiz, for the members who answered it
        Route::get(ApiRoutes::COMMUNITY_SPACE_PAGE_COMMENTS, [PageCommentApiController::class, 'index'])->middleware('ability:pages:read');
        // The list of the course materials (the download needs an account)
        Route::get(ApiRoutes::COMMUNITY_SPACE_MATERIALS, [CourseMaterialApiController::class, 'index'])->middleware('ability:pages:read');
        // Resources and their comments
        Route::get(ApiRoutes::COMMUNITY_SPACE_RESOURCES, [CommunityResourceApiController::class, 'index'])->middleware('ability:resources:read');
        Route::get(ApiRoutes::COMMUNITY_SPACE_RESOURCE, [CommunityResourceApiController::class, 'show'])->middleware('ability:resources:read');
        Route::get(ApiRoutes::COMMUNITY_SPACE_RESOURCE_COMMENTS, [CommunityResourceCommentApiController::class, 'index'])->middleware('ability:resources:read');
        // Events (#1513, ADR 0053): never a draft, never the meeting address or the place for a visitor
        Route::get(ApiRoutes::COMMUNITY_EVENTS, [EventApiController::class, 'community'])->middleware('ability:events:read');
        Route::get(ApiRoutes::COMMUNITY_SPACE_EVENTS, [EventApiController::class, 'index'])->middleware('ability:events:read');
        Route::get(ApiRoutes::COMMUNITY_SPACE_EVENT, [EventApiController::class, 'show'])->middleware('ability:events:read');
        // The comments of an event (#1516): never of a draft for a visitor
        Route::get(ApiRoutes::COMMUNITY_SPACE_EVENT_COMMENTS, [EventCommentApiController::class, 'index'])->middleware('ability:events:read');
    });

    // Every route names the token abilities that it needs (ADR 0022, #689). Session users pass every check
    // Verified email addresses only, like the web app (#1323): an account proves that it owns its address first
    Route::middleware(['auth:sanctum', 'verified'])->group(function () {
        // The current user, as an API resource (#1145)
        Route::get(ApiRoutes::USER, [UserApiController::class, 'me'])->middleware('ability:user:read');
        // Deletes the own account (#1492, ADR 0043): its own ability, never in the default set, and a limiter because it checks the password
        Route::delete(ApiRoutes::USER, [UserApiController::class, 'destroy'])->middleware('ability:account:delete')->middleware('throttle:account-deletions');
        Route::post(ApiRoutes::USER_AVATAR, [UserApiController::class, 'updateAvatar'])->middleware('ability:user:write')->middleware('throttle:uploads');
        Route::delete(ApiRoutes::USER_AVATAR, [UserApiController::class, 'deleteAvatar'])->middleware('ability:user:write');
        Route::patch(ApiRoutes::USER_ONLINE_STATUS, [UserApiController::class, 'updateOnlineStatus'])->middleware('ability:user:write');
        // The member list of the communities (#1466): the team is always listed, the managers see everyone
        Route::patch(ApiRoutes::USER_MEMBER_LIST, [UserApiController::class, 'updateMemberListVisibility'])->middleware('ability:user:write');
        // The "Getting started" cards (#1398, ADR 0083): a personal choice of the member about their own screens
        Route::get(ApiRoutes::USER_GETTING_STARTED, [GettingStartedApiController::class, 'index'])->middleware('ability:user:read');
        Route::get(ApiRoutes::COMMUNITY_GETTING_STARTED, [GettingStartedApiController::class, 'show'])->middleware('ability:user:read');
        Route::patch(ApiRoutes::COMMUNITY_GETTING_STARTED, [GettingStartedApiController::class, 'update'])->middleware('ability:user:write');
        // The time zone is set by the member only, and read by the member only (#1476, ADR 0048)
        Route::put(ApiRoutes::USER_TIME_ZONE, [UserApiController::class, 'updateTimeZone'])->middleware('ability:user:write');
        Route::put(ApiRoutes::USER_NOTIFICATION_SETTINGS, [UserApiController::class, 'updateNotificationSettings'])->middleware('ability:notifications:write');
        // The emoji of "Frequently used" in the reaction picker (#1204)
        Route::get(ApiRoutes::USER_FREQUENT_EMOJI, [UserApiController::class, 'frequentEmoji'])->middleware('ability:user:read');
        // Blocked members (#1186)
        Route::get(ApiRoutes::USER_BLOCKS, [UserBlockApiController::class, 'index'])->middleware('ability:user:read');
        Route::put(ApiRoutes::USER_BLOCK, [UserBlockApiController::class, 'store'])->middleware('ability:user:write');
        Route::delete(ApiRoutes::USER_BLOCK, [UserBlockApiController::class, 'destroy'])->middleware('ability:user:write');
        // A change of the email address that waits for its confirmation (#1706, ADR 0058): cancel it, or send its link again.
        // The change itself is asked in the profile form, and its link opens in a browser. The limiter of the web buttons
        Route::delete(ApiRoutes::USER_EMAIL_CHANGE, [UserApiController::class, 'cancelEmailChange'])->middleware('ability:user:write')->middleware('throttle:email-changes');
        Route::post(ApiRoutes::USER_EMAIL_CHANGE_RESEND, [UserApiController::class, 'resendEmailChange'])->middleware('ability:user:write')->middleware('throttle:email-changes');
        // The own yes to a recording and the way out (#1941): also while the recordings are off, and without access to the event
        Route::get(ApiRoutes::USER_RECORDINGS, [UserRecordingApiController::class, 'index'])->middleware('ability:user:read');
        Route::delete(ApiRoutes::USER_RECORDING, [UserRecordingApiController::class, 'destroy'])->middleware('ability:user:write');
        Route::post(ApiRoutes::USER_RECORDING_REQUESTS, [UserRecordingApiController::class, 'ask'])->middleware('ability:user:write');
        // The provider accounts that the member connected (#1385, ADR 0045). Own rows only: the row of another member gives a
        // 404. The abilities are not in the default set of a new token. A disconnection asks for the proof of the sensitive
        // actions of the account (ADR 0078): a session confirms it, a token of an account without a password is sent to the page
        Route::get(ApiRoutes::USER_IDENTITIES, [UserIdentityApiController::class, 'index'])->middleware('ability:identities:read');
        Route::delete(ApiRoutes::USER_IDENTITY, [UserIdentityApiController::class, 'destroy'])->middleware('ability:identities:write')->middleware('action.proof');
        // What the sign-in provider says the member owns (#1386, ADR 0047): own data only, the ability is not in the default set
        Route::get(ApiRoutes::USER_ENTITLEMENTS, [UserEntitlementApiController::class, 'index'])->middleware('ability:entitlements:read');
        // "Your events" (#1515, ADR 0053): the events that the member answered Yes or Replay only, and the ones they host, in all
        // their communities. Only the events of the spaces that the member can read today
        Route::get(ApiRoutes::USER_EVENTS, [UserEventApiController::class, 'index'])->middleware('ability:events:read');
        // The reports that the member sent, in every community (#1394, ADR 0081): own rows only, the ability is not in the default set
        Route::get(ApiRoutes::USER_REPORTS, [ReportApiController::class, 'index'])->middleware('ability:reports:read');
        // The decisions about the content or the membership of the member (#1394, slice R2b): own rows only, never who decided
        Route::get(ApiRoutes::USER_MODERATION_DECISIONS, [ModerationDecisionApiController::class, 'index'])->middleware('ability:reports:read');
        Route::post(ApiRoutes::USERS_IS_USERNAME_AVAILABLE, [UserApiController::class, 'isUsernameAvailable'])->middleware('ability:user:read');

        // The communities of the current member (#828)
        Route::get(ApiRoutes::COMMUNITIES, [CommunityApiController::class, 'index'])->middleware('ability:communities:read');
        Route::post(ApiRoutes::COMMUNITIES, [CommunityApiController::class, 'store'])->middleware('ability:communities:write');
        // The create and rename forms call it while the user types (#1136)
        Route::post(ApiRoutes::COMMUNITIES_IS_NAME_AVAILABLE, [CommunityApiController::class, 'isNameAvailable'])->middleware('ability:communities:read')->middleware('throttle:name-checks');
        Route::patch(ApiRoutes::COMMUNITY, [CommunityApiController::class, 'update'])->middleware('ability:communities:write');
        // The deletion of a community has its own ability, never in the default set of a token (ADR 0022), and its body
        // names the community
        Route::delete(ApiRoutes::COMMUNITY, [CommunityApiController::class, 'destroy'])->middleware('ability:communities:delete');
        Route::patch(ApiRoutes::COMMUNITY_MODERATOR_PERMISSIONS, [ModeratorPermissionApiController::class, 'update'])->middleware('ability:communities:write');
        // Who can join the community (#1486)
        Route::patch(ApiRoutes::COMMUNITY_JOIN_POLICY, [JoinPolicyApiController::class, 'update'])->middleware('ability:communities:write');
        // Nobody new for some days (#1910)
        Route::put(ApiRoutes::COMMUNITY_JOIN_PAUSE, [JoinPauseApiController::class, 'update'])->middleware('ability:communities:write');
        Route::delete(ApiRoutes::COMMUNITY_JOIN_PAUSE, [JoinPauseApiController::class, 'destroy'])->middleware('ability:communities:write');
        // How much the files take (#1909)
        Route::get(ApiRoutes::COMMUNITY_STORAGE, [CommunityStorageApiController::class, 'show'])->middleware('ability:communities:read');
        // The plan of the community (#1910)
        Route::get(ApiRoutes::COMMUNITY_PLAN, [CommunityPlanApiController::class, 'show'])->middleware(['feature:plans', 'ability:communities:read']);
        // The setting "New members" (#1398, ADR 0083): a token also needs groups:write to change the marked groups
        Route::get(ApiRoutes::COMMUNITY_ONBOARDING, [OnboardingApiController::class, 'show'])->middleware('ability:communities:read');
        Route::put(ApiRoutes::COMMUNITY_ONBOARDING, [OnboardingApiController::class, 'update'])->middleware('ability:communities:write');
        // Search engines may index the public spaces of the community (#1487)
        Route::patch(ApiRoutes::COMMUNITY_INDEXING, [IndexingApiController::class, 'update'])->middleware('ability:communities:write');
        // The owner gives the community to a member who says yes first (#1339, #1910). The question asks for the password: rate limited
        // against password guessing
        Route::post(ApiRoutes::COMMUNITY_OWNERSHIP_OFFER, [OwnershipOfferApiController::class, 'store'])->middleware('ability:communities:write')->middleware('throttle:ownership-transfers');
        Route::get(ApiRoutes::COMMUNITY_OWNERSHIP_OFFER, [OwnershipOfferApiController::class, 'show'])->middleware('ability:communities:read');
        Route::delete(ApiRoutes::COMMUNITY_OWNERSHIP_OFFER, [OwnershipOfferApiController::class, 'destroy'])->middleware('ability:communities:write');
        Route::post(ApiRoutes::COMMUNITY_OWNERSHIP_OFFER_ACCEPTANCE, [OwnershipOfferApiController::class, 'accept'])->middleware('ability:communities:write');

        // Space groups and spaces (#1173). scopeBindings: a space group or space of another community gives a 404
        Route::scopeBindings()->group(function () {
            Route::post(ApiRoutes::COMMUNITY_SPACE_GROUPS, [SpaceGroupApiController::class, 'store'])->middleware('ability:communities:write');
            Route::post(ApiRoutes::COMMUNITY_SPACE_GROUPS_REORDER, [SpaceGroupApiController::class, 'reorder'])->middleware('ability:communities:write');
            Route::patch(ApiRoutes::COMMUNITY_SPACE_GROUP, [SpaceGroupApiController::class, 'update'])->middleware('ability:communities:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_GROUP, [SpaceGroupApiController::class, 'destroy'])->middleware('ability:communities:write');
            Route::post(ApiRoutes::COMMUNITY_SPACE_GROUP_SPACES_REORDER, [SpaceApiController::class, 'reorder'])->middleware('ability:communities:write');

            Route::post(ApiRoutes::COMMUNITY_SPACES, [SpaceApiController::class, 'store'])->middleware('ability:communities:write');
            Route::patch(ApiRoutes::COMMUNITY_SPACE, [SpaceApiController::class, 'update'])->middleware('ability:communities:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE, [SpaceApiController::class, 'destroy'])->middleware('ability:communities:write');
            // The lock screen of a space for access groups and its switch "show locked" (#1421, ADR 0082): a setting of the space
            Route::get(ApiRoutes::COMMUNITY_SPACE_LOCK_SCREEN, [SpaceLockScreenApiController::class, 'show'])->middleware('ability:communities:read');
            Route::put(ApiRoutes::COMMUNITY_SPACE_LOCK_SCREEN, [SpaceLockScreenApiController::class, 'update'])->middleware('ability:communities:write');

            // Posts (#1174)
            Route::post(ApiRoutes::COMMUNITY_SPACE_POSTS, [PostApiController::class, 'store'])->middleware('ability:posts:write')->middleware('throttle:posts');
            Route::patch(ApiRoutes::COMMUNITY_SPACE_POST, [PostApiController::class, 'update'])->middleware('ability:posts:write')->middleware('throttle:posts');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_POST, [PostApiController::class, 'destroy'])->middleware('ability:posts:write');
            Route::post(ApiRoutes::COMMUNITY_SPACE_POST_PIN, [PostApiController::class, 'pin'])->middleware('ability:posts:write');

            // Follows of a thread and levels of a space, of the current member (#1475, ADR 0042): they change only the member's
            // own choices, and only a member of the community who can view the space has them
            Route::get(ApiRoutes::COMMUNITY_SPACE_POST_FOLLOW, [ThreadFollowApiController::class, 'showPost'])->middleware('ability:notifications:read');
            Route::put(ApiRoutes::COMMUNITY_SPACE_POST_FOLLOW, [ThreadFollowApiController::class, 'followPost'])->middleware('ability:notifications:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_POST_FOLLOW, [ThreadFollowApiController::class, 'stopPost'])->middleware('ability:notifications:write');
            Route::put(ApiRoutes::COMMUNITY_SPACE_POST_MUTE, [ThreadFollowApiController::class, 'mutePost'])->middleware('ability:notifications:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_POST_MUTE, [ThreadFollowApiController::class, 'unmutePost'])->middleware('ability:notifications:write');
            Route::get(ApiRoutes::COMMUNITY_SPACE_MESSAGE_FOLLOW, [ThreadFollowApiController::class, 'showMessage'])->middleware('ability:notifications:read');
            Route::put(ApiRoutes::COMMUNITY_SPACE_MESSAGE_FOLLOW, [ThreadFollowApiController::class, 'followMessage'])->middleware('ability:notifications:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_MESSAGE_FOLLOW, [ThreadFollowApiController::class, 'stopMessage'])->middleware('ability:notifications:write');
            Route::put(ApiRoutes::COMMUNITY_SPACE_MESSAGE_MUTE, [ThreadFollowApiController::class, 'muteMessage'])->middleware('ability:notifications:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_MESSAGE_MUTE, [ThreadFollowApiController::class, 'unmuteMessage'])->middleware('ability:notifications:write');
            Route::get(ApiRoutes::COMMUNITY_SPACE_NOTIFICATION_LEVEL, [NotificationLevelApiController::class, 'show'])->middleware('ability:notifications:read');
            Route::put(ApiRoutes::COMMUNITY_SPACE_NOTIFICATION_LEVEL, [NotificationLevelApiController::class, 'update'])->middleware('ability:notifications:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_NOTIFICATION_LEVEL, [NotificationLevelApiController::class, 'destroy'])->middleware('ability:notifications:write');
            // The visit of a space: the read marker behind the dots of the navigation (#1476)
            Route::put(ApiRoutes::COMMUNITY_SPACE_VISIT, [SpaceVisitApiController::class, 'update'])->middleware('ability:notifications:write');

            // Messages of chat spaces (#1185)
            Route::get(ApiRoutes::COMMUNITY_SPACE_MESSAGES, [ChatMessageApiController::class, 'index'])->middleware('ability:chat:read');
            Route::post(ApiRoutes::COMMUNITY_SPACE_MESSAGES, [ChatMessageApiController::class, 'store'])->middleware('ability:chat:write')->middleware('throttle:messages');
            Route::post(ApiRoutes::COMMUNITY_SPACE_MESSAGES_READ, [ChatMessageApiController::class, 'read'])->middleware('ability:chat:read');
            Route::get(ApiRoutes::COMMUNITY_SPACE_MESSAGE, [ChatMessageApiController::class, 'show'])->middleware('ability:chat:read');
            Route::patch(ApiRoutes::COMMUNITY_SPACE_MESSAGE, [ChatMessageApiController::class, 'update'])->middleware('ability:chat:write')->middleware('throttle:messages');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_MESSAGE, [ChatMessageApiController::class, 'destroy'])->middleware('ability:chat:write');
            Route::get(ApiRoutes::COMMUNITY_SPACE_MESSAGE_THREAD, [ChatMessageApiController::class, 'thread'])->middleware('ability:chat:read');
            Route::get(ApiRoutes::COMMUNITY_SPACE_MESSAGE_REACTIONS, [ReactionApiController::class, 'listMessage'])->middleware('ability:chat:read');
            Route::post(ApiRoutes::COMMUNITY_SPACE_MESSAGE_REACTIONS, [ReactionApiController::class, 'toggleMessage'])->middleware('ability:chat:write')->middleware('throttle:reactions');

            // Pages of page spaces (#1179)
            Route::post(ApiRoutes::COMMUNITY_SPACE_PAGES, [PageApiController::class, 'store'])->middleware('ability:pages:write');
            Route::post(ApiRoutes::COMMUNITY_SPACE_PAGES_ORDER, [PageApiController::class, 'reorder'])->middleware('ability:pages:write');
            Route::patch(ApiRoutes::COMMUNITY_SPACE_PAGE, [PageApiController::class, 'update'])->middleware('ability:pages:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_PAGE, [PageApiController::class, 'destroy'])->middleware('ability:pages:write');

            // The comments of a lesson or a page (#1440, ADR 0097), as the comments of an event, and their switch
            Route::post(ApiRoutes::COMMUNITY_SPACE_PAGE_COMMENTS, [PageCommentApiController::class, 'store'])->middleware('ability:pages:write')->middleware('throttle:comments');
            Route::patch(ApiRoutes::COMMUNITY_SPACE_PAGE_COMMENT, [PageCommentApiController::class, 'update'])->middleware('ability:pages:write')->middleware('throttle:comments');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_PAGE_COMMENT, [PageCommentApiController::class, 'destroy'])->middleware('ability:pages:write');
            Route::get(ApiRoutes::COMMUNITY_SPACE_PAGE_COMMENT_REACTIONS, [ReactionApiController::class, 'listPageComment'])->middleware('ability:pages:read');
            Route::post(ApiRoutes::COMMUNITY_SPACE_PAGE_COMMENT_REACTIONS, [ReactionApiController::class, 'togglePageComment'])->middleware('ability:pages:write')->middleware('throttle:reactions');
            Route::put(ApiRoutes::COMMUNITY_SPACE_PAGE_COMMENTS_CLOSED, [PageCommentApiController::class, 'close'])->middleware('ability:pages:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_PAGE_COMMENTS_CLOSED, [PageCommentApiController::class, 'open'])->middleware('ability:pages:write');

            // The free previews (#1881, ADR 0086). The mark says who reads a page, so it is a setting of the space and not a text:
            // communities:write. Every member reads the free ones, and changes only their own marks
            Route::put(ApiRoutes::COMMUNITY_SPACE_PAGE_FREE_PREVIEW, [PageFreePreviewApiController::class, 'update'])->middleware('ability:communities:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_PAGE_FREE_PREVIEW, [PageFreePreviewApiController::class, 'destroy'])->middleware('ability:communities:write');
            Route::get(ApiRoutes::COMMUNITY_FREE_PREVIEWS, [FreePreviewApiController::class, 'index'])->middleware('ability:pages:read');
            Route::patch(ApiRoutes::COMMUNITY_FREE_PREVIEWS, [FreePreviewApiController::class, 'update'])->middleware('ability:communities:write');
            Route::get(ApiRoutes::COMMUNITY_FREE_PREVIEW, [FreePreviewApiController::class, 'show'])->middleware('ability:pages:read');
            Route::get(ApiRoutes::COMMUNITY_FREE_PREVIEW_MATERIAL_DOWNLOAD, [FreePreviewApiController::class, 'download'])->middleware('ability:pages:read');
            Route::put(ApiRoutes::COMMUNITY_FREE_PREVIEW_DONE, [FreePreviewApiController::class, 'markDone'])->middleware('ability:pages:read');
            Route::delete(ApiRoutes::COMMUNITY_OWN_MARK, [OwnMarkApiController::class, 'destroy'])->middleware('ability:pages:read');

            // Course progress of the current member (#1304): it changes only their own data, so pages:read is enough
            Route::get(ApiRoutes::COMMUNITY_SPACE_PROGRESS, [LessonProgressApiController::class, 'show'])->middleware('ability:pages:read');
            Route::put(ApiRoutes::COMMUNITY_SPACE_PAGE_PROGRESS, [LessonProgressApiController::class, 'store'])->middleware('ability:pages:read');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_PAGE_PROGRESS, [LessonProgressApiController::class, 'destroy'])->middleware('ability:pages:read');

            // The quiz of a lesson (#1335, ADR 0038): managers write it; an attempt changes only the member's own data
            Route::get(ApiRoutes::COMMUNITY_SPACE_PAGE_QUIZ, [QuizApiController::class, 'show'])->middleware('ability:pages:read');
            Route::put(ApiRoutes::COMMUNITY_SPACE_PAGE_QUIZ, [QuizApiController::class, 'update'])->middleware('ability:pages:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_PAGE_QUIZ, [QuizApiController::class, 'destroy'])->middleware('ability:pages:write');
            Route::post(ApiRoutes::COMMUNITY_SPACE_PAGE_QUIZ_ATTEMPTS, [QuizApiController::class, 'attempt'])->middleware('ability:pages:read')->middleware('throttle:quiz-attempts');

            // Supplementary materials of course spaces (#1336, ADR 0037): members read and download, managers change
            Route::post(ApiRoutes::COMMUNITY_SPACE_MATERIALS, [CourseMaterialApiController::class, 'store'])->middleware('ability:pages:write')->middleware('throttle:uploads');
            Route::post(ApiRoutes::COMMUNITY_SPACE_MATERIALS_ORDER, [CourseMaterialApiController::class, 'reorder'])->middleware('ability:pages:write');
            Route::patch(ApiRoutes::COMMUNITY_SPACE_MATERIAL, [CourseMaterialApiController::class, 'update'])->middleware('ability:pages:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_MATERIAL, [CourseMaterialApiController::class, 'destroy'])->middleware('ability:pages:write');
            Route::get(ApiRoutes::COMMUNITY_SPACE_MATERIAL_DOWNLOAD, [CourseMaterialApiController::class, 'download'])->middleware('ability:pages:read');

            // Resources of resources spaces (ADR 0015)
            Route::post(ApiRoutes::COMMUNITY_SPACE_RESOURCES, [CommunityResourceApiController::class, 'store'])->middleware('ability:resources:create,resources:write')->middleware('throttle:captures');
            Route::patch(ApiRoutes::COMMUNITY_SPACE_RESOURCE, [CommunityResourceApiController::class, 'update'])->middleware('ability:resources:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_RESOURCE, [CommunityResourceApiController::class, 'destroy'])->middleware('ability:resources:write');
            Route::post(ApiRoutes::COMMUNITY_SPACE_RESOURCE_CAPTURE, [CommunityResourceApiController::class, 'capture'])->middleware('ability:resources:write')->middleware('throttle:captures');

            // Events of events spaces (#1513, ADR 0053)
            Route::post(ApiRoutes::COMMUNITY_SPACE_EVENTS, [EventApiController::class, 'store'])->middleware('ability:events:write')->middleware('throttle:events');
            Route::patch(ApiRoutes::COMMUNITY_SPACE_EVENT, [EventApiController::class, 'update'])->middleware('ability:events:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_EVENT, [EventApiController::class, 'destroy'])->middleware('ability:events:write');
            Route::put(ApiRoutes::COMMUNITY_SPACE_EVENT_STATE, [EventApiController::class, 'state'])->middleware('ability:events:write')->middleware('throttle:event-states');
            Route::post(ApiRoutes::COMMUNITY_SPACE_EVENT_DUPLICATE, [EventApiController::class, 'duplicate'])->middleware('ability:events:write')->middleware('throttle:events');
            // The replay of an event (#1936, ADR 0096): the members read what is published, the host, the owner and the admins
            // change it
            Route::get(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, [EventReplayApiController::class, 'show'])->middleware('ability:events:read');
            Route::get(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_FILM, [EventReplayApiController::class, 'film'])->middleware('ability:events:read');
            Route::patch(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, [EventReplayApiController::class, 'update'])->middleware('ability:events:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, [EventReplayApiController::class, 'destroy'])->middleware('ability:events:write');
            Route::post(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_NEXT, [EventReplayApiController::class, 'makeNext'])->middleware('ability:events:write');
            Route::patch(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_NEXT, [EventReplayApiController::class, 'publishNext'])->middleware('ability:events:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_NEXT, [EventReplayApiController::class, 'dropNext'])->middleware('ability:events:write');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_PERSON, [EventReplayApiController::class, 'takeOut'])->middleware('ability:events:write');
            Route::patch(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_REQUEST, [EventReplayApiController::class, 'answer'])->middleware('ability:events:write');
            // The live room of an event (#1931, ADR 0092 and 0093). `rooms:join` never runs a room, and `rooms:run` gives no place
            Route::middleware('feature:rooms')->group(static function (): void {
                Route::get(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM, [EventRoomApiController::class, 'show'])->middleware('ability:events:read');
                Route::post(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_SESSIONS, [EventRoomApiController::class, 'open'])->middleware('ability:rooms:run');
                Route::post(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_END, [EventRoomApiController::class, 'end'])->middleware('ability:rooms:run');
                Route::post(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_PLACE, [EventRoomApiController::class, 'join'])->middleware('ability:rooms:join')->middleware('throttle:room-places');
                Route::patch(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_PLACE, [EventRoomApiController::class, 'change'])->middleware('ability:rooms:join')->middleware('throttle:room-cameras');
                Route::delete(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_PLACE, [EventRoomApiController::class, 'leave'])->middleware('ability:rooms:join');
                Route::delete(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_UNUSED_PLACE, [EventRoomApiController::class, 'giveBack'])->middleware('ability:rooms:join');
                Route::patch(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_PERSON, [EventRoomApiController::class, 'turnOff'])->middleware('ability:rooms:run')->middleware('throttle:room-people');
                Route::delete(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_PERSON, [EventRoomApiController::class, 'remove'])->middleware('ability:rooms:run')->middleware('throttle:room-people');
                Route::delete(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_HANDS, [EventRoomApiController::class, 'lowerHands'])->middleware('ability:rooms:run')->middleware('throttle:room-people');
                Route::post(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_GROUPS, [EventRoomApiController::class, 'openGroups'])->middleware('ability:rooms:run')->middleware('throttle:room-people');
                Route::delete(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_GROUPS, [EventRoomApiController::class, 'closeGroups'])->middleware('ability:rooms:run')->middleware('throttle:room-people');
                // Its recording (#1939). The answer of a person has a limit of its own, so nothing else uses up a no
                Route::middleware('feature:recordings')->group(static function (): void {
                    Route::post(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_RECORDING, [EventRoomRecordingApiController::class, 'start'])->middleware('ability:rooms:run')->middleware('throttle:room-recordings');
                    Route::delete(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_RECORDING, [EventRoomRecordingApiController::class, 'stop'])->middleware('ability:rooms:run');
                    Route::post(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_RECORDING_SKIP, [EventRoomRecordingApiController::class, 'skip'])->middleware('ability:rooms:run')->middleware('throttle:room-recordings');
                    Route::put(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_ANSWER, [EventRoomRecordingApiController::class, 'answer'])->middleware('ability:rooms:join')->middleware('throttle:room-answers');
                });
            });
            // The answers of members to an event (#1515, ADR 0053): a member reads and sets their own answer; the host, the
            // owner and the admins read the list, with an ability that is never in the default set of a token
            Route::get(ApiRoutes::COMMUNITY_SPACE_EVENT_ANSWER, [EventAnswerApiController::class, 'show'])->middleware('ability:events:read');
            Route::put(ApiRoutes::COMMUNITY_SPACE_EVENT_ANSWER, [EventAnswerApiController::class, 'update'])->middleware('ability:events:write')->middleware('throttle:event-answers');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_EVENT_ANSWER, [EventAnswerApiController::class, 'destroy'])->middleware('ability:events:write')->middleware('throttle:event-answers');
            Route::get(ApiRoutes::COMMUNITY_SPACE_EVENT_ANSWERS, [EventAnswerApiController::class, 'index'])->middleware('ability:event-answers:read');
            // The calendar file of an event (#1515, ADR 0053): for a member, built at each request, never stored. A browser opens it
            // with a plain link: a refusal is the JSON error of the API, never a page saved as the file
            Route::get(ApiRoutes::COMMUNITY_SPACE_EVENT_CALENDAR_FILE, [EventCalendarFileApiController::class, 'show'])->middleware(['json-refusals', 'ability:events:read', 'throttle:calendar-files']);
            // The comments of an event (#1516, ADR 0053), as the comments of a resource. No reaction on the event itself
            Route::post(ApiRoutes::COMMUNITY_SPACE_EVENT_COMMENTS, [EventCommentApiController::class, 'store'])->middleware('ability:events:write')->middleware('throttle:comments');
            Route::patch(ApiRoutes::COMMUNITY_SPACE_EVENT_COMMENT, [EventCommentApiController::class, 'update'])->middleware('ability:events:write')->middleware('throttle:comments');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_EVENT_COMMENT, [EventCommentApiController::class, 'destroy'])->middleware('ability:events:write');
            Route::get(ApiRoutes::COMMUNITY_SPACE_EVENT_COMMENT_REACTIONS, [ReactionApiController::class, 'listEventComment'])->middleware('ability:events:read');
            Route::post(ApiRoutes::COMMUNITY_SPACE_EVENT_COMMENT_REACTIONS, [ReactionApiController::class, 'toggleEventComment'])->middleware('ability:events:write')->middleware('throttle:reactions');
            // The chat of the live sessions of an event (#1935, ADR 0103). Not a part of the live rooms: what people wrote is read
            // also when the rooms are switched off
            Route::get(ApiRoutes::COMMUNITY_SPACE_EVENT_MESSAGES, [EventMessageApiController::class, 'index'])->middleware('ability:chat:read');
            Route::post(ApiRoutes::COMMUNITY_SPACE_EVENT_MESSAGES, [EventMessageApiController::class, 'store'])->middleware('ability:chat:write')->middleware('throttle:messages');
            Route::get(ApiRoutes::COMMUNITY_SPACE_EVENT_MESSAGE, [EventMessageApiController::class, 'show'])->middleware('ability:chat:read');
            Route::patch(ApiRoutes::COMMUNITY_SPACE_EVENT_MESSAGE, [EventMessageApiController::class, 'update'])->middleware('ability:chat:write')->middleware('throttle:messages');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_EVENT_MESSAGE, [EventMessageApiController::class, 'destroy'])->middleware('ability:chat:write');
            Route::get(ApiRoutes::COMMUNITY_SPACE_EVENT_MESSAGE_THREAD, [EventMessageApiController::class, 'thread'])->middleware('ability:chat:read');
            Route::get(ApiRoutes::COMMUNITY_SPACE_EVENT_MESSAGE_REACTIONS, [ReactionApiController::class, 'listEventMessage'])->middleware('ability:chat:read');
            Route::post(ApiRoutes::COMMUNITY_SPACE_EVENT_MESSAGE_REACTIONS, [ReactionApiController::class, 'toggleEventMessage'])->middleware('ability:chat:write')->middleware('throttle:reactions');

            // Comments on resources (#1034)
            Route::post(ApiRoutes::COMMUNITY_SPACE_RESOURCE_COMMENTS, [CommunityResourceCommentApiController::class, 'store'])->middleware('ability:resources:write')->middleware('throttle:comments');
            Route::patch(ApiRoutes::COMMUNITY_SPACE_RESOURCE_COMMENT, [CommunityResourceCommentApiController::class, 'update'])->middleware('ability:resources:write')->middleware('throttle:comments');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_RESOURCE_COMMENT, [CommunityResourceCommentApiController::class, 'destroy'])->middleware('ability:resources:write');
            Route::get(ApiRoutes::COMMUNITY_SPACE_RESOURCE_COMMENT_REACTIONS, [ReactionApiController::class, 'listResourceComment'])->middleware('ability:resources:read');
            Route::post(ApiRoutes::COMMUNITY_SPACE_RESOURCE_COMMENT_REACTIONS, [ReactionApiController::class, 'toggleResourceComment'])->middleware('ability:resources:write')->middleware('throttle:reactions');

            // Comments (#1175)
            Route::post(ApiRoutes::COMMUNITY_SPACE_POST_COMMENTS, [CommentApiController::class, 'store'])->middleware('ability:posts:write')->middleware('throttle:comments');
            Route::patch(ApiRoutes::COMMUNITY_SPACE_POST_COMMENT, [CommentApiController::class, 'update'])->middleware('ability:posts:write')->middleware('throttle:comments');
            Route::delete(ApiRoutes::COMMUNITY_SPACE_POST_COMMENT, [CommentApiController::class, 'destroy'])->middleware('ability:posts:write');

            // Reactions (#1176)
            Route::get(ApiRoutes::COMMUNITY_SPACE_POST_REACTIONS, [ReactionApiController::class, 'listPost'])->middleware('ability:posts:read');
            Route::post(ApiRoutes::COMMUNITY_SPACE_POST_REACTIONS, [ReactionApiController::class, 'togglePost'])->middleware('ability:posts:write')->middleware('throttle:reactions');
            Route::get(ApiRoutes::COMMUNITY_SPACE_POST_COMMENT_REACTIONS, [ReactionApiController::class, 'listComment'])->middleware('ability:posts:read');
            Route::post(ApiRoutes::COMMUNITY_SPACE_POST_COMMENT_REACTIONS, [ReactionApiController::class, 'toggleComment'])->middleware('ability:posts:write')->middleware('throttle:reactions');
        });

        Route::post(ApiRoutes::COMMUNITY_UPLOADS, [UploadApiController::class, 'store'])->middleware('ability:posts:write')->middleware('throttle:uploads');

        // Members (#1177 search, #1242 management)
        // Direct messages (#1186, ADR 0028). scopeBindings: a conversation of another community, or a message of another
        // conversation, gives a 404
        Route::get(ApiRoutes::COMMUNITY_CONVERSATIONS, [ConversationApiController::class, 'index'])->middleware('ability:messages:read');
        Route::post(ApiRoutes::COMMUNITY_CONVERSATIONS, [ConversationApiController::class, 'store'])->middleware('ability:messages:write')->middleware('throttle:messages');
        Route::scopeBindings()->group(function () {
            Route::get(ApiRoutes::COMMUNITY_CONVERSATION, [ConversationApiController::class, 'show'])->middleware('ability:messages:read');
            Route::get(ApiRoutes::COMMUNITY_CONVERSATION_MESSAGES, [ConversationApiController::class, 'messages'])->middleware('ability:messages:read');
            Route::post(ApiRoutes::COMMUNITY_CONVERSATION_MESSAGES, [ConversationApiController::class, 'send'])->middleware('ability:messages:write')->middleware('throttle:messages');
            Route::post(ApiRoutes::COMMUNITY_CONVERSATION_READ, [ConversationApiController::class, 'read'])->middleware('ability:messages:read');
            // A participant leaves a group conversation (ADR 0028)
            Route::delete(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, [ConversationApiController::class, 'leave'])->middleware('ability:messages:write');
            Route::get(ApiRoutes::COMMUNITY_CONVERSATION_MESSAGE, [ConversationApiController::class, 'message'])->middleware('ability:messages:read');
            Route::patch(ApiRoutes::COMMUNITY_CONVERSATION_MESSAGE, [ConversationApiController::class, 'updateMessage'])->middleware('ability:messages:write')->middleware('throttle:messages');
            Route::delete(ApiRoutes::COMMUNITY_CONVERSATION_MESSAGE, [ConversationApiController::class, 'destroyMessage'])->middleware('ability:messages:write');
            Route::get(ApiRoutes::COMMUNITY_CONVERSATION_MESSAGE_REACTIONS, [ReactionApiController::class, 'listDirectMessage'])->middleware('ability:messages:read');
            Route::post(ApiRoutes::COMMUNITY_CONVERSATION_MESSAGE_REACTIONS, [ReactionApiController::class, 'toggleDirectMessage'])->middleware('ability:messages:write')->middleware('throttle:reactions');
        });

        // The notifications of the current member, in every community (#1474, ADR 0042). Own rows only: the row of another
        // member gives a 404. The abilities are not in the default set of a new token
        Route::get(ApiRoutes::NOTIFICATIONS, [NotificationApiController::class, 'index'])->middleware('ability:notifications:read');
        Route::get(ApiRoutes::NOTIFICATIONS_COUNT, [NotificationApiController::class, 'count'])->middleware('ability:notifications:read');
        Route::post(ApiRoutes::NOTIFICATIONS_SEEN, [NotificationApiController::class, 'seen'])->middleware('ability:notifications:write');
        // "I am caught up" (#1475): the rows of "Following" are read, "Needs you" is never touched
        Route::post(ApiRoutes::NOTIFICATIONS_CAUGHT_UP, [NotificationApiController::class, 'caughtUp'])->middleware('ability:notifications:write');
        // What the member chose for each space of a community, in one call (#1475)
        Route::get(ApiRoutes::COMMUNITY_NOTIFICATION_LEVELS, [NotificationLevelApiController::class, 'index'])->middleware('ability:notifications:read');
        // The data of the "Catch up" card (#1476)
        Route::get(ApiRoutes::COMMUNITY_CATCH_UP, [CatchUpApiController::class, 'show'])->middleware('ability:notifications:read');
        // The email status of the member and "Try this address again" (#1478, ADR 0054): own state only, once an hour for the lift
        Route::get(ApiRoutes::NOTIFICATIONS_EMAIL_STATUS, [EmailStatusApiController::class, 'show'])->middleware('ability:notifications:read');
        Route::delete(ApiRoutes::NOTIFICATIONS_EMAIL_SUPPRESSION, [EmailStatusApiController::class, 'destroySuppression'])->middleware('ability:notifications:write')->middleware('throttle:mail-suppression');
        // The settings of the notification email and "Pause all email" (#1393, ADR 0084): own account only
        Route::get(ApiRoutes::NOTIFICATIONS_EMAIL_SETTINGS, [NotificationEmailSettingsApiController::class, 'show'])->middleware('ability:notifications:read');
        Route::patch(ApiRoutes::NOTIFICATIONS_EMAIL_SETTINGS, [NotificationEmailSettingsApiController::class, 'update'])->middleware('ability:notifications:write');
        Route::put(ApiRoutes::NOTIFICATIONS_EMAIL_PAUSE, [NotificationEmailSettingsApiController::class, 'pause'])->middleware('ability:notifications:write');
        Route::delete(ApiRoutes::NOTIFICATIONS_EMAIL_PAUSE, [NotificationEmailSettingsApiController::class, 'endPause'])->middleware('ability:notifications:write');
        // "Stop all email from this community": the own choice of a member of the community
        Route::put(ApiRoutes::COMMUNITY_EMAIL_STOP, [NotificationEmailSettingsApiController::class, 'stopCommunity'])->middleware('ability:notifications:write');
        Route::delete(ApiRoutes::COMMUNITY_EMAIL_STOP, [NotificationEmailSettingsApiController::class, 'turnOnCommunity'])->middleware('ability:notifications:write');
        Route::put(ApiRoutes::NOTIFICATION_READ, [NotificationApiController::class, 'read'])->middleware('ability:notifications:write');
        Route::post(ApiRoutes::NOTIFICATION_UNREAD, [NotificationApiController::class, 'unread'])->middleware('ability:notifications:write');

        // Who is online now (#1187, ADR 0027)
        Route::get(ApiRoutes::COMMUNITY_ONLINE_MEMBERS, [OnlineMemberApiController::class, 'community'])->middleware('ability:communities:read');
        Route::scopeBindings()->group(function () {
            Route::get(ApiRoutes::COMMUNITY_SPACE_ONLINE_MEMBERS, [OnlineMemberApiController::class, 'space'])->middleware('ability:chat:read');
        });

        // The member list (#1242): the member directory (#148), the member management and the member fields read it
        Route::get(ApiRoutes::COMMUNITY_MEMBERS, [MemberApiController::class, 'index'])->middleware('ability:communities:read')->middleware('throttle:member-lists');
        // The search of a community (#123, ADR 0099): the list above for the members, and a route for each kind of text. `ability:a,b` passes
        // with one of its names, so the route of the comments has it four times: the comments are on four kinds of items
        Route::get(ApiRoutes::COMMUNITY_SEARCH_POSTS, [SearchApiController::class, 'posts'])->middleware(['ability:posts:read', 'throttle:searches']);
        Route::get(ApiRoutes::COMMUNITY_SEARCH_PAGES, [SearchApiController::class, 'pages'])->middleware(['ability:pages:read', 'throttle:searches']);
        Route::get(ApiRoutes::COMMUNITY_SEARCH_COMMENTS, [SearchApiController::class, 'comments'])->middleware(['ability:posts:read', 'ability:pages:read', 'ability:events:read', 'ability:resources:read', 'throttle:searches']);
        Route::patch(ApiRoutes::COMMUNITY_MEMBER, [MemberApiController::class, 'update'])->middleware('ability:communities:write');
        Route::delete(ApiRoutes::COMMUNITY_MEMBER, [MemberApiController::class, 'destroy'])->middleware('ability:communities:write');
        // The current member leaves the community (#1338), or joins an open one by themselves (#1486, ADR 0044)
        Route::delete(ApiRoutes::COMMUNITY_MEMBERSHIP, [MemberApiController::class, 'leave'])->middleware('ability:communities:write');
        // The access groups of the current member, and why they have each one (#1452)
        Route::get(ApiRoutes::COMMUNITY_MEMBERSHIP_ACCESS, [MemberApiController::class, 'access'])->middleware('ability:communities:read');
        Route::post(ApiRoutes::COMMUNITY_MEMBERSHIP, [MemberApiController::class, 'join'])->middleware('ability:communities:write')->middleware('throttle:joins');
        // The people whom a manager removed cannot join again by themselves, until a manager lifts it (#1486)
        Route::get(ApiRoutes::COMMUNITY_JOIN_BLOCKS, [CommunityJoinBlockApiController::class, 'index'])->middleware('ability:communities:read');
        Route::delete(ApiRoutes::COMMUNITY_JOIN_BLOCK, [CommunityJoinBlockApiController::class, 'destroy'])->middleware('ability:communities:write');
        // A member reports an item of the community, and withdraws their report (#1394, ADR 0081). The action counts the daily limit
        Route::post(ApiRoutes::COMMUNITY_REPORTS, [ReportApiController::class, 'store'])->middleware('ability:reports:write')->middleware('throttle:reports');
        Route::delete(ApiRoutes::COMMUNITY_REPORT, [ReportApiController::class, 'destroy'])->middleware('ability:reports:write');
        // The queue of the team (#1394, slice R2a): the cases that the person may decide, by rank and by space. scopeBindings:
        // a case of another community gives a 404. The count comes before the case, whose parameter would take its name
        Route::get(ApiRoutes::COMMUNITY_MODERATION_CASES, [ModerationCaseApiController::class, 'index'])->middleware('ability:moderation:read');
        Route::get(ApiRoutes::COMMUNITY_MODERATION_CASES_COUNT, [ModerationCaseApiController::class, 'count'])->middleware('ability:moderation:read');
        Route::scopeBindings()->group(function () {
            Route::get(ApiRoutes::COMMUNITY_MODERATION_CASE, [ModerationCaseApiController::class, 'show'])->middleware('ability:moderation:read');
            // The decision of the team (slice R2b): the removal of the member also needs communities:write, checked in the action
            Route::post(ApiRoutes::COMMUNITY_MODERATION_CASE_DECISION, [ModerationCaseApiController::class, 'decide'])->middleware('ability:moderation:write');
        });

        // The comments of the lessons and of the pages that the person manages (#1440, ADR 0097), and "No answer needed" on a thread
        Route::get(ApiRoutes::COMMUNITY_LESSON_COMMENTS, [LessonQuestionApiController::class, 'index'])->middleware('ability:pages:read');
        Route::put(ApiRoutes::COMMUNITY_LESSON_COMMENT_SETTLED, [LessonQuestionApiController::class, 'settle'])->middleware('ability:pages:write');
        Route::delete(ApiRoutes::COMMUNITY_LESSON_COMMENT_SETTLED, [LessonQuestionApiController::class, 'unsettle'])->middleware('ability:pages:write');

        // Access groups (#1241, ADR 0025). scopeBindings: a group of another community gives a 404
        Route::scopeBindings()->group(function () {
            Route::get(ApiRoutes::COMMUNITY_ACCESS_GROUPS, [AccessGroupApiController::class, 'index'])->middleware('ability:groups:read');
            Route::post(ApiRoutes::COMMUNITY_ACCESS_GROUPS, [AccessGroupApiController::class, 'store'])->middleware('ability:groups:write');
            Route::patch(ApiRoutes::COMMUNITY_ACCESS_GROUP, [AccessGroupApiController::class, 'update'])->middleware('ability:groups:write');
            Route::delete(ApiRoutes::COMMUNITY_ACCESS_GROUP, [AccessGroupApiController::class, 'destroy'])->middleware('ability:groups:write');
            Route::get(ApiRoutes::COMMUNITY_ACCESS_GROUP_MEMBERS, [AccessGroupApiController::class, 'members'])->middleware('ability:groups:read');
            Route::post(ApiRoutes::COMMUNITY_ACCESS_GROUP_MEMBERS, [AccessGroupApiController::class, 'addMember'])->middleware('ability:groups:write')->middleware('throttle:access-group-members');
            Route::delete(ApiRoutes::COMMUNITY_ACCESS_GROUP_MEMBER, [AccessGroupApiController::class, 'removeMember'])->middleware('ability:groups:write')->middleware('throttle:access-group-members');
            // The reasons of the members, one by one (#1452, ADR 0088): who loses an access soon, the end of one, the removal of one
            Route::get(ApiRoutes::COMMUNITY_ACCESS_GRANTS, [AccessGrantApiController::class, 'index'])->middleware('ability:groups:read');
            Route::patch(ApiRoutes::COMMUNITY_ACCESS_GRANT, [AccessGrantApiController::class, 'update'])->middleware('ability:groups:write')->middleware('throttle:access-group-members');
            Route::delete(ApiRoutes::COMMUNITY_ACCESS_GRANT, [AccessGrantApiController::class, 'destroy'])->middleware('ability:groups:write')->middleware('throttle:access-group-members');
            // An access group opens whole space groups (#1422, ADR 0041)
            Route::get(ApiRoutes::COMMUNITY_ACCESS_GROUP_SPACE_GROUPS, [AccessGroupApiController::class, 'spaceGroups'])->middleware('ability:groups:read');
            Route::put(ApiRoutes::COMMUNITY_ACCESS_GROUP_SPACE_GROUPS, [AccessGroupApiController::class, 'setSpaceGroups'])->middleware('ability:groups:write');
            // The entitlement keys that give the group (#1386, ADR 0047): owner and admins, in a listed community
            Route::get(ApiRoutes::COMMUNITY_ACCESS_GROUP_RULES, [AccessGroupApiController::class, 'rules'])->middleware('ability:groups:read');
            Route::put(ApiRoutes::COMMUNITY_ACCESS_GROUP_RULES, [AccessGroupApiController::class, 'setRules'])->middleware('ability:groups:write');
            Route::get(ApiRoutes::COMMUNITY_SPACE_GROUP_ACCESS_GROUPS, [SpaceGroupApiController::class, 'accessGroups'])->middleware('ability:groups:read');
            Route::put(ApiRoutes::COMMUNITY_SPACE_GROUP_ACCESS_GROUPS, [SpaceGroupApiController::class, 'setAccessGroups'])->middleware('ability:groups:write');
        });

        // Member tags (#1389, ADR 0060). scopeBindings: a tag of another community gives a 404
        Route::scopeBindings()->group(function () {
            Route::get(ApiRoutes::COMMUNITY_MEMBER_TAGS, [MemberTagApiController::class, 'index'])->middleware('ability:member-tags:read');
            Route::post(ApiRoutes::COMMUNITY_MEMBER_TAGS, [MemberTagApiController::class, 'store'])->middleware('ability:member-tags:write');
            Route::patch(ApiRoutes::COMMUNITY_MEMBER_TAG, [MemberTagApiController::class, 'update'])->middleware('ability:member-tags:write');
            Route::delete(ApiRoutes::COMMUNITY_MEMBER_TAG, [MemberTagApiController::class, 'destroy'])->middleware('ability:member-tags:write');
            Route::get(ApiRoutes::COMMUNITY_MEMBER_TAG_MEMBERS, [MemberTagApiController::class, 'members'])->middleware('ability:member-tags:read');
            Route::post(ApiRoutes::COMMUNITY_MEMBER_TAG_MEMBERS, [MemberTagApiController::class, 'addMember'])->middleware('ability:member-tags:write')->middleware('throttle:member-tag-members');
            Route::delete(ApiRoutes::COMMUNITY_MEMBER_TAG_MEMBER, [MemberTagApiController::class, 'removeMember'])->middleware('ability:member-tags:write')->middleware('throttle:member-tag-members');
        });

        // "Your programs" (#1868): what the person started, in every community
        Route::get(ApiRoutes::USER_PROGRAMS, [UserProgramApiController::class, 'index'])->middleware(['feature:programs', 'ability:programs:read']);

        // "Your cohorts" (#2063), in every community. Without programs there are no cohorts: the feature needs them
        Route::get(ApiRoutes::USER_COHORTS, [CohortPeopleApiController::class, 'mine'])->middleware(['feature:cohorts', 'ability:programs:read']);

        // Programs (#1861, ADR 0085). scopeBindings: a program of another community gives a 404
        Route::middleware('feature:programs')->scopeBindings()->group(function () {
            Route::get(ApiRoutes::COMMUNITY_PROGRAMS, [ProgramApiController::class, 'index'])->middleware('ability:programs:read');
            Route::post(ApiRoutes::COMMUNITY_PROGRAMS, [ProgramApiController::class, 'store'])->middleware('ability:programs:write');
            Route::post(ApiRoutes::COMMUNITY_PROGRAMS_REORDER, [ProgramApiController::class, 'reorder'])->middleware('ability:programs:write');
            // It reads the lessons of the course, as the picker does
            Route::post(ApiRoutes::COMMUNITY_PROGRAM_FROM_COURSE, [ProgramApiController::class, 'storeFromCourse'])->middleware(['ability:programs:write', 'ability:pages:read']);
            Route::get(ApiRoutes::COMMUNITY_PROGRAM, [ProgramApiController::class, 'show'])->middleware('ability:programs:read');
            Route::patch(ApiRoutes::COMMUNITY_PROGRAM, [ProgramApiController::class, 'update'])->middleware('ability:programs:write');
            Route::delete(ApiRoutes::COMMUNITY_PROGRAM, [ProgramApiController::class, 'destroy'])->middleware('ability:programs:write');
            Route::put(ApiRoutes::COMMUNITY_PROGRAM_PATH, [ProgramApiController::class, 'updatePath'])->middleware('ability:programs:write');
            Route::post(ApiRoutes::COMMUNITY_PROGRAM_PUBLISH, [ProgramApiController::class, 'publish'])->middleware('ability:programs:write');
            Route::post(ApiRoutes::COMMUNITY_PROGRAM_UNPUBLISH, [ProgramApiController::class, 'unpublish'])->middleware('ability:programs:write');
            Route::post(ApiRoutes::COMMUNITY_PROGRAM_ARCHIVE, [ProgramApiController::class, 'archive'])->middleware('ability:programs:write');
            // It names the groups of the door
            Route::get(ApiRoutes::COMMUNITY_PROGRAM_CHECK, [ProgramApiController::class, 'check'])->middleware(['ability:programs:write', 'ability:groups:read']);
            // The picker lists what the person reads. A token finds a kind with the ability to read it only (ProgramTargets::canRead)
            Route::get(ApiRoutes::COMMUNITY_PROGRAM_TARGETS, [ProgramTargetApiController::class, 'index'])->middleware('ability:programs:write');
            Route::get(ApiRoutes::COMMUNITY_PROGRAM_TARGETS_AT, [ProgramTargetApiController::class, 'at'])->middleware('ability:programs:write');
            Route::get(ApiRoutes::COMMUNITY_PROGRAM_TARGET_COURSE, [ProgramTargetApiController::class, 'course'])->middleware(['ability:programs:write', 'ability:pages:read']);
            // The progress of the person of the token (#1864): their own data, so the ability to read is enough (ADR 0034)
            Route::put(ApiRoutes::COMMUNITY_PROGRAM_ENROLMENT, [ProgramProgressApiController::class, 'start'])->middleware('ability:programs:read');
            Route::delete(ApiRoutes::COMMUNITY_PROGRAM_ENROLMENT, [ProgramProgressApiController::class, 'leave'])->middleware('ability:programs:read');
            Route::put(ApiRoutes::COMMUNITY_PROGRAM_STEP_MARK, [ProgramProgressApiController::class, 'mark'])->middleware('ability:programs:read');
            Route::delete(ApiRoutes::COMMUNITY_PROGRAM_STEP_MARK, [ProgramProgressApiController::class, 'unmark'])->middleware('ability:programs:read');
            Route::put(ApiRoutes::COMMUNITY_PROGRAM_STAGE_MARKS, [ProgramProgressApiController::class, 'markStage'])->middleware('ability:programs:read');
            Route::delete(ApiRoutes::COMMUNITY_PROGRAM_STAGE_MARKS, [ProgramProgressApiController::class, 'unmarkStage'])->middleware('ability:programs:read');
            Route::put(ApiRoutes::COMMUNITY_PROGRAM_STAGE_RESULT, [ProgramProgressApiController::class, 'markResult'])->middleware('ability:programs:read');
            Route::delete(ApiRoutes::COMMUNITY_PROGRAM_STAGE_RESULT, [ProgramProgressApiController::class, 'unmarkResult'])->middleware('ability:programs:read');
            // The cohorts of a program (#2062, ADR 0108)
            Route::middleware('feature:cohorts')->group(function () {
                Route::get(ApiRoutes::COMMUNITY_PROGRAM_COHORTS, [CohortApiController::class, 'index'])->middleware('ability:programs:read');
                Route::post(ApiRoutes::COMMUNITY_PROGRAM_COHORTS, [CohortApiController::class, 'store'])->middleware('ability:programs:write');
                // Before the route of one cohort: `check` is not a cuid
                Route::get(ApiRoutes::COMMUNITY_PROGRAM_COHORTS_CHECK, [CohortSpacesApiController::class, 'checkNew'])->middleware(['ability:programs:write', 'ability:groups:read']);
                Route::get(ApiRoutes::COMMUNITY_PROGRAM_COHORT_CHECK, [CohortSpacesApiController::class, 'check'])->middleware(['ability:programs:write', 'ability:groups:read']);
                Route::post(ApiRoutes::COMMUNITY_PROGRAM_COHORT_OPEN_SPACES, [CohortSpacesApiController::class, 'open'])->middleware(['ability:programs:write', 'ability:groups:write']);
                Route::get(ApiRoutes::COMMUNITY_PROGRAM_COHORT, [CohortApiController::class, 'show'])->middleware('ability:programs:read');
                Route::patch(ApiRoutes::COMMUNITY_PROGRAM_COHORT, [CohortApiController::class, 'update'])->middleware('ability:programs:write');
                Route::delete(ApiRoutes::COMMUNITY_PROGRAM_COHORT, [CohortApiController::class, 'destroy'])->middleware('ability:programs:write');
                Route::post(ApiRoutes::COMMUNITY_PROGRAM_COHORT_OPEN, [CohortApiController::class, 'open'])->middleware('ability:programs:write');
                Route::post(ApiRoutes::COMMUNITY_PROGRAM_COHORT_CLOSE, [CohortApiController::class, 'close'])->middleware('ability:programs:write');
                Route::put(ApiRoutes::COMMUNITY_PROGRAM_COHORT_HOSTS, [CohortApiController::class, 'setHosts'])->middleware('ability:programs:write');
                Route::get(ApiRoutes::COMMUNITY_PROGRAM_COHORT_PEOPLE, [CohortPeopleApiController::class, 'index'])->middleware('ability:programs:read');
                Route::delete(ApiRoutes::COMMUNITY_PROGRAM_COHORT_PERSON, [CohortPeopleApiController::class, 'takeOut'])->middleware('ability:programs:write');
                Route::post(ApiRoutes::COMMUNITY_PROGRAM_COHORT_PLACES, [CohortPeopleApiController::class, 'keep'])->middleware('ability:programs:write');
                Route::delete(ApiRoutes::COMMUNITY_PROGRAM_COHORT_PLACE, [CohortPeopleApiController::class, 'takeBack'])->middleware('ability:programs:write');
                // The yes lets other people read what the person does, and a leave takes an access away: a token that only reads does neither
                Route::post(ApiRoutes::COMMUNITY_PROGRAM_COHORT_ENTRY, [CohortPeopleApiController::class, 'enter'])->middleware('ability:programs:write');
                Route::delete(ApiRoutes::COMMUNITY_PROGRAM_COHORT_ENTRY, [CohortPeopleApiController::class, 'leave'])->middleware('ability:programs:write');
                Route::post(ApiRoutes::COMMUNITY_PROGRAM_COHORT_PLACE_DECLINE, [CohortPeopleApiController::class, 'decline'])->middleware('ability:programs:write');
            });
        });

        // Invitations (#1242). scopeBindings: an invitation of another community gives a 404
        Route::scopeBindings()->group(function () {
            Route::get(ApiRoutes::COMMUNITY_INVITATIONS, [CommunityInvitationApiController::class, 'index'])->middleware('ability:communities:read');
            Route::post(ApiRoutes::COMMUNITY_INVITATIONS, [CommunityInvitationApiController::class, 'store'])->middleware('ability:communities:write')->middleware('throttle:invitations');
            Route::delete(ApiRoutes::COMMUNITY_INVITATION, [CommunityInvitationApiController::class, 'destroy'])->middleware('ability:communities:write');
        });

        // Invitations from a file (#1390, ADR 0061). scopeBindings: an import of another community gives a 404
        Route::scopeBindings()->group(function () {
            Route::post(ApiRoutes::COMMUNITY_INVITATION_IMPORTS, [InvitationImportApiController::class, 'store'])->middleware('ability:invitations:write')->middleware('throttle:invitation-imports');
            Route::get(ApiRoutes::COMMUNITY_INVITATION_IMPORTS, [InvitationImportApiController::class, 'index'])->middleware('ability:invitations:read');
            Route::get(ApiRoutes::COMMUNITY_INVITATION_IMPORT, [InvitationImportApiController::class, 'show'])->middleware('ability:invitations:read');
            Route::get(ApiRoutes::COMMUNITY_INVITATION_IMPORT_ROWS, [InvitationImportApiController::class, 'rows'])->middleware('ability:invitations:read');
            Route::post(ApiRoutes::COMMUNITY_INVITATION_IMPORT_CONFIRM, [InvitationImportApiController::class, 'confirm'])->middleware('ability:invitations:write')->middleware('throttle:invitation-imports');
            Route::post(ApiRoutes::COMMUNITY_INVITATION_IMPORT_RESEND, [InvitationImportApiController::class, 'resend'])->middleware('ability:invitations:write')->middleware('throttle:invitation-imports');
            Route::delete(ApiRoutes::COMMUNITY_INVITATION_IMPORT, [InvitationImportApiController::class, 'destroy'])->middleware('ability:invitations:write');
        });

        // Invite links (#1391, ADR 0062): the routes of the owner and the admins. scopeBindings: a link of another community
        // gives a 404. The abilities are not in the default set of a new token
        Route::scopeBindings()->group(function () {
            Route::get(ApiRoutes::COMMUNITY_INVITE_LINKS, [InviteLinkApiController::class, 'index'])->middleware('ability:invite-links:read');
            Route::post(ApiRoutes::COMMUNITY_INVITE_LINKS, [InviteLinkApiController::class, 'store'])->middleware('ability:invite-links:write');
            Route::get(ApiRoutes::COMMUNITY_INVITE_LINK, [InviteLinkApiController::class, 'show'])->middleware('ability:invite-links:read');
            Route::patch(ApiRoutes::COMMUNITY_INVITE_LINK, [InviteLinkApiController::class, 'update'])->middleware('ability:invite-links:write');
            Route::delete(ApiRoutes::COMMUNITY_INVITE_LINK, [InviteLinkApiController::class, 'destroy'])->middleware('ability:invite-links:write');
            Route::get(ApiRoutes::COMMUNITY_INVITE_LINK_USES, [InviteLinkApiController::class, 'uses'])->middleware('ability:invite-links:read');
        });
        // The person who opens an invite link: what it opens, and the join. Every link that does not work gives one 404
        Route::get(ApiRoutes::INVITE_LINK, [InviteLinkJoinApiController::class, 'show'])->middleware('ability:communities:read')->middleware('throttle:invite-links');
        Route::post(ApiRoutes::INVITE_LINK_MEMBERSHIP, [InviteLinkJoinApiController::class, 'join'])->middleware('ability:communities:write')->middleware('throttle:joins');

        // The plans of a community, for an administrator of the instance (#1910, ADR 0090): the person is checked first, for a session
        // and for each token. Everybody else gets the answer of an address that does not exist (HideInstanceRoutes). scopeBindings: a
        // plan of another community gives a 404
        Route::middleware(['feature:plans', 'instance.administrator'])->scopeBindings()->group(function () {
            Route::get(ApiRoutes::INSTANCE_COMMUNITY_PLAN_GRANTS, [InstancePlanGrantApiController::class, 'index'])->middleware('ability:instance:read');
            Route::post(ApiRoutes::INSTANCE_COMMUNITY_PLAN_GRANTS, [InstancePlanGrantApiController::class, 'store'])->middleware('ability:instance:write');
            Route::delete(ApiRoutes::INSTANCE_COMMUNITY_PLAN_GRANT, [InstancePlanGrantApiController::class, 'destroy'])->middleware('ability:instance:write');
        });

        Route::post(ApiRoutes::MARKDOWN_PREVIEW, [MarkdownApiController::class, 'preview'])->middleware('ability:posts:read')->middleware('throttle:markdown-preview');
    });
});
