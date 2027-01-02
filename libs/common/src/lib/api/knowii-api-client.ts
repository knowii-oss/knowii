import {
  COMMUNITY_API_BASE_PATH,
  COMMUNITY_API_PARAM_MODERATION_CASE,
  COMMUNITY_MODERATION_CASE_API_PATH,
  COMMUNITY_MODERATION_CASE_DECISION_API_PATH,
  COMMUNITY_API_PARAM_REPORT,
  COMMUNITY_LESSON_COMMENT_SETTLED_API_PATH,
  COMMUNITY_LESSON_COMMENTS_API_PATH,
  COMMUNITY_MODERATION_CASES_API_PATH,
  COMMUNITY_REPORT_API_PATH,
  COMMUNITY_REPORTS_API_PATH,
  USER_MODERATION_DECISIONS_API_PATH,
  USER_REPORTS_API_PATH,
  COMMUNITY_MODERATION_CASES_COUNT_API_PATH,
  COMMUNITY_API_PARAM_INVITATION_IMPORT,
  COMMUNITY_INVITATION_IMPORT_API_PATH,
  COMMUNITY_INVITATION_IMPORT_CONFIRM_API_PATH,
  COMMUNITY_INVITATION_IMPORT_RESEND_API_PATH,
  COMMUNITY_INVITATION_IMPORT_ROWS_API_PATH,
  COMMUNITY_INVITATION_IMPORTS_API_PATH,
  COMMUNITY_API_IS_NAME_AVAILABLE_PATH,
  COMMUNITY_OWNERSHIP_OFFER_ACCEPTANCE_API_PATH,
  COMMUNITY_OWNERSHIP_OFFER_API_PATH,
  USER_AVATAR_API_PATH,
  USER_BLOCKS_API_PATH,
  USER_FREQUENT_EMOJI_API_PATH,
  USER_GETTING_STARTED_API_PATH,
  USER_EVENTS_API_PATH,
  USER_RECORDING_API_PATH,
  USER_RECORDING_REQUESTS_API_PATH,
  USER_RECORDINGS_API_PATH,
  USER_COHORTS_API_PATH,
  USER_PROGRAMS_API_PATH,
  USER_PROGRAMS_PER_PAGE,
  CONVERSATION_API_PARAM_CONVERSATION,
  COMMUNITY_CONVERSATIONS_API_PATH,
  COMMUNITY_CONVERSATION_API_PATH,
  COMMUNITY_CONVERSATION_MESSAGES_API_PATH,
  COMMUNITY_CONVERSATION_PARTICIPATION_API_PATH,
  COMMUNITY_CONVERSATION_READ_API_PATH,
  COMMUNITY_CONVERSATION_MESSAGE_API_PATH,
  COMMUNITY_CONVERSATION_MESSAGE_REACTIONS_API_PATH,
  USER_IDENTITIES_API_PATH,
  USER_ONLINE_STATUS_API_PATH,
  USER_MEMBER_LIST_API_PATH,
  COMMUNITY_ONLINE_MEMBERS_API_PATH,
  COMMUNITY_SPACE_ONLINE_MEMBERS_API_PATH,
  COMMUNITY_SPACE_LOCK_SCREEN_API_PATH,
  COMMUNITY_API_PATH,
  COMMUNITY_API_PATH_PARAM_COMMUNITY,
  COMMUNITY_SPACE_API_PATH,
  COMMUNITY_SPACE_RESOURCE_API_PATH,
  COMMUNITY_SPACE_RESOURCE_CAPTURE_API_PATH,
  COMMUNITY_SPACE_RESOURCE_COMMENT_API_PATH,
  COMMUNITY_SPACE_RESOURCE_COMMENTS_API_PATH,
  COMMUNITY_SPACE_EVENT_COMMENTS_API_PATH,
  COMMUNITY_SPACE_EVENT_COMMENT_API_PATH,
  COMMUNITY_SPACE_RESOURCES_API_PATH,
  COMMUNITY_MEMBERS_API_PATH,
  COMMUNITY_MEMBER_API_PATH,
  COMMUNITY_MEMBERSHIP_ACCESS_API_PATH,
  COMMUNITY_MEMBERSHIP_API_PATH,
  COMMUNITY_JOIN_PAUSE_API_PATH,
  COMMUNITY_JOIN_POLICY_API_PATH,
  COMMUNITY_GETTING_STARTED_API_PATH,
  COMMUNITY_ONBOARDING_API_PATH,
  COMMUNITY_PLAN_API_PATH,
  COMMUNITY_STORAGE_API_PATH,
  COMMUNITY_INDEXING_API_PATH,
  COMMUNITY_JOIN_BLOCKS_API_PATH,
  COMMUNITY_JOIN_BLOCK_API_PATH,
  COMMUNITY_API_PARAM_MEMBER,
  COMMUNITY_INVITATIONS_API_PATH,
  COMMUNITY_INVITATION_API_PATH,
  COMMUNITY_API_PARAM_INVITATION,
  COMMUNITY_MODERATOR_PERMISSIONS_API_PATH,
  COMMUNITY_ACCESS_GROUPS_API_PATH,
  COMMUNITY_INVITE_LINKS_API_PATH,
  COMMUNITY_INVITE_LINK_API_PATH,
  COMMUNITY_INVITE_LINK_USES_API_PATH,
  COMMUNITY_API_PARAM_INVITE_LINK,
  INVITE_LINK_API_PATH,
  INVITE_LINK_MEMBERSHIP_API_PATH,
  INVITE_LINK_API_PARAM_TOKEN,
  COMMUNITY_MEMBER_TAGS_API_PATH,
  COMMUNITY_API_PARAM_COURSE,
  COMMUNITY_API_PARAM_PROGRAM,
  COMMUNITY_PROGRAM_API_PATH,
  COMMUNITY_PROGRAM_ARCHIVE_API_PATH,
  COMMUNITY_PROGRAMS_REORDER_API_PATH,
  COMMUNITY_PROGRAM_PATH_API_PATH,
  COMMUNITY_PROGRAM_CHECK_API_PATH,
  COMMUNITY_PROGRAM_PUBLISH_API_PATH,
  COMMUNITY_PROGRAM_TARGET_COURSE_API_PATH,
  COMMUNITY_PROGRAM_TARGETS_API_PATH,
  COMMUNITY_PROGRAM_TARGETS_AT_API_PATH,
  COMMUNITY_PROGRAM_UNPUBLISH_API_PATH,
  COMMUNITY_API_PARAM_PROGRAM_STAGE,
  COMMUNITY_API_PARAM_PROGRAM_STEP,
  COMMUNITY_PROGRAM_ENROLMENT_API_PATH,
  COMMUNITY_PROGRAM_FROM_COURSE_API_PATH,
  COMMUNITY_PROGRAM_STAGE_MARKS_API_PATH,
  COMMUNITY_PROGRAM_STAGE_RESULT_API_PATH,
  COMMUNITY_API_PARAM_COHORT,
  COMMUNITY_PROGRAM_COHORT_API_PATH,
  COMMUNITY_PROGRAM_COHORT_CHECK_API_PATH,
  COMMUNITY_PROGRAM_COHORT_CLOSE_API_PATH,
  COMMUNITY_PROGRAM_COHORT_ENTRY_API_PATH,
  COMMUNITY_PROGRAM_COHORT_HOSTS_API_PATH,
  COMMUNITY_PROGRAM_COHORT_OPEN_API_PATH,
  COMMUNITY_PROGRAM_COHORT_OPEN_SPACES_API_PATH,
  COMMUNITY_PROGRAM_COHORT_PEOPLE_API_PATH,
  COMMUNITY_PROGRAM_COHORT_PLACE_DECLINE_API_PATH,
  COMMUNITY_PROGRAM_COHORT_PLACES_API_PATH,
  COMMUNITY_PROGRAM_COHORTS_API_PATH,
  COMMUNITY_PROGRAM_COHORTS_CHECK_API_PATH,
  COMMUNITY_PROGRAM_STEP_MARK_API_PATH,
  COMMUNITY_PROGRAMS_API_PATH,
  COMMUNITY_MEMBER_TAG_API_PATH,
  COMMUNITY_MEMBER_TAG_MEMBERS_API_PATH,
  COMMUNITY_MEMBER_TAG_MEMBER_API_PATH,
  COMMUNITY_API_PARAM_MEMBER_TAG,
  COMMUNITY_ACCESS_GROUP_API_PATH,
  COMMUNITY_ACCESS_GRANT_API_PATH,
  COMMUNITY_ACCESS_GROUP_MEMBERS_API_PATH,
  COMMUNITY_ACCESS_GROUP_RULES_API_PATH,
  COMMUNITY_ACCESS_GROUP_SPACE_GROUPS_API_PATH,
  COMMUNITY_ACCESS_GROUP_MEMBER_API_PATH,
  COMMUNITY_API_PARAM_ACCESS_GRANT,
  COMMUNITY_API_PARAM_ACCESS_GROUP,
  COMMUNITY_UPLOADS_API_PATH,
  COMMUNITY_SPACE_GROUP_API_PATH,
  COMMUNITY_SPACE_GROUP_SPACES_REORDER_API_PATH,
  COMMUNITY_SPACE_GROUPS_API_PATH,
  COMMUNITY_SPACE_GROUPS_REORDER_API_PATH,
  COMMUNITY_SEARCH_COMMENTS_API_PATH,
  COMMUNITY_SEARCH_PAGES_API_PATH,
  COMMUNITY_SEARCH_POSTS_API_PATH,
  COMMUNITY_SPACES_API_PATH,
  COMMUNITY_SPACE_MESSAGE_API_PATH,
  COMMUNITY_SPACE_MESSAGE_REACTIONS_API_PATH,
  COMMUNITY_SPACE_MESSAGE_THREAD_API_PATH,
  COMMUNITY_SPACE_MESSAGES_API_PATH,
  COMMUNITY_SPACE_MESSAGES_READ_API_PATH,
  COMMUNITY_SPACE_PAGE_API_PATH,
  COMMUNITY_SPACE_PAGES_API_PATH,
  COMMUNITY_SPACE_PAGES_ORDER_API_PATH,
  COMMUNITY_SPACE_PAGE_PROGRESS_API_PATH,
  COMMUNITY_FREE_PREVIEW_DONE_API_PATH,
  COMMUNITY_FREE_PREVIEWS_API_PATH,
  COMMUNITY_SPACE_PAGE_COMMENT_API_PATH,
  COMMUNITY_SPACE_PAGE_COMMENTS_API_PATH,
  COMMUNITY_SPACE_PAGE_COMMENTS_CLOSED_API_PATH,
  COMMUNITY_SPACE_PAGE_FREE_PREVIEW_API_PATH,
  COMMUNITY_OWN_MARK_API_PATH,
  COMMUNITY_SPACE_PAGE_QUIZ_API_PATH,
  COMMUNITY_SPACE_PAGE_QUIZ_ATTEMPTS_API_PATH,
  COMMUNITY_SPACE_PROGRESS_API_PATH,
  COMMUNITY_SPACE_MATERIALS_API_PATH,
  COMMUNITY_SPACE_MATERIALS_ORDER_API_PATH,
  COMMUNITY_SPACE_MATERIAL_API_PATH,
  COMMUNITY_SPACE_MATERIAL_DOWNLOAD_API_PATH,
  SPACE_API_PARAM_MATERIAL,
  COMMUNITY_SPACE_POST_API_PATH,
  COMMUNITY_SPACE_POST_COMMENT_API_PATH,
  COMMUNITY_SPACE_POST_COMMENTS_API_PATH,
  SPACE_API_PARAM_COMMENT,
  COMMUNITY_SPACE_POST_PIN_API_PATH,
  COMMUNITY_SPACE_POSTS_API_PATH,
  COMMUNITY_EVENTS_API_PATH,
  COMMUNITY_SPACE_EVENTS_API_PATH,
  COMMUNITY_SPACE_EVENT_MESSAGES_API_PATH,
  COMMUNITY_SPACE_EVENT_MESSAGE_API_PATH,
  COMMUNITY_SPACE_EVENT_MESSAGE_REACTIONS_API_PATH,
  COMMUNITY_SPACE_EVENT_MESSAGE_THREAD_API_PATH,
  COMMUNITY_SPACE_EVENT_API_PATH,
  COMMUNITY_SPACE_EVENT_STATE_API_PATH,
  COMMUNITY_SPACE_EVENT_DUPLICATE_API_PATH,
  COMMUNITY_SPACE_EVENT_ANSWER_API_PATH,
  COMMUNITY_SPACE_EVENT_ANSWERS_API_PATH,
  COMMUNITY_SPACE_EVENT_REPLAY_API_PATH,
  COMMUNITY_SPACE_EVENT_REPLAY_NEXT_API_PATH,
  COMMUNITY_SPACE_EVENT_REPLAY_PERSON_API_PATH,
  COMMUNITY_SPACE_EVENT_REPLAY_REQUEST_API_PATH,
  COMMUNITY_SPACE_EVENT_ROOM_ANSWER_API_PATH,
  COMMUNITY_SPACE_EVENT_ROOM_API_PATH,
  COMMUNITY_SPACE_EVENT_ROOM_END_API_PATH,
  COMMUNITY_SPACE_EVENT_ROOM_HANDS_API_PATH,
  COMMUNITY_SPACE_EVENT_ROOM_PERSON_API_PATH,
  COMMUNITY_SPACE_EVENT_ROOM_PLACE_API_PATH,
  COMMUNITY_SPACE_EVENT_ROOM_RECORDING_API_PATH,
  COMMUNITY_SPACE_EVENT_ROOM_RECORDING_SKIP_API_PATH,
  COMMUNITY_SPACE_EVENT_ROOM_UNUSED_PLACE_API_PATH,
  COMMUNITY_SPACE_EVENT_ROOM_SESSIONS_API_PATH,
  COMMUNITY_SPACE_EVENT_CALENDAR_FILE_API_PATH,
  EVENT_ANSWERS_PER_PAGE,
  SPACE_API_PARAM_EVENT,
  COMMENTS_PER_PAGE,
  EVENTS_PER_PAGE,
  MARKDOWN_PREVIEW_API_PATH,
  SPACE_API_PARAM_MESSAGE,
  SPACE_API_PARAM_PAGE,
  SPACE_API_PARAM_POST,
  SPACE_API_PARAM_RESOURCE,
  FEATURES_API_PATH,
  SPACE_API_PARAM_COMMUNITY,
  SPACE_API_PARAM_SPACE,
  SPACE_API_PARAM_SPACE_GROUP,
  USERS_API_IS_USERNAME_AVAILABLE_PATH,
  NEWSLETTER_API_PATH,
  NOTIFICATIONS_PER_PAGE,
  NOTIFICATION_API_PARAM_NOTIFICATION,
  NOTIFICATION_READ_API_PATH,
  NOTIFICATION_UNREAD_API_PATH,
  NOTIFICATIONS_API_PATH,
  NOTIFICATIONS_COUNT_API_PATH,
  NOTIFICATIONS_SEEN_API_PATH,
  NOTIFICATIONS_CAUGHT_UP_API_PATH,
  NOTIFICATIONS_EMAIL_PAUSE_API_PATH,
  NOTIFICATIONS_EMAIL_SETTINGS_API_PATH,
  NOTIFICATIONS_EMAIL_STATUS_API_PATH,
  NOTIFICATIONS_EMAIL_SUPPRESSION_API_PATH,
  COMMUNITY_EMAIL_STOP_API_PATH,
  COMMUNITY_CATCH_UP_API_PATH,
  COMMUNITY_SPACE_VISIT_API_PATH,
  USER_TIME_ZONE_API_PATH,
  USER_NOTIFICATION_SETTINGS_API_PATH,
  COMMUNITY_NOTIFICATION_LEVELS_API_PATH,
  COMMUNITY_SPACE_NOTIFICATION_LEVEL_API_PATH,
  COMMUNITY_SPACE_POST_FOLLOW_API_PATH,
  COMMUNITY_SPACE_POST_MUTE_API_PATH,
  COMMUNITY_SPACE_MESSAGE_FOLLOW_API_PATH,
  COMMUNITY_SPACE_MESSAGE_MUTE_API_PATH,
} from '../constants';
import type { ContentRemovalInput, MemberRemovalInput } from '../types/removal.schema';
import type { InviteLink, InviteLinkForm, InviteLinkOpening, InviteLinkUpdate, InviteLinkUse } from '../types/invite-link.schema';
import { inviteLinkOpeningSchema, inviteLinkSchema, inviteLinkUseSchema } from '../types/invite-link.schema';
import type { CreateCommunityRequest } from './communities/create-community-request.schema';
import type { IsUsernameAvailableRequest } from './users/is-username-available-request.schema';
import type { DeleteCommunityRequest } from './communities/delete-community-request.schema';
import type { JoinWaitlistRequest } from './waitlist/join-waitlist-request.schema';
import { z } from 'zod';
import type {
  AccessGroup,
  AccessGroupForm,
  AccessGroupMember,
  AccessGroupMemberInput,
  AccessGroupSpaceGroup,
  OwnAccess,
} from '../types/access-group.schema';
import { accessGroupMemberSchema, accessGroupSchema, accessGroupSpaceGroupSchema, ownAccessSchema } from '../types/access-group.schema';
import type { GettingStarted, GettingStartedState } from '../types/getting-started.schema';
import { gettingStartedSchema } from '../types/getting-started.schema';
import type { InstanceFeatures } from '../types/instance-feature.schema';
import { instanceFeaturesSchema } from '../types/instance-feature.schema';
import type { Onboarding, OnboardingInput } from '../types/onboarding.schema';
import { onboardingSchema } from '../types/onboarding.schema';
import type { CommunityPlan } from '../types/community-plan.schema';
import { communityPlanSchema } from '../types/community-plan.schema';
import type { CommunityStorage } from '../types/community-storage.schema';
import { communityStorageSchema } from '../types/community-storage.schema';
import type { MemberTag, MemberTagForm, MemberTagMemberInput } from '../types/member-tag.schema';
import { memberTagSchema } from '../types/member-tag.schema';
import type {
  FreePreviewChange,
  Program,
  ProgramChanges,
  ProgramCheckLine,
  ProgramInput,
  ProgramPageAccess,
  ProgramPathInput,
  ProgramTargetAddress,
  ProgramTargetCourse,
  ProgramTargets,
  UserProgram,
} from '../types/program.schema';
import {
  programCheckLineSchema,
  programPageAccessSchema,
  programSchema,
  programTargetCourseSchema,
  programTargetsSchema,
  userProgramSchema,
} from '../types/program.schema';
import type { Cohort, CohortChanges, CohortCheck, CohortInput, CohortPerson, CohortPlace, UserCohort } from '../types/cohort.schema';
import { cohortCheckSchema, cohortPersonSchema, cohortPlaceSchema, cohortSchema, userCohortSchema } from '../types/cohort.schema';
import type { ApiMetadataResult, ApiRemovalResult, ApiReplaceResult, ApiResult, ApiTextResult } from './api-result';
import type { TextKey } from './text-key';
import {
  apiLastRequest,
  apiOwnRequest,
  apiMetadataRequest,
  apiPageRequest,
  apiPageRequestWith,
  apiPath,
  apiRemovalRequest,
  apiReplaceRequest,
  apiRequest,
  apiRequestWith,
  couldNot,
  apiTextRequest,
} from './api-result';
import type { EventReplayRequest, EventRequest, EventScope, EventUpdateRequest, ReplayAnswer } from './communities/event-request.schema';
import type { EventReplay, EventState, SpaceEvent } from '../types/event.schema';
import { eventReplaySchema, eventSchema } from '../types/event.schema';
import type { UserRecording } from '../types/user-recording.schema';
import { userRecordingSchema } from '../types/user-recording.schema';
import type { EventRoom, RoomPlace } from '../types/event-room.schema';
import { eventRoomSchema, roomAnswerSchema, roomPlaceSchema } from '../types/event-room.schema';
import type { EventAnswer, EventAnswerCounts, EventAnswerMember, EventAnswerValue } from '../types/event-answer.schema';
import { eventAnswerCountsSchema, eventAnswerMemberSchema, eventAnswerSchema } from '../types/event-answer.schema';
import type { Space, SpaceCreateInput, SpaceForm, SpaceGroup, SpaceGroupForm } from '../types/space.schema';
import { spaceGroupSchema, spaceSchema } from '../types/space.schema';
import type { LockScreenUpdateInput, SpaceLockScreen } from '../types/space-lock-screen.schema';
import { spaceLockScreenSchema } from '../types/space-lock-screen.schema';
import type { LessonQuestion, LessonQuestionsView } from '../types/lesson-question.schema';
import { lessonQuestionSchema } from '../types/lesson-question.schema';
import type { FreePreviewLink } from '../types/free-preview.schema';
import { freePreviewSchema } from '../types/free-preview.schema';
import type { Author, Paginated, Post, PostCreateInput, PostForm } from '../types/post.schema';
import { authorSchema, postSchema } from '../types/post.schema';
import type { Comment, CommentForm, CommentPage } from '../types/comment.schema';
import { commentSchema, unseenLineSchema } from '../types/comment.schema';
import type { SearchMetadata, SearchResult, SearchTextKind } from '../types/search.schema';
import { searchMetadataSchema, searchResultSchema } from '../types/search.schema';
import type { Conversation, NewConversationForm } from '../types/conversation.schema';
import { conversationSchema } from '../types/conversation.schema';
import type { CatchUp, Notification } from '../types/notification.schema';
import { catchUpSchema, notificationSchema } from '../types/notification.schema';
import type { NotificationEmailPause, NotificationEmailSettings, NotificationEmailSettingsChange } from '../types/email-settings.schema';
import { notificationEmailSettingsSchema } from '../types/email-settings.schema';
import type { EmailStatus } from '../types/email-status.schema';
import { emailStatusSchema } from '../types/email-status.schema';
import type { CommunitySpaceLevel, SpaceLevel, SpaceNotificationLevel, ThreadFollow } from '../types/notification-follow.schema';
import { communitySpaceLevelSchema, spaceLevelSchema, threadFollowSchema } from '../types/notification-follow.schema';
import type { PresenceMember } from '../types/presence.schema';
import { presenceMemberSchema } from '../types/presence.schema';
import type { Upload } from '../types/upload.schema';
import type {
  InvitationImport,
  InvitationImportOutcome,
  InvitationImportResendSet,
  InvitationImportRow,
  InvitationImportUpload,
} from '../types/invitation-import.schema';
import { invitationImportRowSchema, invitationImportSchema } from '../types/invitation-import.schema';
import { uploadSchema } from '../types/upload.schema';
import type { CommunityResource } from '../types/community-resource.schema';
import type { Community, CommunityJoinPolicy, ModeratorPermissions, NewCommunity, OwnershipOffer } from '../types/community.schema';
import { communitySchema, ownershipOfferSchema } from '../types/community.schema';
import type { ModerationCase, ModerationCaseDecisionInput, ModerationDecision, Report, ReportInput } from '../types/report.schema';
import { moderationCaseSchema, moderationDecisionSchema, reportSchema } from '../types/report.schema';
import { communityResourceSchema } from '../types/community-resource.schema';
import type { ChatMessage, ChatMessageForm, ChatThread } from '../types/chat-message.schema';
import { chatMessageSchema, chatThreadSchema } from '../types/chat-message.schema';
import type { Page, PageForm, SectionForm } from '../types/page.schema';
import type { CourseProgress } from '../types/page.schema';
import { courseProgressSchema, pageSchema } from '../types/page.schema';
import type { CourseMaterial } from '../types/course-material.schema';
import { courseMaterialSchema } from '../types/course-material.schema';
import type { LessonQuiz, QuizAnswer, QuizAttempt, QuizForm } from '../types/quiz.schema';
import { lessonQuizSchema, quizAttemptSchema } from '../types/quiz.schema';
import type { CommunityResourceChanges, NewCommunityResource } from '../types/new-community-resource.schema';
import type { ReactionSummary, WhoReacted } from '../types/reaction.schema';
import type {
  AssignableCommunityRole,
  CommunityInvitation,
  CommunityInvitationForm,
  CommunityJoin,
  CommunityJoinBlock,
  CommunityJoinResult,
  CommunityMember,
  MemberSort,
} from '../types/member.schema';
import {
  communityInvitationSchema,
  communityJoinBlockSchema,
  communityJoinMetadataSchema,
  communityMemberSchema,
  joinPausedMetadataSchema,
} from '../types/member.schema';
import { reactionEmojiSchema, reactionSummarySchema, whoReactedSchema } from '../types/reaction.schema';

const avatarResponseSchema = z.object({ avatar_url: z.string().nullable() });

/**
 * The item that comments are about: a post (#1175), a resource of a resources space (#1034) an event of an events space
 * (#1516), or a lesson of a course or a page of a pages space (#1440)
 */
export type CommentSubject =
  | { communityCuid: string; spaceCuid: string; postCuid: string }
  | { communityCuid: string; spaceCuid: string; resourceCuid: string }
  | { communityCuid: string; spaceCuid: string; eventCuid: string }
  | { communityCuid: string; spaceCuid: string; pageCuid: string };

/**
 * The item a reaction targets: a post, a comment of a post, a comment of a resource, a comment of an event, or a
 * comment of a lesson or a page (never the event #1516 or the lesson #1440 itself)
 */
export type ReactionTarget =
  | { communityCuid: string; spaceCuid: string; postCuid: string; commentCuid?: string | undefined }
  | { communityCuid: string; spaceCuid: string; resourceCuid: string; commentCuid: string }
  | { communityCuid: string; spaceCuid: string; eventCuid: string; commentCuid: string }
  | { communityCuid: string; spaceCuid: string; pageCuid: string; commentCuid: string }
  // A chat message (#1185)
  | { communityCuid: string; spaceCuid: string; messageCuid: string; commentCuid?: undefined }
  // A message of the chat of a live session (#1935)
  | { communityCuid: string; spaceCuid: string; eventCuid: string; messageCuid: string; commentCuid?: undefined }
  // A direct message (#1186)
  | { communityCuid: string; conversationCuid: string; messageCuid: string; commentCuid?: undefined };

const amongQuery = (cuids?: string[]): string => (cuids === undefined ? '' : `&people=${cuids.map(encodeURIComponent).join(',')}`);

const spaceGroupPath = (communityCuid: string, spaceGroupCuid: string, path = COMMUNITY_SPACE_GROUP_API_PATH) =>
  apiPath(path, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [SPACE_API_PARAM_SPACE_GROUP]: spaceGroupCuid });
const spacePath = (communityCuid: string, spaceCuid: string) =>
  apiPath(COMMUNITY_SPACE_API_PATH, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [SPACE_API_PARAM_SPACE]: spaceCuid });
const materialsPath = (communityCuid: string, spaceCuid: string, path = COMMUNITY_SPACE_MATERIALS_API_PATH, materialCuid = '') =>
  apiPath(path, {
    [SPACE_API_PARAM_COMMUNITY]: communityCuid,
    [SPACE_API_PARAM_SPACE]: spaceCuid,
    [SPACE_API_PARAM_MATERIAL]: materialCuid,
  });
const communityPath = (path: string, communityCuid: string) => apiPath(path, { [SPACE_API_PARAM_COMMUNITY]: communityCuid });
const memberPath = (communityCuid: string, memberCuid: string) =>
  apiPath(COMMUNITY_MEMBER_API_PATH, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [COMMUNITY_API_PARAM_MEMBER]: memberCuid });
const accessGroupPath = (communityCuid: string, groupCuid: string, path = COMMUNITY_ACCESS_GROUP_API_PATH, memberCuid = '') =>
  apiPath(path, {
    [SPACE_API_PARAM_COMMUNITY]: communityCuid,
    [COMMUNITY_API_PARAM_ACCESS_GROUP]: groupCuid,
    [COMMUNITY_API_PARAM_MEMBER]: memberCuid,
  });
const lessonCommentPath = (communityCuid: string, commentCuid: string) =>
  apiPath(COMMUNITY_LESSON_COMMENT_SETTLED_API_PATH, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, '{commentCuid}': commentCuid });
const moderationCasePath = (path: string, communityCuid: string, caseCuid: string) =>
  apiPath(path, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [COMMUNITY_API_PARAM_MODERATION_CASE]: caseCuid });
const invitationImportPath = (path: string, communityCuid: string, importCuid: string) =>
  apiPath(path, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [COMMUNITY_API_PARAM_INVITATION_IMPORT]: importCuid });
const memberTagPath = (communityCuid: string, tagCuid: string, path = COMMUNITY_MEMBER_TAG_API_PATH, memberCuid = '') =>
  apiPath(path, {
    [SPACE_API_PARAM_COMMUNITY]: communityCuid,
    [COMMUNITY_API_PARAM_MEMBER_TAG]: tagCuid,
    [COMMUNITY_API_PARAM_MEMBER]: memberCuid,
  });
const programPath = (communityCuid: string, programCuid: string, path = COMMUNITY_PROGRAM_API_PATH) =>
  apiPath(path, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [COMMUNITY_API_PARAM_PROGRAM]: programCuid });
const cohortPath = (communityCuid: string, programCuid: string, cohortCuid: string, path = COMMUNITY_PROGRAM_COHORT_API_PATH) =>
  apiPath(path, {
    [SPACE_API_PARAM_COMMUNITY]: communityCuid,
    [COMMUNITY_API_PARAM_PROGRAM]: programCuid,
    [COMMUNITY_API_PARAM_COHORT]: cohortCuid,
  });
const programStepMarkPath = (communityCuid: string, programCuid: string, stepCuid: string) =>
  apiPath(COMMUNITY_PROGRAM_STEP_MARK_API_PATH, {
    [SPACE_API_PARAM_COMMUNITY]: communityCuid,
    [COMMUNITY_API_PARAM_PROGRAM]: programCuid,
    [COMMUNITY_API_PARAM_PROGRAM_STEP]: stepCuid,
  });
const programStagePath = (path: string, communityCuid: string, programCuid: string, stageCuid: string) =>
  apiPath(path, {
    [SPACE_API_PARAM_COMMUNITY]: communityCuid,
    [COMMUNITY_API_PARAM_PROGRAM]: programCuid,
    [COMMUNITY_API_PARAM_PROGRAM_STAGE]: stageCuid,
  });
const inviteLinkPath = (communityCuid: string, linkCuid: string, path = COMMUNITY_INVITE_LINK_API_PATH) =>
  apiPath(path, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [COMMUNITY_API_PARAM_INVITE_LINK]: linkCuid });
const inviteLinkTokenPath = (token: string, path = INVITE_LINK_API_PATH) => apiPath(path, { [INVITE_LINK_API_PARAM_TOKEN]: token });
const postsPath = (communityCuid: string, spaceCuid: string, postCuid = '', path = COMMUNITY_SPACE_POSTS_API_PATH) =>
  apiPath(path, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [SPACE_API_PARAM_SPACE]: spaceCuid, [SPACE_API_PARAM_POST]: postCuid });

const eventsPath = (communityCuid: string, spaceCuid: string, eventCuid = '', path = COMMUNITY_SPACE_EVENTS_API_PATH) =>
  apiPath(path, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [SPACE_API_PARAM_SPACE]: spaceCuid, [SPACE_API_PARAM_EVENT]: eventCuid });

const FOLLOW_FAILURE = couldNot('save this choice');
const spaceLevelPath = (communityCuid: string, spaceCuid: string) =>
  apiPath(COMMUNITY_SPACE_NOTIFICATION_LEVEL_API_PATH, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [SPACE_API_PARAM_SPACE]: spaceCuid });

/**
 * A page of the notifications of one level: 1 is "Needs you" (with `older`), 2 is "Following"
 */
async function listNotifications(
  input: { limit?: number; offset?: number; older?: boolean },
  level: 1 | 2,
  signal?: AbortSignal,
): Promise<ApiResult<Paginated<Notification>>> {
  const query = new URLSearchParams({ limit: String(input.limit ?? NOTIFICATIONS_PER_PAGE), offset: String(input.offset ?? 0) });
  if (input.older) {
    query.set('older', 'true');
  }
  if (level === 2) {
    query.set('level', '2');
  }
  return apiPageRequest(
    `${NOTIFICATIONS_API_PATH}?${query.toString()}`,
    notificationSchema,
    couldNot(level === 2 ? 'load what you follow' : 'load your notifications'),
    signal,
  );
}

const ownAccountSettingsSchema = z.object({
  time_zone: z.string().nullable().optional(),
  notification_popups: z.boolean().optional(),
});
type OwnAccountSettings = z.infer<typeof ownAccountSettingsSchema>;

const pagesPath = (communityCuid: string, spaceCuid: string, pageCuid = '', path = COMMUNITY_SPACE_PAGES_API_PATH) =>
  apiPath(path, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [SPACE_API_PARAM_SPACE]: spaceCuid, [SPACE_API_PARAM_PAGE]: pageCuid });
const freePreviewPath = (path: string, communityCuid: string, pageCuid: string) =>
  apiPath(path, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [SPACE_API_PARAM_PAGE]: pageCuid });
const pageListSchema = z.array(pageSchema);
const hasMoreSchema = z.object({ has_more: z.boolean() });
/**
 * A page of the chat of the sessions of an event (#1935): older messages exist, and newer ones
 */
export interface SessionMessages {
  messages: ChatMessage[];
  hasMore: boolean;
  hasNewer: boolean;
}
const sessionPageSchema = z.object({ has_more: z.boolean(), has_newer: z.boolean() });
const messagesPath = (communityCuid: string, spaceCuid: string, messageCuid = '', path = COMMUNITY_SPACE_MESSAGES_API_PATH) =>
  apiPath(path, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [SPACE_API_PARAM_SPACE]: spaceCuid, [SPACE_API_PARAM_MESSAGE]: messageCuid });
/**
 * The event whose live sessions have a chat (#1935)
 */
export interface EventIds {
  communityCuid: string;
  spaceCuid: string;
  eventCuid: string;
}
const sessionMessagesPath = (ids: EventIds, messageCuid = '', path = COMMUNITY_SPACE_EVENT_MESSAGES_API_PATH) =>
  apiPath(path, {
    [SPACE_API_PARAM_COMMUNITY]: ids.communityCuid,
    [SPACE_API_PARAM_SPACE]: ids.spaceCuid,
    [SPACE_API_PARAM_EVENT]: ids.eventCuid,
    [SPACE_API_PARAM_MESSAGE]: messageCuid,
  });
const conversationPath = (communityCuid: string, conversationCuid: string, path = COMMUNITY_CONVERSATION_API_PATH, messageCuid = '') =>
  apiPath(path, {
    [SPACE_API_PARAM_COMMUNITY]: communityCuid,
    [CONVERSATION_API_PARAM_CONVERSATION]: conversationCuid,
    [SPACE_API_PARAM_MESSAGE]: messageCuid,
  });
const reactionsPath = (target: ReactionTarget) =>
  'conversationCuid' in target
    ? conversationPath(target.communityCuid, target.conversationCuid, COMMUNITY_CONVERSATION_MESSAGE_REACTIONS_API_PATH, target.messageCuid)
    : 'messageCuid' in target
      ? 'eventCuid' in target
        ? sessionMessagesPath(target, target.messageCuid, COMMUNITY_SPACE_EVENT_MESSAGE_REACTIONS_API_PATH)
        : messagesPath(target.communityCuid, target.spaceCuid, target.messageCuid, COMMUNITY_SPACE_MESSAGE_REACTIONS_API_PATH)
      : target.commentCuid
        ? `${commentsPath(target, target.commentCuid)}/reactions`
        : `${postsPath(target.communityCuid, target.spaceCuid, 'postCuid' in target ? target.postCuid : '', COMMUNITY_SPACE_POST_API_PATH)}/reactions`;
const commentsPath = (subject: CommentSubject, commentCuid?: string): string => {
  const params = {
    [SPACE_API_PARAM_COMMUNITY]: subject.communityCuid,
    [SPACE_API_PARAM_SPACE]: subject.spaceCuid,
    [SPACE_API_PARAM_COMMENT]: commentCuid ?? '',
  };
  if ('pageCuid' in subject) {
    const path = commentCuid ? COMMUNITY_SPACE_PAGE_COMMENT_API_PATH : COMMUNITY_SPACE_PAGE_COMMENTS_API_PATH;
    return apiPath(path, { ...params, [SPACE_API_PARAM_PAGE]: subject.pageCuid });
  }
  if ('eventCuid' in subject) {
    const path = commentCuid ? COMMUNITY_SPACE_EVENT_COMMENT_API_PATH : COMMUNITY_SPACE_EVENT_COMMENTS_API_PATH;
    return apiPath(path, { ...params, [SPACE_API_PARAM_EVENT]: subject.eventCuid });
  }
  if ('resourceCuid' in subject) {
    const path = commentCuid ? COMMUNITY_SPACE_RESOURCE_COMMENT_API_PATH : COMMUNITY_SPACE_RESOURCE_COMMENTS_API_PATH;
    return apiPath(path, { ...params, [SPACE_API_PARAM_RESOURCE]: subject.resourceCuid });
  }
  const path = commentCuid ? COMMUNITY_SPACE_POST_COMMENT_API_PATH : COMMUNITY_SPACE_POST_COMMENTS_API_PATH;
  return apiPath(path, { ...params, [SPACE_API_PARAM_POST]: subject.postCuid });
};
const resourcesPath = (communityCuid: string, spaceCuid: string) =>
  apiPath(COMMUNITY_SPACE_RESOURCES_API_PATH, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [SPACE_API_PARAM_SPACE]: spaceCuid });
const htmlSchema = z.object({ html: z.string() });
const nameAvailabilitySchema = z.object({ available: z.boolean() });
const usernameAvailabilitySchema = z.object({ isUsernameAvailable: z.boolean() });

const commentPage = async (subject: CommentSubject, query: Record<string, string>): Promise<ApiResult<CommentPage>> => {
  const result = await apiPageRequestWith(
    `${commentsPath(subject)}?${new URLSearchParams(query).toString()}`,
    commentSchema,
    z.object({ unseenNotifications: z.array(unseenLineSchema) }),
    couldNot('load the comments'),
  );
  if (!result.ok) {
    return result;
  }
  const { items, pagination, metadata } = result.data;
  return { ok: true, message: result.message, data: { items, pagination, unseenNotifications: metadata.unseenNotifications } };
};

const SEARCH_API_PATHS: Record<SearchTextKind, string> = {
  posts: COMMUNITY_SEARCH_POSTS_API_PATH,
  comments: COMMUNITY_SEARCH_COMMENTS_API_PATH,
  pages: COMMUNITY_SEARCH_PAGES_API_PATH,
};

/**
 * The body of a delete: none when it has no field, as the short question of one's own content sends
 */
const bodyOrNone = <T extends object>(body: T): T | undefined => (Object.keys(body).length === 0 ? undefined : body);

const changeNextReplay =
  (method: 'post' | 'patch', what: string, more: object = {}) =>
  (community: string, space: string, event: string, version: string) => {
    const path = eventsPath(community, space, event, COMMUNITY_SPACE_EVENT_REPLAY_NEXT_API_PATH);
    return apiReplaceRequest(method, path, eventReplaySchema, couldNot(what), { ...more, expected_version: version });
  };

export const knowiiApiClient = {
  newsletter: {
    /**
     * Subscribe to the newsletter (#938). The input keeps the name of the waitlist, removed in #1574.
     */
    subscribe: (input: JoinWaitlistRequest): Promise<ApiResult<undefined>> =>
      apiRequest('post', NEWSLETTER_API_PATH, null, couldNot('add you to the newsletter'), input),
  },
  communities: {
    /**
     * Whether a shared community can take this name (#1136, ADR 0033). Pass `community` (a cuid) to check a new name
     * for a community that you own: its own name stays available to it.
     */
    isNameAvailable: (input: { name: string; community?: string }, signal?: AbortSignal): Promise<ApiResult<{ available: boolean }>> =>
      apiRequest('post', COMMUNITY_API_IS_NAME_AVAILABLE_PATH, nameAvailabilitySchema, couldNot('check the name'), input, signal),
    /**
     * A community with its moderator rights and its number of members (#1135). Members only.
     */
    get: (communityCuid: string): Promise<ApiResult<Community>> =>
      apiRequest('get', communityPath(COMMUNITY_API_PATH, communityCuid), communitySchema, couldNot('load the community')),
    /**
     * Change the name, the description or the visibility of a community (owner only, #1129). The slug stays the same.
     */
    update: (communityCuid: string, input: Partial<NewCommunity> & { direct_messages_enabled?: boolean }): Promise<ApiResult<Community>> =>
      apiRequest('patch', communityPath(COMMUNITY_API_PATH, communityCuid), communitySchema, couldNot('save the community'), input),
    /**
     * The owner asks a member to become the owner, with their own password, and the code of their authenticator app or a recovery code when
     * two-factor authentication is on (#1339, #1910). `accept_member_role`: they read that they can become a member, when the team has no
     * free place. Nothing changes before the yes. Returns the question.
     */
    askNewOwner: (
      communityCuid: string,
      { code, ...input }: { member: string; password: string; code?: string; accept_member_role?: boolean },
    ): Promise<ApiResult<OwnershipOffer>> =>
      apiRequest(
        'post',
        communityPath(COMMUNITY_OWNERSHIP_OFFER_API_PATH, communityCuid),
        ownershipOfferSchema,
        couldNot('ask this person'),
        {
          ...input,
          ...(code !== undefined && code !== '' ? { code } : {}),
        },
      ),
    /**
     * The person who is asked says yes to the question that they read: they own the community now. Returns the community.
     */
    becomeOwner: (communityCuid: string, offer: string): Promise<ApiResult<Community>> =>
      apiRequest(
        'post',
        communityPath(COMMUNITY_OWNERSHIP_OFFER_ACCEPTANCE_API_PATH, communityCuid),
        communitySchema,
        couldNot('make you the owner'),
        { offer },
      ),
    /**
     * The owner takes the question back, or the person who is asked says no. A question that is over gives a 409.
     */
    endOwnershipOffer: (communityCuid: string, offer: string): Promise<ApiResult<void>> =>
      apiRequest('delete', communityPath(COMMUNITY_OWNERSHIP_OFFER_API_PATH, communityCuid), null, couldNot('end this question'), {
        offer,
      }),
    /**
     * Change who can join the community (owner and admins, #1486): by invitation or open. Returns the community.
     */
    updateJoinPolicy: (communityCuid: string, joinPolicy: CommunityJoinPolicy): Promise<ApiResult<Community>> =>
      apiRequest('patch', communityPath(COMMUNITY_JOIN_POLICY_API_PATH, communityCuid), communitySchema, couldNot('save this choice'), {
        join_policy: joinPolicy,
      }),
    /**
     * Nobody new can join by themselves for JOIN_PAUSE_DAYS days, from now, or people can join again (owner and admins, #1910). Returns the
     * community, with the end in `joins_paused_until` during a pause.
     */
    pauseJoins: (communityCuid: string): Promise<ApiResult<Community>> =>
      apiRequest('put', communityPath(COMMUNITY_JOIN_PAUSE_API_PATH, communityCuid), communitySchema, couldNot('start the pause')),
    endJoinPause: (communityCuid: string): Promise<ApiResult<Community>> =>
      apiRequest('delete', communityPath(COMMUNITY_JOIN_PAUSE_API_PATH, communityCuid), communitySchema, couldNot('end the pause')),
    /**
     * The setting "New members" (owner and admins, #1398, ADR 0083): the access groups that every new member gets and the
     * landing space
     */
    onboarding: {
      get: (communityCuid: string): Promise<ApiResult<Onboarding>> =>
        apiRequest('get', communityPath(COMMUNITY_ONBOARDING_API_PATH, communityCuid), onboardingSchema, couldNot('load this setting')),
      /**
       * Replace both fields. The refusal of a group keeps its place in the list (`access_groups.2`). With `expected`, a
       * setting that another person changed meanwhile is refused (409), and `current` holds it
       */
      update: (communityCuid: string, input: OnboardingInput): Promise<ApiReplaceResult<Onboarding>> =>
        apiReplaceRequest(
          'put',
          communityPath(COMMUNITY_ONBOARDING_API_PATH, communityCuid),
          onboardingSchema,
          couldNot('save this setting'),
          input,
        ),
    },
    /**
     * The access groups of the current member, and why they have each one (#1452)
     */
    ownAccess: (communityCuid: string): Promise<ApiResult<OwnAccess[]>> =>
      apiRequest(
        'get',
        communityPath(COMMUNITY_MEMBERSHIP_ACCESS_API_PATH, communityCuid),
        z.array(ownAccessSchema),
        couldNot('load your access groups'),
      ),
    /**
     * How much the files of the community take, and the largest ones (owner and admins, #1909)
     */
    storage: (communityCuid: string): Promise<ApiResult<CommunityStorage>> =>
      apiRequest('get', communityPath(COMMUNITY_STORAGE_API_PATH, communityCuid), communityStorageSchema, couldNot('load the storage')),
    /**
     * The plan of a shared community, and how much it uses (#1910), for its owner and its admins. 404 for everybody else
     */
    plan: (communityCuid: string): Promise<ApiResult<CommunityPlan>> =>
      apiRequest(
        'get',
        communityPath(COMMUNITY_PLAN_API_PATH, communityCuid),
        communityPlanSchema,
        'We could not load the plan. Try again.',
      ),
    /**
     * The "Getting started" card of the current member in the community (#1398, ADR 0083). A read writes nothing
     */
    gettingStarted: {
      get: (communityCuid: string): Promise<ApiResult<GettingStarted>> =>
        apiRequest(
          'get',
          communityPath(COMMUNITY_GETTING_STARTED_API_PATH, communityCuid),
          gettingStartedSchema,
          couldNot('load the first steps'),
        ),
      /**
       * Hide the card, show it again or finish it. A finished card takes no other state (422), and `done` needs an open card
       * whose steps are all done (409)
       */
      update: (communityCuid: string, state: GettingStartedState): Promise<ApiResult<GettingStarted>> =>
        apiRequest(
          'patch',
          communityPath(COMMUNITY_GETTING_STARTED_API_PATH, communityCuid),
          gettingStartedSchema,
          couldNot('save your choice'),
          { state },
        ),
    },
    /**
     * Let search engines index the public spaces of the community, or not (owner and admins, #1487). Returns the community.
     */
    updateIndexing: (communityCuid: string, indexingEnabled: boolean): Promise<ApiResult<Community>> =>
      apiRequest(
        'patch',
        communityPath(COMMUNITY_INDEXING_API_PATH, communityCuid),
        communitySchema,
        couldNot('save the indexing setting'),
        {
          indexing_enabled: indexingEnabled,
        },
      ),
    /**
     * Switch some rights of the moderators (owner and admins, #1240). Returns the community.
     */
    updateModeratorPermissions: (communityCuid: string, input: Partial<ModeratorPermissions>): Promise<ApiResult<Community>> =>
      apiRequest(
        'patch',
        communityPath(COMMUNITY_MODERATOR_PERMISSIONS_API_PATH, communityCuid),
        communitySchema,
        couldNot('save the moderator rights'),
        input,
      ),
    create: (input: CreateCommunityRequest): Promise<ApiResult<Community>> =>
      apiRequest('post', COMMUNITY_API_BASE_PATH, communitySchema, couldNot('create the community'), input),
    // The request names the community that it deletes: the server compares the name
    delete: (input: DeleteCommunityRequest): Promise<ApiResult<undefined>> =>
      apiRequest(
        'delete',
        COMMUNITY_API_PATH.replace(COMMUNITY_API_PATH_PARAM_COMMUNITY, input.community.cuid),
        null,
        couldNot('delete the community'),
        { name: input.name },
      ),
    spaceGroups: {
      list: (communityCuid: string): Promise<ApiResult<SpaceGroup[]>> =>
        apiRequest(
          'get',
          communityPath(COMMUNITY_SPACE_GROUPS_API_PATH, communityCuid),
          z.array(spaceGroupSchema),
          couldNot('load the spaces'),
        ),
      create: (communityCuid: string, input: SpaceGroupForm): Promise<ApiResult<SpaceGroup>> =>
        apiRequest(
          'post',
          communityPath(COMMUNITY_SPACE_GROUPS_API_PATH, communityCuid),
          spaceGroupSchema,
          couldNot('create the space group'),
          input,
        ),
      update: (communityCuid: string, spaceGroupCuid: string, input: SpaceGroupForm): Promise<ApiResult<SpaceGroup>> =>
        apiRequest('patch', spaceGroupPath(communityCuid, spaceGroupCuid), spaceGroupSchema, couldNot('rename the space group'), input),
      delete: (communityCuid: string, spaceGroupCuid: string): Promise<ApiResult<undefined>> =>
        apiRequest('delete', spaceGroupPath(communityCuid, spaceGroupCuid), null, couldNot('delete the space group')),
      reorder: (communityCuid: string, spaceGroupCuids: string[]): Promise<ApiResult<SpaceGroup[]>> =>
        apiRequest(
          'post',
          communityPath(COMMUNITY_SPACE_GROUPS_REORDER_API_PATH, communityCuid),
          z.array(spaceGroupSchema),
          couldNot('reorder the space groups'),
          { space_group_cuids: spaceGroupCuids },
        ),
    },
    /**
     * The members of the community who are online now and show it (#1187, ADR 0027)
     */
    onlineMembers: (communityCuid: string): Promise<ApiResult<PresenceMember[]>> =>
      apiRequest(
        'get',
        communityPath(COMMUNITY_ONLINE_MEMBERS_API_PATH, communityCuid),
        z.array(presenceMemberSchema),
        couldNot('load the online members'),
      ),
    spaces: {
      /**
       * The members who are in the chat space now and show it (#1187, ADR 0027)
       */
      onlineMembers: (communityCuid: string, spaceCuid: string): Promise<ApiResult<PresenceMember[]>> =>
        apiRequest(
          'get',
          apiPath(COMMUNITY_SPACE_ONLINE_MEMBERS_API_PATH, {
            [SPACE_API_PARAM_COMMUNITY]: communityCuid,
            [SPACE_API_PARAM_SPACE]: spaceCuid,
          }),
          z.array(presenceMemberSchema),
          couldNot('load the online members'),
        ),
      create: (communityCuid: string, input: SpaceCreateInput): Promise<ApiResult<Space>> =>
        apiRequest('post', communityPath(COMMUNITY_SPACES_API_PATH, communityCuid), spaceSchema, couldNot('create the space'), input),
      update: (
        communityCuid: string,
        spaceCuid: string,
        input: Partial<Omit<SpaceForm, 'type' | 'default_notification_level'>> & { default_notification_level?: 'all' | 'mine' | null },
      ): Promise<ApiResult<Space>> =>
        apiRequest('patch', spacePath(communityCuid, spaceCuid), spaceSchema, couldNot('save the space'), input),
      delete: (communityCuid: string, spaceCuid: string): Promise<ApiResult<undefined>> =>
        apiRequest('delete', spacePath(communityCuid, spaceCuid), null, couldNot('delete the space')),
      reorder: (communityCuid: string, spaceGroupCuid: string, spaceCuids: string[]): Promise<ApiResult<Space[]>> =>
        apiRequest(
          'post',
          spaceGroupPath(communityCuid, spaceGroupCuid, COMMUNITY_SPACE_GROUP_SPACES_REORDER_API_PATH),
          z.array(spaceSchema),
          couldNot('reorder the spaces'),
          { space_cuids: spaceCuids },
        ),
      /**
       * The lock screen of a space and its switch "show locked" (#1421, ADR 0082)
       */
      lockScreen: {
        /**
         * Replace the whole lock screen and the switch in one write. Answers the lock screen as its writers read it; the
         * errors of a field keep its key (`ways_in.2.url`)
         */
        update: (communityCuid: string, spaceCuid: string, input: LockScreenUpdateInput): Promise<ApiResult<SpaceLockScreen>> =>
          apiRequest(
            'put',
            apiPath(COMMUNITY_SPACE_LOCK_SCREEN_API_PATH, {
              [SPACE_API_PARAM_COMMUNITY]: communityCuid,
              [SPACE_API_PARAM_SPACE]: spaceCuid,
            }),
            spaceLockScreenSchema,
            couldNot('save the lock screen'),
            input,
          ),
      },
    },
    posts: {
      /**
       * A page of posts, with the pagination metadata of the guide (ADR 0011)
       */
      /**
       * One post, with the reactions of the current member (#1180: live updates load the changed post)
       */
      get: (communityCuid: string, spaceCuid: string, postCuid: string): Promise<ApiResult<Post>> =>
        apiRequest(
          'get',
          postsPath(communityCuid, spaceCuid, postCuid, COMMUNITY_SPACE_POST_API_PATH),
          postSchema,
          couldNot('load the post'),
        ),
      list: (communityCuid: string, spaceCuid: string, limit: number, offset: number): Promise<ApiResult<Paginated<Post>>> =>
        apiPageRequest(`${postsPath(communityCuid, spaceCuid)}?limit=${limit}&offset=${offset}`, postSchema, couldNot('load the posts')),
      create: (communityCuid: string, spaceCuid: string, input: PostCreateInput, key: TextKey): Promise<ApiTextResult<Post>> =>
        apiTextRequest(postsPath(communityCuid, spaceCuid), postSchema, couldNot('publish the post'), input, key),
      update: (communityCuid: string, spaceCuid: string, postCuid: string, input: Partial<PostForm>): Promise<ApiResult<Post>> =>
        apiRequest(
          'patch',
          postsPath(communityCuid, spaceCuid, postCuid, COMMUNITY_SPACE_POST_API_PATH),
          postSchema,
          couldNot('save the post'),
          input,
        ),
      /**
       * Delete a post (#1565): a post with comments of other people stays as a marker (load it again to show it).
       * `delete_comments` (moderators only) deletes the post and its whole discussion. `ground` and `note` go with the post of
       * another person (#1394).
       */
      delete: (
        communityCuid: string,
        spaceCuid: string,
        postCuid: string,
        options: { delete_comments?: boolean } & Partial<ContentRemovalInput> = {},
      ): Promise<ApiResult<undefined>> =>
        apiRequest(
          'delete',
          postsPath(communityCuid, spaceCuid, postCuid, COMMUNITY_SPACE_POST_API_PATH),
          null,
          couldNot('delete the post'),
          bodyOrNone(options),
        ),
      pin: (communityCuid: string, spaceCuid: string, postCuid: string, pinned: boolean): Promise<ApiResult<Post>> =>
        apiRequest(
          'post',
          postsPath(communityCuid, spaceCuid, postCuid, COMMUNITY_SPACE_POST_PIN_API_PATH),
          postSchema,
          pinned ? couldNot('pin the post') : couldNot('unpin the post'),
          { pinned },
        ),
    },
    /**
     * The events of events spaces (#1513, #1514, ADR 0053). The start and the end of a request carry the offset of the
     * zone ("2026-11-18T17:00:00+01:00"); the server answers a wrong time with a field error (400) and a refused rule
     * with its message (422).
     */
    events: {
      /**
       * A page of the events of a space. `upcoming`: the drafts that the reader may see first, then the next start
       * first. `past`: the newest start first. No description in a list.
       */
      list: (
        communityCuid: string,
        spaceCuid: string,
        scope: EventScope,
        limit: number = EVENTS_PER_PAGE,
        offset = 0,
      ): Promise<ApiResult<Paginated<SpaceEvent>>> =>
        apiPageRequest(
          `${eventsPath(communityCuid, spaceCuid)}?${new URLSearchParams({ scope, limit: String(limit), offset: String(offset) }).toString()}`,
          eventSchema,
          couldNot('load the events'),
        ),
      /**
       * The upcoming events of every events space of the community that the reader can read, the next start first,
       * never a draft
       */
      listUpcoming: (communityCuid: string, limit: number = EVENTS_PER_PAGE, offset = 0): Promise<ApiResult<Paginated<SpaceEvent>>> =>
        apiPageRequest(
          `${communityPath(COMMUNITY_EVENTS_API_PATH, communityCuid)}?${new URLSearchParams({ limit: String(limit), offset: String(offset) }).toString()}`,
          eventSchema,
          couldNot('load the events'),
        ),
      /**
       * One event, with its description. A 403 means a space that the member may not read, a 404 an event that is gone
       * or that this reader may not see (a draft): both mean "not for this reader"
       */
      get: (communityCuid: string, spaceCuid: string, eventCuid: string): Promise<ApiResult<SpaceEvent>> =>
        apiRequest(
          'get',
          eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_API_PATH),
          eventSchema,
          couldNot('load the event'),
        ),
      /**
       * Create an event: a draft, or published with `state`
       */
      create: (communityCuid: string, spaceCuid: string, input: EventRequest): Promise<ApiMetadataResult<SpaceEvent>> =>
        apiMetadataRequest('post', eventsPath(communityCuid, spaceCuid), eventSchema, couldNot('save the event'), input),
      /**
       * Change the fields of an event. The state has its own call
       */
      update: (
        communityCuid: string,
        spaceCuid: string,
        eventCuid: string,
        input: EventUpdateRequest,
      ): Promise<ApiMetadataResult<SpaceEvent>> =>
        apiMetadataRequest(
          'patch',
          eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_API_PATH),
          eventSchema,
          couldNot('save the event'),
          input,
        ),
      /**
       * Publish, cancel, publish again or go back to draft. `notifyNow` (with `published`) tells the members now, for
       * the people who can moderate the space
       */
      setState: (
        communityCuid: string,
        spaceCuid: string,
        eventCuid: string,
        state: EventState,
        notifyNow = false,
      ): Promise<ApiMetadataResult<SpaceEvent>> =>
        apiMetadataRequest(
          'put',
          eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_STATE_API_PATH),
          eventSchema,
          couldNot('change the event'),
          notifyNow ? { state, notify_now: true } : { state },
        ),
      /**
       * A draft copy, 7 days later at the same hour of the zone of the event
       */
      duplicate: (communityCuid: string, spaceCuid: string, eventCuid: string): Promise<ApiResult<SpaceEvent>> =>
        apiRequest(
          'post',
          eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_DUPLICATE_API_PATH),
          eventSchema,
          couldNot('duplicate the event'),
        ),
      delete: (
        communityCuid: string,
        spaceCuid: string,
        eventCuid: string,
        reason: Partial<ContentRemovalInput> = {},
      ): Promise<ApiResult<undefined>> =>
        apiRequest(
          'delete',
          eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_API_PATH),
          null,
          couldNot('delete the event'),
          bodyOrNone(reason),
        ),
      /**
       * The answer of the reader to an event (#1515): Yes, Replay only or No. Only a member of the community has one
       * (403 for another person). A cancelled event, an event that ended and a draft refuse a change with their words
       * (422), and a new Yes on a full event answers 422, "This event is full."
       */
      answer: {
        /**
         * `answer` is null when the member did not answer
         */
        get: (communityCuid: string, spaceCuid: string, eventCuid: string): Promise<ApiResult<EventAnswer>> =>
          apiRequest(
            'get',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ANSWER_API_PATH),
            eventAnswerSchema,
            couldNot('load your answer'),
          ),
        /**
         * Replaces the answer of the reader. The result holds no place count and no meeting address: get the event again
         */
        set: (communityCuid: string, spaceCuid: string, eventCuid: string, answer: EventAnswerValue): Promise<ApiResult<EventAnswer>> =>
          apiRequest(
            'put',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ANSWER_API_PATH),
            eventAnswerSchema,
            couldNot('save your answer'),
            { answer },
          ),
        /**
         * Removes the answer of the reader (204, also when there was none)
         */
        clear: (communityCuid: string, spaceCuid: string, eventCuid: string): Promise<ApiResult<undefined>> =>
          apiRequest(
            'delete',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ANSWER_API_PATH),
            null,
            couldNot('save your answer'),
          ),
      },
      /**
       * The replay of an event (#1936, ADR 0096). A member reads what is published. The host, the owner and the admins change
       * it, once the event is over (400 with the words of the field before)
       */
      replay: {
        get: (communityCuid: string, spaceCuid: string, eventCuid: string): Promise<ApiResult<EventReplay>> =>
          apiRequest(
            'get',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_REPLAY_API_PATH),
            eventReplaySchema,
            couldNot('load the replay'),
          ),
        /**
         * A new link is published, unless `published` is false. A change of a link keeps it as it is. When the replay is not the one
         * of `expected_version` any more, nothing is saved (409), and `current` holds the replay of now
         */
        save: (
          communityCuid: string,
          spaceCuid: string,
          eventCuid: string,
          input: EventReplayRequest,
        ): Promise<ApiReplaceResult<EventReplay>> =>
          apiReplaceRequest(
            'patch',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_REPLAY_API_PATH),
            eventReplaySchema,
            couldNot('save the replay'),
            input,
          ),
        /**
         * Removes the replay that the person saw, or takes "there is no replay" back (204). `expectedVersion` as in `save`
         */
        remove: (
          communityCuid: string,
          spaceCuid: string,
          eventCuid: string,
          expectedVersion: string,
        ): Promise<ApiRemovalResult<EventReplay>> =>
          apiRemovalRequest(
            `${eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_REPLAY_API_PATH)}?expected_version=${encodeURIComponent(expectedVersion)}`,
            eventReplaySchema,
            couldNot('remove the replay'),
          ),
        /** A newer replay (#1941). Published, it takes the place of the one of now. Each call names `team.next.version` */
        makeNext: changeNextReplay('post', 'make the new replay'),
        publishNext: changeNextReplay('patch', 'publish the new replay', { published: true }),
        removeNext: (community: string, space: string, event: string, expectedVersion: string) =>
          apiRemovalRequest(
            `${eventsPath(community, space, event, COMMUNITY_SPACE_EVENT_REPLAY_NEXT_API_PATH)}?expected_version=${encodeURIComponent(expectedVersion)}`,
            eventReplaySchema,
            couldNot('delete the new replay'),
          ),
        /**
         * Takes a person who asked for it out of the replay (#1941), and gives the replay of now. Nothing puts them back
         */
        takeOut: (communityCuid: string, spaceCuid: string, eventCuid: string, userCuid: string): Promise<ApiResult<EventReplay>> =>
          apiRequest(
            'delete',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_REPLAY_PERSON_API_PATH).replace('{userCuid}', userCuid),
            eventReplaySchema,
            couldNot('take the person out'),
          ),
        /**
         * Answers a person who did not agree to be in the replay (#1941). 409: it has an answer already, and `current` holds the replay of now
         */
        answer: (community: string, space: string, event: string, request: string, input: ReplayAnswer) =>
          apiReplaceRequest(
            'patch',
            eventsPath(community, space, event, COMMUNITY_SPACE_EVENT_REPLAY_REQUEST_API_PATH).replace('{replayRequest}', request),
            eventReplaySchema,
            couldNot('send the answer'),
            input,
          ),
      },
      /**
       * The chat of the live sessions of an event (#1935, ADR 0103). The answers are the ones of a chat space, without what a person
       * follows
       */
      chat: {
        // Without a cursor: the newest page. `start`: "first", or the message that begins the page
        list: async (
          ids: EventIds,
          cursor: { before?: string; after?: string; start?: string } = {},
        ): Promise<ApiResult<SessionMessages>> => {
          const query = new URLSearchParams(cursor).toString();
          const url = `${sessionMessagesPath(ids)}${query === '' ? '' : `?${query}`}`;
          const result = await apiRequestWith('get', url, z.array(chatMessageSchema), sessionPageSchema, couldNot('load the messages'));
          if (!result.ok) {
            return result;
          }
          const { data, metadata } = result.data;
          return { ok: true, message: result.message, data: { messages: data, hasMore: metadata.has_more, hasNewer: metadata.has_newer } };
        },
        get: (ids: EventIds, messageCuid: string): Promise<ApiResult<ChatMessage>> =>
          apiRequest(
            'get',
            sessionMessagesPath(ids, messageCuid, COMMUNITY_SPACE_EVENT_MESSAGE_API_PATH),
            chatMessageSchema,
            couldNot('load the message'),
          ),
        thread: (ids: EventIds, messageCuid: string): Promise<ApiResult<ChatThread>> =>
          apiRequest(
            'get',
            sessionMessagesPath(ids, messageCuid, COMMUNITY_SPACE_EVENT_MESSAGE_THREAD_API_PATH),
            chatThreadSchema,
            couldNot('load the thread'),
          ),
        create: (ids: EventIds, input: ChatMessageForm & { parent_cuid?: string }, key: TextKey): Promise<ApiTextResult<ChatMessage>> =>
          apiTextRequest(sessionMessagesPath(ids), chatMessageSchema, couldNot('send the message'), input, key),
        update: (ids: EventIds, messageCuid: string, input: ChatMessageForm): Promise<ApiResult<ChatMessage>> =>
          apiRequest(
            'patch',
            sessionMessagesPath(ids, messageCuid, COMMUNITY_SPACE_EVENT_MESSAGE_API_PATH),
            chatMessageSchema,
            couldNot('save the message'),
            input,
          ),
        delete: (ids: EventIds, messageCuid: string, reason: Partial<ContentRemovalInput> = {}): Promise<ApiResult<undefined>> =>
          apiRequest(
            'delete',
            sessionMessagesPath(ids, messageCuid, COMMUNITY_SPACE_EVENT_MESSAGE_API_PATH),
            null,
            couldNot('delete the message'),
            bodyOrNone(reason),
          ),
      },
      /**
       * The live room of an event (#1931, ADR 0092 and 0093). 404 for a person who may neither join it nor run it, or who was
       * removed from the open session, and 503 when the rooms do not answer
       */
      room: {
        /**
         * Whether the room is open, and who is there now. `recording.your_answer` is about `place` (the `id` of a place of the reader)
         */
        get: (communityCuid: string, spaceCuid: string, eventCuid: string, place?: string): Promise<ApiResult<EventRoom>> =>
          apiRequest(
            'get',
            `${eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_API_PATH)}${place === undefined ? '' : `?place=${encodeURIComponent(place)}`}`,
            eventRoomSchema,
            couldNot('load the room'),
          ),
        /**
         * Opens the room (201), or answers with the open one (200). 422 outside of the time of the event
         */
        open: (communityCuid: string, spaceCuid: string, eventCuid: string): Promise<ApiResult<EventRoom>> =>
          apiRequest(
            'post',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_SESSIONS_API_PATH),
            eventRoomSchema,
            couldNot('open the room'),
          ),
        /**
         * Ends the room for everyone (204, also when it is not open)
         */
        end: (communityCuid: string, spaceCuid: string, eventCuid: string): Promise<ApiResult<undefined>> =>
          apiRequest(
            'post',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_END_API_PATH),
            null,
            couldNot('end the room'),
          ),
        /**
         * A place for the reader. 422 while the room is not open or is full, 409 when something changed at the same moment. `device` is a
         * word that this page made for itself. `again`: it comes back by itself after a lost connection, and gets a 409 with
         * `metadata.elsewhere` when the reader went on with another device. `recorded` is their answer about the recording. Without one, a
         * session that is recorded gives a 409 with `metadata.notice_version`. `group`: the `id` of the small group to go to, and null to go
         * back to the session (#2048). 409 when it is closed. The person stays where they are until the new place is used. With `again` and
         * without `group`, our server says in `group` where the person was
         */
        join: (
          communityCuid: string,
          spaceCuid: string,
          eventCuid: string,
          from: { device: string; again?: true; group?: string | null; recorded?: boolean; notice_version?: string },
        ): Promise<ApiMetadataResult<RoomPlace>> =>
          apiMetadataRequest(
            'post',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_PLACE_API_PATH),
            roomPlaceSchema,
            couldNot('join the room'),
            from,
          ),
        /**
         * Records the open room (201), or answers with the recording that runs (200), for the people who run it. 503: it did not start
         */
        startRecording: (communityCuid: string, spaceCuid: string, eventCuid: string): Promise<ApiResult<EventRoom>> =>
          apiRequest(
            'post',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_RECORDING_API_PATH),
            eventRoomSchema,
            couldNot('start the recording'),
          ),
        stopRecording: (communityCuid: string, spaceCuid: string, eventCuid: string): Promise<ApiResult<EventRoom>> =>
          apiRequest(
            'delete',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_RECORDING_API_PATH),
            eventRoomSchema,
            couldNot('stop the recording'),
          ),
        /**
         * "Not this time", for the people who run the open room: the session is not recorded, although the event plans a replay
         */
        skipRecording: (communityCuid: string, spaceCuid: string, eventCuid: string): Promise<ApiResult<EventRoom>> =>
          apiRequest(
            'post',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_RECORDING_SKIP_API_PATH),
            eventRoomSchema,
            couldNot('say that this session is not recorded'),
          ),
        /**
         * What the reader says about being recorded, from the place `place`. `number` counts the answers of this place. A no works only when
         * the answer is `ok`: until then the recorder can still store them. `screen`: the shared screen that may be stored.
         * `again`: the page repeats a yes by itself, and gets a 409 with `metadata.notice_version` when it does not count any more
         */
        answer: (
          communityCuid: string,
          spaceCuid: string,
          eventCuid: string,
          answer: {
            place: string;
            number: number;
            recorded: boolean;
            notice_version?: string;
            again?: true;
            screen?: { recording: string; track: string; sound: string | null };
          },
        ): Promise<ApiMetadataResult<{ in_recording: boolean | null }>> =>
          apiMetadataRequest(
            'put',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_ANSWER_API_PATH),
            roomAnswerSchema,
            couldNot('send your answer'),
            answer,
          ),
        /**
         * The right to send a camera, for the reader, who is in the room (204). 422 when the most cameras are on. A place has none
         */
        setCamera: (communityCuid: string, spaceCuid: string, eventCuid: string, isOn: boolean): Promise<ApiResult<undefined>> =>
          apiRequest(
            'patch',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_PLACE_API_PATH),
            null,
            couldNot('turn the camera on or off'),
            { camera: isOn },
          ),
        /**
         * The right to share a screen with its sound, for the reader, who is in the room (204). One person shares at a time: 409, with
         * `metadata.shared_by` (cuid and name). With this cuid in `insteadOf`, their screen ends and the reader has the right
         */
        setScreen: (
          communityCuid: string,
          spaceCuid: string,
          eventCuid: string,
          isOn: boolean,
          insteadOf?: string,
        ): Promise<ApiMetadataResult<undefined>> =>
          apiMetadataRequest(
            'patch',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_PLACE_API_PATH),
            null,
            couldNot(isOn ? 'share your screen' : 'stop your shared screen'),
            { screen: isOn, ...(insteadOf === undefined ? {} : { instead_of: insteadOf }) },
          ),
        /**
         * Raises the hand of the reader, who is in the room, or lowers it (204). Everybody there sees it. Raised a second time, it keeps its
         * place in the line
         */
        setHand: (communityCuid: string, spaceCuid: string, eventCuid: string, isUp: boolean): Promise<ApiResult<undefined>> =>
          apiRequest(
            'patch',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_PLACE_API_PATH),
            null,
            couldNot(isUp ? 'raise your hand' : 'lower your hand'),
            { hand: isUp },
          ),
        /**
         * Lowers the hands of everybody (204), for the people who moderate the room. `until` is the newest hand that the reader sees: one
         * that came later stays up
         */
        lowerHands: (communityCuid: string, spaceCuid: string, eventCuid: string, until: Date): Promise<ApiResult<undefined>> =>
          apiRequest(
            'delete',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_HANDS_API_PATH),
            null,
            couldNot('lower the hands'),
            { until: until.toISOString() },
          ),
        /**
         * Takes the reader out (204, also when they are not there). Nothing changes when they went on with another device than this one
         */
        leave: (communityCuid: string, spaceCuid: string, eventCuid: string, from: { device: string }): Promise<ApiResult<undefined>> =>
          apiRequest(
            'delete',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_PLACE_API_PATH),
            null,
            couldNot('leave the room'),
            from,
          ),
        /**
         * Gives back a place that the reader did not use (204, also without one). Somebody who is in the room, on any device, stays there,
         * and so does a newer place of the reader
         */
        giveBack: (
          communityCuid: string,
          spaceCuid: string,
          eventCuid: string,
          { expires_at }: Pick<RoomPlace, 'expires_at'>,
        ): Promise<ApiResult<undefined>> =>
          apiLastRequest(
            'delete',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_UNUSED_PLACE_API_PATH),
            couldNot('give the place back'),
            { expires_at },
          ),
        /**
         * Turns the microphone of a person off, ends their shared screen, or lowers their hand. Nobody turns something of another person on
         */
        turnOff: (
          communityCuid: string,
          spaceCuid: string,
          eventCuid: string,
          userCuid: string,
          what: 'microphone' | 'screen' | 'hand',
        ): Promise<ApiResult<EventRoom>> =>
          apiRequest(
            'patch',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_PERSON_API_PATH).replace('{userCuid}', userCuid),
            eventRoomSchema,
            couldNot('turn it off'),
            { [what]: false },
          ),
        /**
         * Removes a person until the session ends (204). 403 for a person with the same role or a higher one. Only the
         * owner and the admins remove the host
         */
        remove: (communityCuid: string, spaceCuid: string, eventCuid: string, userCuid: string): Promise<ApiResult<undefined>> =>
          apiRequest(
            'delete',
            eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ROOM_PERSON_API_PATH).replace('{userCuid}', userCuid),
            null,
            couldNot('remove the person'),
          ),
      },
      /**
       * The address that downloads the calendar file of an event (#1515): a plain link with `download`, signed by the
       * session of the browser. The server checks the access again and gives the meeting address only to a reader who
       * may see it
       */
      calendarFileUrl: (communityCuid: string, spaceCuid: string, eventCuid: string): string =>
        eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_CALENDAR_FILE_API_PATH),
      /**
       * Who answered an event, for its host, the owner and the admins (403 for the others, #1515)
       */
      answers: {
        /**
         * A page of the members who answered Yes, or Replay only, by name, with the numbers of the three answers in
         * `counts`. The members who answered No are never named.
         */
        list: async (
          communityCuid: string,
          spaceCuid: string,
          eventCuid: string,
          answer: Exclude<EventAnswerValue, 'no'> = 'yes',
          limit: number = EVENT_ANSWERS_PER_PAGE,
          offset = 0,
        ): Promise<ApiResult<Paginated<EventAnswerMember> & { counts: EventAnswerCounts }>> => {
          const result = await apiPageRequestWith(
            `${eventsPath(communityCuid, spaceCuid, eventCuid, COMMUNITY_SPACE_EVENT_ANSWERS_API_PATH)}?${new URLSearchParams({ answer, limit: String(limit), offset: String(offset) }).toString()}`,
            eventAnswerMemberSchema,
            z.object({ counts: eventAnswerCountsSchema }),
            couldNot('load the answers'),
          );
          if (!result.ok) {
            return result;
          }
          const { items, pagination, metadata } = result.data;
          return { ok: true, message: result.message, data: { items, pagination, counts: metadata.counts } };
        },
      },
    },
    /**
     * The messages of chat spaces and their threads (#1185)
     */
    chat: {
      /**
       * The newest first-level messages, oldest first; with `before` (a message cuid), the older ones before it
       */
      list: async (
        communityCuid: string,
        spaceCuid: string,
        before?: string,
      ): Promise<ApiResult<{ messages: ChatMessage[]; hasMore: boolean }>> => {
        const url = `${messagesPath(communityCuid, spaceCuid)}${before ? `?before=${encodeURIComponent(before)}` : ''}`;
        const result = await apiRequestWith('get', url, z.array(chatMessageSchema), hasMoreSchema, couldNot('load the messages'));
        return result.ok
          ? { ok: true, message: result.message, data: { messages: result.data.data, hasMore: result.data.metadata.has_more } }
          : result;
      },
      get: (communityCuid: string, spaceCuid: string, messageCuid: string): Promise<ApiResult<ChatMessage>> =>
        apiRequest(
          'get',
          messagesPath(communityCuid, spaceCuid, messageCuid, COMMUNITY_SPACE_MESSAGE_API_PATH),
          chatMessageSchema,
          couldNot('load the message'),
        ),
      thread: (communityCuid: string, spaceCuid: string, messageCuid: string): Promise<ApiResult<ChatThread>> =>
        apiRequest(
          'get',
          messagesPath(communityCuid, spaceCuid, messageCuid, COMMUNITY_SPACE_MESSAGE_THREAD_API_PATH),
          chatThreadSchema,
          couldNot('load the thread'),
        ),
      create: (
        communityCuid: string,
        spaceCuid: string,
        input: ChatMessageForm & { parent_cuid?: string },
        key: TextKey,
      ): Promise<ApiTextResult<ChatMessage>> =>
        apiTextRequest(messagesPath(communityCuid, spaceCuid), chatMessageSchema, couldNot('send the message'), input, key),
      update: (communityCuid: string, spaceCuid: string, messageCuid: string, input: ChatMessageForm): Promise<ApiResult<ChatMessage>> =>
        apiRequest(
          'patch',
          messagesPath(communityCuid, spaceCuid, messageCuid, COMMUNITY_SPACE_MESSAGE_API_PATH),
          chatMessageSchema,
          couldNot('save the message'),
          input,
        ),
      /**
       * Delete a message: it stays as a marker. `reason` goes with the message of another person (#1394).
       */
      delete: (
        communityCuid: string,
        spaceCuid: string,
        messageCuid: string,
        reason: Partial<ContentRemovalInput> = {},
      ): Promise<ApiResult<undefined>> =>
        apiRequest(
          'delete',
          messagesPath(communityCuid, spaceCuid, messageCuid, COMMUNITY_SPACE_MESSAGE_API_PATH),
          null,
          couldNot('delete the message'),
          bodyOrNone(reason),
        ),
      markAsRead: (communityCuid: string, spaceCuid: string, messageCuid: string): Promise<ApiResult<undefined>> =>
        apiOwnRequest(
          'post',
          messagesPath(communityCuid, spaceCuid, '', COMMUNITY_SPACE_MESSAGES_READ_API_PATH),
          couldNot('save your place'),
          {
            message_cuid: messageCuid,
          },
        ),
    },
    /**
     * Direct messages (#1186, ADR 0028): the conversations of the current member and their messages
     */
    conversations: {
      list: async (
        communityCuid: string,
        limit = 50,
        offset = 0,
      ): Promise<ApiResult<{ conversations: Conversation[]; unreadTotal: number }>> => {
        const url = `${conversationPath(communityCuid, '', COMMUNITY_CONVERSATIONS_API_PATH)}?limit=${limit}&offset=${offset}`;
        const result = await apiRequestWith(
          'get',
          url,
          z.array(conversationSchema),
          z.object({ unread_total: z.number().int() }),
          couldNot('load your conversations'),
        );
        return result.ok
          ? { ok: true, message: result.message, data: { conversations: result.data.data, unreadTotal: result.data.metadata.unread_total } }
          : result;
      },
      start: (communityCuid: string, input: NewConversationForm, key: TextKey): Promise<ApiTextResult<Conversation>> =>
        apiTextRequest(
          conversationPath(communityCuid, '', COMMUNITY_CONVERSATIONS_API_PATH),
          conversationSchema,
          couldNot('send the message'),
          input,
          key,
        ),
      get: (communityCuid: string, conversationCuid: string): Promise<ApiResult<Conversation>> =>
        apiRequest('get', conversationPath(communityCuid, conversationCuid), conversationSchema, couldNot('load the conversation')),
      messages: async (
        communityCuid: string,
        conversationCuid: string,
        before?: string,
      ): Promise<ApiResult<{ messages: ChatMessage[]; hasMore: boolean }>> => {
        const url = `${conversationPath(communityCuid, conversationCuid, COMMUNITY_CONVERSATION_MESSAGES_API_PATH)}${
          before ? `?before=${encodeURIComponent(before)}` : ''
        }`;
        const result = await apiRequestWith('get', url, z.array(chatMessageSchema), hasMoreSchema, couldNot('load the messages'));
        return result.ok
          ? { ok: true, message: result.message, data: { messages: result.data.data, hasMore: result.data.metadata.has_more } }
          : result;
      },
      message: (communityCuid: string, conversationCuid: string, messageCuid: string): Promise<ApiResult<ChatMessage>> =>
        apiRequest(
          'get',
          conversationPath(communityCuid, conversationCuid, COMMUNITY_CONVERSATION_MESSAGE_API_PATH, messageCuid),
          chatMessageSchema,
          couldNot('load the message'),
        ),
      send: (communityCuid: string, conversationCuid: string, input: ChatMessageForm, key: TextKey): Promise<ApiTextResult<ChatMessage>> =>
        apiTextRequest(
          conversationPath(communityCuid, conversationCuid, COMMUNITY_CONVERSATION_MESSAGES_API_PATH),
          chatMessageSchema,
          couldNot('send the message'),
          input,
          key,
        ),
      update: (
        communityCuid: string,
        conversationCuid: string,
        messageCuid: string,
        input: ChatMessageForm,
      ): Promise<ApiResult<ChatMessage>> =>
        apiRequest(
          'patch',
          conversationPath(communityCuid, conversationCuid, COMMUNITY_CONVERSATION_MESSAGE_API_PATH, messageCuid),
          chatMessageSchema,
          couldNot('save the message'),
          input,
        ),
      delete: (communityCuid: string, conversationCuid: string, messageCuid: string): Promise<ApiResult<undefined>> =>
        apiRequest(
          'delete',
          conversationPath(communityCuid, conversationCuid, COMMUNITY_CONVERSATION_MESSAGE_API_PATH, messageCuid),
          null,
          couldNot('delete the message'),
        ),
      markAsRead: (communityCuid: string, conversationCuid: string, messageCuid: string): Promise<ApiResult<undefined>> =>
        apiOwnRequest(
          'post',
          conversationPath(communityCuid, conversationCuid, COMMUNITY_CONVERSATION_READ_API_PATH),
          couldNot('save your place'),
          { message_cuid: messageCuid },
        ),
      /**
       * Leave a group conversation (ADR 0028): you no longer read it, and the others read that you left
       */
      leave: (communityCuid: string, conversationCuid: string): Promise<ApiResult<undefined>> =>
        apiRequest(
          'delete',
          conversationPath(communityCuid, conversationCuid, COMMUNITY_CONVERSATION_PARTICIPATION_API_PATH),
          null,
          couldNot('take you out of the conversation'),
        ),
    },
    /**
     * The free previews (#1881, ADR 0086): what every member of the community reads, also without access to the space
     */
    freePreviews: {
      /**
       * The free previews of a community, in the order of its navigation
       */
      list: (communityCuid: string, limit: number, offset: number): Promise<ApiResult<Paginated<FreePreviewLink>>> =>
        apiPageRequest(
          `${communityPath(COMMUNITY_FREE_PREVIEWS_API_PATH, communityCuid)}?limit=${limit}&offset=${offset}`,
          freePreviewSchema.pick({ cuid: true, slug: true, title: true, type: true }),
          couldNot('load the free previews'),
        ),
      /**
       * Make several lessons and pages free previews and close others, all or none: the people who manage the spaces. The answer
       * has each page in the order of the request
       */
      change: (communityCuid: string, pages: FreePreviewChange[]): Promise<ApiResult<{ cuid: string; page_access: ProgramPageAccess }[]>> =>
        apiRequest(
          'patch',
          communityPath(COMMUNITY_FREE_PREVIEWS_API_PATH, communityCuid),
          z.array(z.object({ cuid: z.string(), page_access: programPageAccessSchema })),
          couldNot('change the free previews'),
          { pages },
        ),
      /**
       * Mark a free lesson as done, for yourself
       */
      markDone: (communityCuid: string, pageCuid: string): Promise<ApiResult<{ done: boolean }>> =>
        apiRequest(
          'put',
          freePreviewPath(COMMUNITY_FREE_PREVIEW_DONE_API_PATH, communityCuid, pageCuid),
          z.object({ done: z.boolean() }),
          couldNot('mark the lesson as done'),
        ),
      /**
       * Take your own mark back, also when the lesson is closed for you now
       */
      takeMarkBack: (communityCuid: string, pageCuid: string): Promise<ApiResult<undefined>> =>
        apiRequest(
          'delete',
          freePreviewPath(COMMUNITY_OWN_MARK_API_PATH, communityCuid, pageCuid),
          null,
          couldNot('mark the lesson as not done'),
        ),
    },
    /**
     * The pages of page spaces (#1179): the owner, the admins and the moderators manage them
     */
    pages: {
      /**
       * Your progress in a course space (#1304). Members of the community only.
       */
      progress: (communityCuid: string, spaceCuid: string): Promise<ApiResult<CourseProgress>> =>
        apiRequest(
          'get',
          pagesPath(communityCuid, spaceCuid, '', COMMUNITY_SPACE_PROGRESS_API_PATH),
          courseProgressSchema,
          couldNot('load your progress'),
        ),
      /**
       * Mark a lesson as done (#1304). Returns the progress of the course.
       */
      complete: (communityCuid: string, spaceCuid: string, pageCuid: string): Promise<ApiResult<CourseProgress>> =>
        apiRequest(
          'put',
          pagesPath(communityCuid, spaceCuid, pageCuid, COMMUNITY_SPACE_PAGE_PROGRESS_API_PATH),
          courseProgressSchema,
          couldNot('mark the lesson as done'),
        ),
      /**
       * Mark a lesson as not done (#1304). Returns the progress of the course.
       */
      reopen: (communityCuid: string, spaceCuid: string, pageCuid: string): Promise<ApiResult<CourseProgress>> =>
        apiRequest(
          'delete',
          pagesPath(communityCuid, spaceCuid, pageCuid, COMMUNITY_SPACE_PAGE_PROGRESS_API_PATH),
          courseProgressSchema,
          couldNot('mark the lesson as not done'),
        ),
      list: (communityCuid: string, spaceCuid: string): Promise<ApiResult<Page[]>> =>
        apiRequest('get', pagesPath(communityCuid, spaceCuid), pageListSchema, couldNot('load the pages')),
      get: (communityCuid: string, spaceCuid: string, pageCuid: string): Promise<ApiResult<Page>> =>
        apiRequest(
          'get',
          pagesPath(communityCuid, spaceCuid, pageCuid, COMMUNITY_SPACE_PAGE_API_PATH),
          pageSchema,
          couldNot('load the page'),
        ),
      create: (
        communityCuid: string,
        spaceCuid: string,
        input: (PageForm & { video_url?: string; kind?: 'page' }) | (SectionForm & { kind: 'section' }),
      ): Promise<ApiResult<Page>> =>
        apiRequest('post', pagesPath(communityCuid, spaceCuid), pageSchema, couldNot('create the page'), input),
      update: (
        communityCuid: string,
        spaceCuid: string,
        pageCuid: string,
        input: Partial<PageForm & { video_url: string }>,
      ): Promise<ApiResult<Page>> =>
        apiRequest(
          'patch',
          pagesPath(communityCuid, spaceCuid, pageCuid, COMMUNITY_SPACE_PAGE_API_PATH),
          pageSchema,
          couldNot('save the page'),
          input,
        ),
      delete: (communityCuid: string, spaceCuid: string, pageCuid: string): Promise<ApiResult<undefined>> =>
        apiRequest(
          'delete',
          pagesPath(communityCuid, spaceCuid, pageCuid, COMMUNITY_SPACE_PAGE_API_PATH),
          null,
          couldNot('delete the page'),
        ),
      /**
       * Make a lesson or a page a free preview, or take it back (#1881): the people who manage the spaces and read this one
       */
      setFreePreview: (communityCuid: string, spaceCuid: string, pageCuid: string, isFree: boolean): Promise<ApiResult<Page>> =>
        apiRequest(
          isFree ? 'put' : 'delete',
          pagesPath(communityCuid, spaceCuid, pageCuid, COMMUNITY_SPACE_PAGE_FREE_PREVIEW_API_PATH),
          pageSchema,
          couldNot('change the free preview'),
        ),
      /**
       * Turn the comments of one lesson or page off or on (#1440): the people who manage the pages
       */
      setCommentsClosed: (communityCuid: string, spaceCuid: string, pageCuid: string, closed: boolean): Promise<ApiResult<Page>> =>
        apiRequest(
          closed ? 'put' : 'delete',
          pagesPath(communityCuid, spaceCuid, pageCuid, COMMUNITY_SPACE_PAGE_COMMENTS_CLOSED_API_PATH),
          pageSchema,
          couldNot('change the comments'),
        ),
      reorder: (communityCuid: string, spaceCuid: string, pageCuids: string[]): Promise<ApiResult<Page[]>> =>
        apiRequest(
          'post',
          pagesPath(communityCuid, spaceCuid, '', COMMUNITY_SPACE_PAGES_ORDER_API_PATH),
          pageListSchema,
          couldNot('move the page'),
          { pages: pageCuids },
        ),
    },
    comments: {
      /**
       * One page of the comments (ADR 0073): at most `limit` comments, the replies counted, each thread then the next
       * one. A page that starts inside a thread has its top-level comment again, with the next replies only.
       * `unseenNotifications`: the lines whose last comment is on this page (#1853)
       */
      list: (subject: CommentSubject, offset = 0, limit: number = COMMENTS_PER_PAGE): Promise<ApiResult<CommentPage>> =>
        commentPage(subject, { limit: String(limit), offset: String(offset) }),
      /**
       * The page that holds a comment (`pagination.offset` says which one): 404 when the list does not hold it
       */
      pageOf: (subject: CommentSubject, commentCuid: string): Promise<ApiResult<CommentPage>> =>
        commentPage(subject, { limit: String(COMMENTS_PER_PAGE), comment: commentCuid }),
      create: (
        subject: CommentSubject,
        input: CommentForm & { parent_cuid?: string | null },
        key: TextKey,
      ): Promise<ApiTextResult<Comment>> =>
        apiTextRequest(commentsPath(subject), commentSchema, couldNot('publish the comment'), input, key),
      update: (subject: CommentSubject, commentCuid: string, input: CommentForm): Promise<ApiResult<Comment>> =>
        apiRequest('patch', commentsPath(subject, commentCuid), commentSchema, couldNot('save the comment'), input),
      /**
       * Delete a comment (#1565): a comment with replies of other people stays as a marker. `delete_replies`
       * (moderators only) deletes the comment and every reply under it. `ground` and `note` go with the comment of another
       * person (#1394).
       */
      delete: (
        subject: CommentSubject,
        commentCuid: string,
        options: { delete_replies?: boolean } & Partial<ContentRemovalInput> = {},
      ): Promise<ApiResult<undefined>> =>
        apiRequest('delete', commentsPath(subject, commentCuid), null, couldNot('delete the comment'), bodyOrNone(options)),
    },
    /**
     * The quiz of a lesson of a course space (#1335, ADR 0038): managers write it, members answer, the server grades
     */
    quizzes: {
      /**
       * The quiz of a lesson with your result. Managers of the course also get the correct choices.
       */
      get: (communityCuid: string, spaceCuid: string, pageCuid: string): Promise<ApiResult<LessonQuiz>> =>
        apiRequest(
          'get',
          pagesPath(communityCuid, spaceCuid, pageCuid, COMMUNITY_SPACE_PAGE_QUIZ_API_PATH),
          lessonQuizSchema,
          couldNot('load the quiz'),
        ),
      /**
       * Create the quiz of a lesson or replace it as a whole (managers). New questions delete the results of the members.
       */
      save: (communityCuid: string, spaceCuid: string, pageCuid: string, input: QuizForm): Promise<ApiResult<LessonQuiz>> =>
        apiRequest(
          'put',
          pagesPath(communityCuid, spaceCuid, pageCuid, COMMUNITY_SPACE_PAGE_QUIZ_API_PATH),
          lessonQuizSchema,
          couldNot('save the quiz'),
          input,
        ),
      delete: (communityCuid: string, spaceCuid: string, pageCuid: string): Promise<ApiResult<undefined>> =>
        apiRequest(
          'delete',
          pagesPath(communityCuid, spaceCuid, pageCuid, COMMUNITY_SPACE_PAGE_QUIZ_API_PATH),
          null,
          couldNot('delete the quiz'),
        ),
      /**
       * Answer the quiz: the server grades and returns your result with the review of this attempt, and your
       * progress in the course (a pass marks the lesson as done).
       */
      attempt: (communityCuid: string, spaceCuid: string, pageCuid: string, answers: QuizAnswer[]): Promise<ApiResult<QuizAttempt>> =>
        apiRequest(
          'post',
          pagesPath(communityCuid, spaceCuid, pageCuid, COMMUNITY_SPACE_PAGE_QUIZ_ATTEMPTS_API_PATH),
          quizAttemptSchema,
          couldNot('send your answers'),
          { answers },
        ),
    },
    /**
     * Supplementary materials of course spaces (#1336, ADR 0037): files and links for the course, a section or a lesson
     */
    materials: {
      /**
       * Every material of the course space, in its order; each one names its section or lesson, or none
       */
      list: (communityCuid: string, spaceCuid: string, signal?: AbortSignal): Promise<ApiResult<CourseMaterial[]>> =>
        apiRequest(
          'get',
          materialsPath(communityCuid, spaceCuid),
          z.array(courseMaterialSchema),
          couldNot('load the materials'),
          undefined,
          signal,
        ),
      addLink: (
        communityCuid: string,
        spaceCuid: string,
        pageCuid: string | null,
        input: { title: string; url: string },
      ): Promise<ApiResult<CourseMaterial>> =>
        apiRequest('post', materialsPath(communityCuid, spaceCuid), courseMaterialSchema, couldNot('add the link'), {
          kind: 'link',
          ...input,
          ...(pageCuid === null ? {} : { page: pageCuid }),
        }),
      /**
       * Upload a file (multipart). The server reads the type from the content and stores the file on a private disk.
       */
      addFile: (
        communityCuid: string,
        spaceCuid: string,
        pageCuid: string | null,
        input: { title: string; file: File },
      ): Promise<ApiResult<CourseMaterial>> => {
        const body = new FormData();
        body.append('kind', 'file');
        body.append('title', input.title);
        body.append('file', input.file);
        if (pageCuid !== null) {
          body.append('page', pageCuid);
        }
        return apiRequest('post', materialsPath(communityCuid, spaceCuid), courseMaterialSchema, couldNot('add the file'), body);
      },
      update: (
        communityCuid: string,
        spaceCuid: string,
        materialCuid: string,
        input: { title?: string; url?: string },
      ): Promise<ApiResult<CourseMaterial>> =>
        apiRequest(
          'patch',
          materialsPath(communityCuid, spaceCuid, COMMUNITY_SPACE_MATERIAL_API_PATH, materialCuid),
          courseMaterialSchema,
          couldNot('save the material'),
          input,
        ),
      delete: (communityCuid: string, spaceCuid: string, materialCuid: string): Promise<ApiResult<void>> =>
        apiRequest(
          'delete',
          materialsPath(communityCuid, spaceCuid, COMMUNITY_SPACE_MATERIAL_API_PATH, materialCuid),
          null,
          couldNot('delete the material'),
        ),
      /**
       * The new order of the materials of one target (the course: null, a section or a lesson). Returns every
       * material of the space.
       */
      reorder: (
        communityCuid: string,
        spaceCuid: string,
        pageCuid: string | null,
        materialCuids: string[],
      ): Promise<ApiResult<CourseMaterial[]>> =>
        apiRequest(
          'post',
          materialsPath(communityCuid, spaceCuid, COMMUNITY_SPACE_MATERIALS_ORDER_API_PATH),
          z.array(courseMaterialSchema),
          couldNot('reorder the materials'),
          { materials: materialCuids, ...(pageCuid === null ? {} : { page: pageCuid }) },
        ),
      /**
       * The address that downloads the file of a material (the server checks the access again)
       */
      downloadUrl: (communityCuid: string, spaceCuid: string, materialCuid: string): string =>
        materialsPath(communityCuid, spaceCuid, COMMUNITY_SPACE_MATERIAL_DOWNLOAD_API_PATH, materialCuid),
    },
    uploads: {
      /**
       * Upload an image with its alt text (multipart). The server re-encodes it and scales it down. A refusal holds its
       * `metadata`: `storageFullSchema` tells that the community has no room (#1909).
       */
      image: (communityCuid: string, file: File, alt: string): Promise<ApiMetadataResult<Upload>> => {
        const body = new FormData();
        body.append('file', file);
        body.append('alt', alt);
        return apiMetadataRequest(
          'post',
          communityPath(COMMUNITY_UPLOADS_API_PATH, communityCuid),
          uploadSchema,
          couldNot('upload the image'),
          body,
        );
      },
    },
    invitations: {
      /**
       * A page of the pending invitations, newest first (#1242), with the access groups and the member tags that each
       * gives at the join (#1390).
       */
      list: (communityCuid: string, limit: number, offset: number): Promise<ApiResult<Paginated<CommunityInvitation>>> =>
        apiPageRequest(
          `${communityPath(COMMUNITY_INVITATIONS_API_PATH, communityCuid)}?limit=${limit}&offset=${offset}`,
          communityInvitationSchema,
          couldNot('load the invitations'),
        ),
      /**
       * Invite an email address with a role, and send the invitation email (#1242). Optional access groups and member
       * tags (cuids) are given at the join (#1390).
       */
      create: (communityCuid: string, input: CommunityInvitationForm): Promise<ApiResult<CommunityInvitation>> =>
        apiRequest(
          'post',
          communityPath(COMMUNITY_INVITATIONS_API_PATH, communityCuid),
          communityInvitationSchema,
          couldNot('send the invitation'),
          input,
        ),
      /**
       * Cancel a pending invitation (#1242).
       */
      cancel: (communityCuid: string, invitationCuid: string): Promise<ApiResult<void>> =>
        apiRequest(
          'delete',
          apiPath(COMMUNITY_INVITATION_API_PATH, {
            [SPACE_API_PARAM_COMMUNITY]: communityCuid,
            [COMMUNITY_API_PARAM_INVITATION]: invitationCuid,
          }),
          null,
          couldNot('cancel the invitation'),
        ),
    },
    reports: {
      /**
       * Report an item of the community to its team (#1394, ADR 0081). The message of the answer is the status to show: a
       * new report, or "You reported this already."
       */
      send: (communityCuid: string, input: ReportInput): Promise<ApiResult<Report>> =>
        apiRequest('post', communityPath(COMMUNITY_REPORTS_API_PATH, communityCuid), reportSchema, couldNot('send your report'), input),
      /**
       * Withdraw an own report while it is open
       */
      withdraw: (communityCuid: string, reportCuid: string): Promise<ApiResult<unknown>> =>
        apiRequest(
          'delete',
          apiPath(COMMUNITY_REPORT_API_PATH, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [COMMUNITY_API_PARAM_REPORT]: reportCuid }),
          null,
          couldNot('withdraw your report'),
        ),
    },
    lessonComments: {
      /**
       * A page of the comments of the lessons that the person manages (#1440, ADR 0097): the threads that wait for an answer, or
       * every one. `space` keeps one course
       */
      list: (
        communityCuid: string,
        { view, space, limit, offset }: { view: LessonQuestionsView; space: string | null; limit: number; offset: number },
      ): Promise<ApiResult<Paginated<LessonQuestion>>> =>
        apiPageRequest(
          `${communityPath(COMMUNITY_LESSON_COMMENTS_API_PATH, communityCuid)}?view=${view}${space === null ? '' : `&space=${encodeURIComponent(space)}`}&limit=${limit}&offset=${offset}`,
          lessonQuestionSchema,
          couldNot('load the comments'),
        ),
      /**
       * Say that a thread needs no answer. `lastRead` is its last comment that the person read: a newer one still waits
       */
      settle: (communityCuid: string, commentCuid: string, lastRead: string): Promise<ApiResult<LessonQuestion>> =>
        apiRequest('put', lessonCommentPath(communityCuid, commentCuid), lessonQuestionSchema, couldNot('save "No answer needed"'), {
          last_comment: lastRead,
        }),
      /**
       * Take "No answer needed" back
       */
      unsettle: (communityCuid: string, commentCuid: string): Promise<ApiResult<LessonQuestion>> =>
        apiRequest('delete', lessonCommentPath(communityCuid, commentCuid), lessonQuestionSchema, couldNot('take "No answer needed" back')),
    },
    moderationCases: {
      /**
       * A page of the queue of the team (#1394, ADR 0081): the open cases that the person may decide on, oldest first, or
       * the closed ones, the latest close first. A line never holds who reported.
       */
      list: (
        communityCuid: string,
        status: 'open' | 'closed',
        limit: number,
        offset: number,
      ): Promise<ApiResult<Paginated<ModerationCase>>> =>
        apiPageRequest(
          `${communityPath(COMMUNITY_MODERATION_CASES_API_PATH, communityCuid)}?status=${status}&limit=${limit}&offset=${offset}`,
          moderationCaseSchema,
          couldNot('load the reports'),
        ),
      /**
       * The number of open cases that the person may decide on: the number of the community menu
       */
      count: (communityCuid: string): Promise<ApiResult<{ count: number }>> =>
        apiRequest(
          'get',
          communityPath(COMMUNITY_MODERATION_CASES_COUNT_API_PATH, communityCuid),
          z.object({ count: z.number().int() }),
          couldNot('count the reports'),
        ),
      /**
       * One case with its copy, the item as it is now, its reports and the earlier decisions on the item
       */
      get: (communityCuid: string, caseCuid: string): Promise<ApiResult<ModerationCase>> =>
        apiRequest(
          'get',
          moderationCasePath(COMMUNITY_MODERATION_CASE_API_PATH, communityCuid, caseCuid),
          moderationCaseSchema,
          couldNot('load the report'),
        ),
      /**
       * The decision of the team on an open case. Returns the decided case. A 409 says who decided first, in its message.
       */
      decide: (communityCuid: string, caseCuid: string, input: ModerationCaseDecisionInput): Promise<ApiResult<ModerationCase>> =>
        apiRequest(
          'post',
          moderationCasePath(COMMUNITY_MODERATION_CASE_DECISION_API_PATH, communityCuid, caseCuid),
          moderationCaseSchema,
          couldNot('save the decision'),
          input,
        ),
    },
    invitationImports: {
      /**
       * Upload a CSV file of invitations (#1390, ADR 0061): the server reads it and answers the import in `preview`.
       * The client never reads the file. Field errors come on `file`, `default_role`, `access_groups` and `member_tags`.
       */
      upload: (communityCuid: string, input: InvitationImportUpload): Promise<ApiResult<InvitationImport>> => {
        const body = new FormData();
        body.append('file', input.file);
        body.append('default_role', input.default_role);
        for (const cuid of input.access_groups) {
          body.append('access_groups[]', cuid);
        }
        for (const cuid of input.member_tags) {
          body.append('member_tags[]', cuid);
        }
        return apiRequest(
          'post',
          communityPath(COMMUNITY_INVITATION_IMPORTS_API_PATH, communityCuid),
          invitationImportSchema,
          couldNot('read the file'),
          body,
        );
      },
      /**
       * A page of the imports of the community, newest first.
       */
      list: (communityCuid: string, limit: number, offset: number): Promise<ApiResult<Paginated<InvitationImport>>> =>
        apiPageRequest(
          `${communityPath(COMMUNITY_INVITATION_IMPORTS_API_PATH, communityCuid)}?limit=${limit}&offset=${offset}`,
          invitationImportSchema,
          couldNot('load the imports'),
        ),
      /**
       * One import with its counts.
       */
      get: (communityCuid: string, importCuid: string): Promise<ApiResult<InvitationImport>> =>
        apiRequest(
          'get',
          invitationImportPath(COMMUNITY_INVITATION_IMPORT_API_PATH, communityCuid, importCuid),
          invitationImportSchema,
          couldNot('load the import'),
        ),
      /**
       * A page of the rows of an import, by their number in the file, with only these outcomes.
       */
      rows: (
        communityCuid: string,
        importCuid: string,
        outcomes: readonly InvitationImportOutcome[],
        limit: number,
        offset: number,
      ): Promise<ApiResult<Paginated<InvitationImportRow>>> => {
        const query = new URLSearchParams({ limit: String(limit), offset: String(offset) });
        if (outcomes.length > 0) {
          query.set('outcome', outcomes.join(','));
        }
        return apiPageRequest(
          `${invitationImportPath(COMMUNITY_INVITATION_IMPORT_ROWS_API_PATH, communityCuid, importCuid)}?${query.toString()}`,
          invitationImportRowSchema,
          couldNot('load the rows'),
        );
      },
      /**
       * Send a preview: the person who uploaded it only. 202 with the import.
       */
      confirm: (communityCuid: string, importCuid: string): Promise<ApiResult<InvitationImport>> =>
        apiRequest(
          'post',
          invitationImportPath(COMMUNITY_INVITATION_IMPORT_CONFIRM_API_PATH, communityCuid, importCuid),
          invitationImportSchema,
          couldNot('send the invitations'),
          {},
        ),
      /**
       * Send the mails of a set of rows again: the held and the failed rows, or the people who did not join.
       */
      resend: (communityCuid: string, importCuid: string, rows: InvitationImportResendSet): Promise<ApiResult<InvitationImport>> =>
        apiRequest(
          'post',
          invitationImportPath(COMMUNITY_INVITATION_IMPORT_RESEND_API_PATH, communityCuid, importCuid),
          invitationImportSchema,
          couldNot('send the invitations again'),
          { rows },
        ),
      /**
       * Discard a preview, or delete the record of a sent import (its invitations stay).
       */
      remove: (communityCuid: string, importCuid: string): Promise<ApiResult<void>> =>
        apiRequest(
          'delete',
          invitationImportPath(COMMUNITY_INVITATION_IMPORT_API_PATH, communityCuid, importCuid),
          null,
          couldNot('delete the import'),
        ),
    },
    /**
     * A page of the posts, of the comments, or of the lessons and pages of a community that answer a question, for its members (#123, ADR
     * 0099): only what the reader can open now. The members have their own list (`members.list`).
     */
    search: (
      communityCuid: string,
      kind: SearchTextKind,
      query: string,
      limit: number,
      offset: number,
    ): Promise<ApiResult<Paginated<SearchResult> & { metadata: SearchMetadata }>> =>
      apiPageRequestWith(
        `${communityPath(SEARCH_API_PATHS[kind], communityCuid)}?${new URLSearchParams({ query, limit: String(limit), offset: String(offset) })}`,
        searchResultSchema,
        searchMetadataSchema,
        couldNot('search'),
      ),
    members: {
      /**
       * A page of the members with their role (#1242): owner first, then admins, moderators and members. An optional
       * query keeps the members for whom each of its words starts a word of the username or of the name, without the
       * accents (#123). An optional sort gives another order (#148): `name` or `newest`. Without it, the request holds no
       * `sort` and the server keeps the order above.
       */
      list: (
        communityCuid: string,
        limit: number,
        offset: number,
        query = '',
        sort?: MemberSort,
      ): Promise<ApiResult<Paginated<CommunityMember>>> => {
        const search = query === '' ? '' : `&query=${encodeURIComponent(query)}`;
        const order = sort === undefined ? '' : `&sort=${encodeURIComponent(sort)}`;

        return apiPageRequest(
          `${communityPath(COMMUNITY_MEMBERS_API_PATH, communityCuid)}?limit=${limit}&offset=${offset}${search}${order}`,
          communityMemberSchema,
          couldNot('load the members'),
        );
      },
      /**
       * Change the role of a member, within the role hierarchy (#1242). Returns the member with the new role.
       */
      updateRole: (communityCuid: string, memberCuid: string, role: AssignableCommunityRole): Promise<ApiResult<CommunityMember>> =>
        apiRequest('patch', memberPath(communityCuid, memberCuid), communityMemberSchema, couldNot('change the role'), { role }),
      /**
       * Remove a member from the community, within the role hierarchy (#1242). `reason` goes with a removal because of what
       * they wrote or of their profile (#1394): the member reads the rule and the note.
       */
      remove: (communityCuid: string, memberCuid: string, reason: Partial<MemberRemovalInput> = {}): Promise<ApiResult<void>> =>
        apiRequest('delete', memberPath(communityCuid, memberCuid), null, couldNot('remove the member'), bodyOrNone(reason)),
      /**
       * The current person joins an open community by themselves, as a member (#1486). Every refusal is a 422 with its message.
       * `from` is the path of the page where the person pressed "Join". Returns the community as a member sees it, whether
       * the join hid the person from the member lists (#1396), and the path of the page to open after the join (#1398). The
       * refusal of a person who is a member already holds that path too, in `landing` (#1883), and the one of a pause its end, in
       * `pausedUntil` (#1910).
       */
      join: async (communityCuid: string, from?: string): Promise<CommunityJoinResult> => {
        const result = await apiRequestWith(
          'post',
          communityPath(COMMUNITY_MEMBERSHIP_API_PATH, communityCuid),
          communitySchema,
          communityJoinMetadataSchema,
          couldNot('add you to the community'),
          from === undefined ? undefined : { from },
        );
        if (result.ok) {
          return { ok: true, message: result.message, data: { community: result.data.data, metadata: result.data.metadata } };
        }
        const { metadata, ...refusal } = result;
        const paused = joinPausedMetadataSchema.safeParse(metadata);
        if (paused.success) {
          return { ...refusal, pausedUntil: paused.data.until };
        }
        const member = communityJoinMetadataSchema.pick({ landing: true }).safeParse(metadata);
        return member.success ? { ...refusal, landing: member.data.landing } : refusal;
      },
      /**
       * The people whom a manager removed, the most recent first (#1486).
       */
      joinBlocks: (communityCuid: string): Promise<ApiResult<CommunityJoinBlock[]>> =>
        apiRequest(
          'get',
          `${communityPath(COMMUNITY_JOIN_BLOCKS_API_PATH, communityCuid)}?limit=100`,
          z.array(communityJoinBlockSchema),
          couldNot('load the removed members'),
        ),
      /**
       * "May join again": the person can join the community by themselves again (#1486).
       */
      liftJoinBlock: (communityCuid: string, memberCuid: string): Promise<ApiResult<void>> =>
        apiRequest(
          'delete',
          apiPath(COMMUNITY_JOIN_BLOCK_API_PATH, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [COMMUNITY_API_PARAM_MEMBER]: memberCuid }),
          null,
          couldNot('let the member join again'),
        ),
      /**
       * The current member leaves the community (#1338). The owner gets a 422: they ask a member to become the owner first.
       */
      leave: (communityCuid: string): Promise<ApiResult<void>> =>
        apiRequest('delete', communityPath(COMMUNITY_MEMBERSHIP_API_PATH, communityCuid), null, couldNot('take you out of the community')),
      /**
       * Members whose username or name has the words of the query, as in `list` (the mentions, the people of a new message)
       */
      search: (communityCuid: string, query: string, limit: number, signal?: AbortSignal): Promise<ApiResult<Author[]>> =>
        apiRequest(
          'get',
          `${communityPath(COMMUNITY_MEMBERS_API_PATH, communityCuid)}?query=${encodeURIComponent(query)}&limit=${limit}`,
          z.array(authorSchema),
          couldNot('search the members'),
          undefined,
          signal,
        ),
    },
    /**
     * The cohorts of a program (#2062, ADR 0108): a person gets the ones that they know of
     */
    cohorts: {
      /**
       * A page of the cohorts, the one that starts first at the top
       */
      list: (communityCuid: string, programCuid: string, limit: number, offset: number): Promise<ApiResult<Paginated<Cohort>>> =>
        apiPageRequest(
          `${programPath(communityCuid, programCuid, COMMUNITY_PROGRAM_COHORTS_API_PATH)}?limit=${limit}&offset=${offset}`,
          cohortSchema,
          couldNot('load the cohorts'),
        ),
      get: (communityCuid: string, programCuid: string, cohortCuid: string): Promise<ApiResult<Cohort>> =>
        apiRequest('get', cohortPath(communityCuid, programCuid, cohortCuid), cohortSchema, couldNot('load the cohort')),
      /**
       * A draft. Without `hosts`, the current user is the host
       */
      create: (communityCuid: string, programCuid: string, input: CohortInput): Promise<ApiResult<Cohort>> =>
        apiRequest(
          'post',
          programPath(communityCuid, programCuid, COMMUNITY_PROGRAM_COHORTS_API_PATH),
          cohortSchema,
          couldNot('create the cohort'),
          input,
        ),
      /**
       * With `version_at`, a cohort that another person changed meanwhile is refused (409), and `current` holds the one of now
       */
      update: (communityCuid: string, programCuid: string, cohortCuid: string, input: CohortChanges): Promise<ApiReplaceResult<Cohort>> =>
        apiReplaceRequest('patch', cohortPath(communityCuid, programCuid, cohortCuid), cohortSchema, couldNot('save the cohort'), input),
      remove: (communityCuid: string, programCuid: string, cohortCuid: string): Promise<ApiResult<void>> =>
        apiRequest('delete', cohortPath(communityCuid, programCuid, cohortCuid), null, couldNot('delete the cohort')),
      open: (communityCuid: string, programCuid: string, cohortCuid: string): Promise<ApiResult<Cohort>> =>
        apiRequest(
          'post',
          cohortPath(communityCuid, programCuid, cohortCuid, COMMUNITY_PROGRAM_COHORT_OPEN_API_PATH),
          cohortSchema,
          couldNot('open the cohort'),
        ),
      close: (communityCuid: string, programCuid: string, cohortCuid: string): Promise<ApiResult<Cohort>> =>
        apiRequest(
          'post',
          cohortPath(communityCuid, programCuid, cohortCuid, COMMUNITY_PROGRAM_COHORT_CLOSE_API_PATH),
          cohortSchema,
          couldNot('close the cohort'),
        ),
      /**
       * The whole list, at least one member
       */
      setHosts: (communityCuid: string, programCuid: string, cohortCuid: string, hosts: string[]): Promise<ApiResult<Author[]>> =>
        apiRequest(
          'put',
          cohortPath(communityCuid, programCuid, cohortCuid, COMMUNITY_PROGRAM_COHORT_HOSTS_API_PATH),
          z.array(authorSchema),
          couldNot('save the hosts'),
          { hosts },
        ),
      /**
       * The steps that are closed for the people of the cohort (#2064). Without a cohort: for one that is not made yet
       */
      check: (communityCuid: string, programCuid: string, cohortCuid: string | null): Promise<ApiResult<CohortCheck>> =>
        apiRequest(
          'get',
          cohortCuid === null
            ? programPath(communityCuid, programCuid, COMMUNITY_PROGRAM_COHORTS_CHECK_API_PATH)
            : cohortPath(communityCuid, programCuid, cohortCuid, COMMUNITY_PROGRAM_COHORT_CHECK_API_PATH),
          cohortCheckSchema,
          couldNot('check the steps'),
        ),
      /**
       * Opens closed spaces of the program for the people of the cohort, and gives the new check
       */
      openSpaces: (communityCuid: string, programCuid: string, cohortCuid: string, spaces: string[]): Promise<ApiResult<CohortCheck>> =>
        apiRequest(
          'post',
          cohortPath(communityCuid, programCuid, cohortCuid, COMMUNITY_PROGRAM_COHORT_OPEN_SPACES_API_PATH),
          cohortCheckSchema,
          couldNot('open the spaces'),
          { spaces },
        ),
      /**
       * Yes, with the `notice.key` of the cohort that the person read. When they cannot enter now, or when the text changed (409), `current`
       * holds the cohort of now with the reason in `mine.refusal`, or the new `notice`
       */
      enter: (communityCuid: string, programCuid: string, cohortCuid: string, noticeKey: string): Promise<ApiReplaceResult<Cohort>> =>
        apiReplaceRequest(
          'post',
          cohortPath(communityCuid, programCuid, cohortCuid, COMMUNITY_PROGRAM_COHORT_ENTRY_API_PATH),
          cohortSchema,
          couldNot('enter the cohort'),
          { notice_key: noticeKey },
        ),
      leave: (communityCuid: string, programCuid: string, cohortCuid: string): Promise<ApiResult<void>> =>
        apiRequest(
          'delete',
          cohortPath(communityCuid, programCuid, cohortCuid, COMMUNITY_PROGRAM_COHORT_ENTRY_API_PATH),
          null,
          couldNot('leave the cohort'),
        ),
      /**
       * "No, thank you" to a kept place
       */
      decline: (communityCuid: string, programCuid: string, cohortCuid: string): Promise<ApiResult<void>> =>
        apiRequest(
          'post',
          cohortPath(communityCuid, programCuid, cohortCuid, COMMUNITY_PROGRAM_COHORT_PLACE_DECLINE_API_PATH),
          null,
          couldNot('say no to the place'),
        ),
      /**
       * A page of the people who are in it, by name; with `ended`, who left or was taken out, for its hosts. With `among`, only who of them is
       * in that list
       */
      people: (
        communityCuid: string,
        programCuid: string,
        cohortCuid: string,
        state: 'in' | 'ended',
        limit: number,
        offset: number,
        among?: string[],
      ): Promise<ApiResult<Paginated<CohortPerson>>> =>
        apiPageRequest(
          `${cohortPath(communityCuid, programCuid, cohortCuid, COMMUNITY_PROGRAM_COHORT_PEOPLE_API_PATH)}?state=${state}&limit=${limit}&offset=${offset}${amongQuery(among)}`,
          cohortPersonSchema,
          couldNot('load the people of the cohort'),
        ),
      /**
       * A page of the kept places, by name, for who runs the cohort
       */
      places: (
        communityCuid: string,
        programCuid: string,
        cohortCuid: string,
        limit: number,
        offset: number,
        among?: string[],
      ): Promise<ApiResult<Paginated<CohortPlace>>> =>
        apiPageRequest(
          `${cohortPath(communityCuid, programCuid, cohortCuid, COMMUNITY_PROGRAM_COHORT_PEOPLE_API_PATH)}?state=kept&limit=${limit}&offset=${offset}${amongQuery(among)}`,
          cohortPlaceSchema,
          couldNot('load the kept places'),
        ),
      /**
       * A place for each of these members, or for nobody
       */
      keepPlaces: (communityCuid: string, programCuid: string, cohortCuid: string, people: string[]): Promise<ApiResult<Cohort>> =>
        apiRequest(
          'post',
          cohortPath(communityCuid, programCuid, cohortCuid, COMMUNITY_PROGRAM_COHORT_PLACES_API_PATH),
          cohortSchema,
          couldNot('keep the places'),
          { people },
        ),
      takePlaceBack: (communityCuid: string, programCuid: string, cohortCuid: string, userCuid: string): Promise<ApiResult<void>> =>
        apiRequest(
          'delete',
          `${cohortPath(communityCuid, programCuid, cohortCuid, COMMUNITY_PROGRAM_COHORT_PLACES_API_PATH)}/${encodeURIComponent(userCuid)}`,
          null,
          couldNot('take the place back'),
        ),
      /**
       * The person loses the access at once, and enters again only with a kept place
       */
      takeOut: (communityCuid: string, programCuid: string, cohortCuid: string, userCuid: string): Promise<ApiResult<void>> =>
        apiRequest(
          'delete',
          `${cohortPath(communityCuid, programCuid, cohortCuid, COMMUNITY_PROGRAM_COHORT_PEOPLE_API_PATH)}/${encodeURIComponent(userCuid)}`,
          null,
          couldNot('take this person out'),
        ),
    },
    /**
     * The programs of the community (#1861, ADR 0085): the members read them, the people who manage the spaces write them
     */
    programs: {
      /**
       * A page of the programs in their order, without their steps: the published ones for a member, all of them for the
       * people who write them
       */
      list: (communityCuid: string, limit: number, offset: number): Promise<ApiResult<Paginated<Program>>> =>
        apiPageRequest(
          `${communityPath(COMMUNITY_PROGRAMS_API_PATH, communityCuid)}?limit=${limit}&offset=${offset}`,
          programSchema,
          couldNot('load the programs'),
        ),
      /**
       * The program with its path, as the current user gets it
       */
      get: (communityCuid: string, programCuid: string): Promise<ApiResult<Program>> =>
        apiRequest('get', programPath(communityCuid, programCuid), programSchema, couldNot('load the program')),
      /**
       * Create a draft at the end of the list
       */
      create: (communityCuid: string, input: ProgramInput): Promise<ApiResult<Program>> =>
        apiRequest('post', communityPath(COMMUNITY_PROGRAMS_API_PATH, communityCuid), programSchema, couldNot('create the program'), input),
      /**
       * Make a draft from a course (#1865): a stage for each section, a step for each lesson
       */
      fromCourse: (communityCuid: string, courseCuid: string): Promise<ApiResult<Program>> =>
        apiRequest(
          'post',
          apiPath(COMMUNITY_PROGRAM_FROM_COURSE_API_PATH, {
            [SPACE_API_PARAM_COMMUNITY]: communityCuid,
            [COMMUNITY_API_PARAM_COURSE]: courseCuid,
          }),
          programSchema,
          couldNot('make a program from this course'),
        ),
      /**
       * Change the fields. With `expected_version`, a program that another person changed meanwhile is refused (409), and
       * `current` holds the program of now with its path
       */
      update: (communityCuid: string, programCuid: string, input: ProgramChanges): Promise<ApiReplaceResult<Program>> =>
        apiReplaceRequest('patch', programPath(communityCuid, programCuid), programSchema, couldNot('save the program'), input),
      /**
       * Replace the whole path. The refusal of a step keeps its place (`stages.0.steps.3.target`). `expected_version` as in
       * `update`
       */
      savePath: (communityCuid: string, programCuid: string, input: ProgramPathInput): Promise<ApiReplaceResult<Program>> =>
        apiReplaceRequest(
          'put',
          programPath(communityCuid, programCuid, COMMUNITY_PROGRAM_PATH_API_PATH),
          programSchema,
          couldNot('save the path of the program'),
          input,
        ),
      /**
       * Show the program to the members. A program that misses something is refused (422), with a line for each thing. With
       * `expected_version`, only that version is published: a 409 has the program of now in `current`
       */
      publish: (
        communityCuid: string,
        programCuid: string,
        input: Pick<ProgramChanges, 'expected_version'>,
      ): Promise<ApiReplaceResult<Program>> =>
        apiReplaceRequest(
          'post',
          programPath(communityCuid, programCuid, COMMUNITY_PROGRAM_PUBLISH_API_PATH),
          programSchema,
          couldNot('publish the program'),
          input,
        ),
      /**
       * Take a published program back to draft (#1863): the members no longer see it
       */
      unpublish: (communityCuid: string, programCuid: string): Promise<ApiResult<Program>> =>
        apiRequest(
          'post',
          programPath(communityCuid, programCuid, COMMUNITY_PROGRAM_UNPUBLISH_API_PATH),
          programSchema,
          couldNot('take the program back to draft'),
        ),
      /**
       * Archive a published program (#1868): nobody new can start it, and the people who started it go on
       */
      archive: (communityCuid: string, programCuid: string): Promise<ApiResult<Program>> =>
        apiRequest(
          'post',
          programPath(communityCuid, programCuid, COMMUNITY_PROGRAM_ARCHIVE_API_PATH),
          programSchema,
          couldNot('archive the program'),
        ),
      /**
       * The order of the catalog (#1868): every program that is not archived, exactly once
       */
      reorder: (communityCuid: string, programs: string[]): Promise<ApiResult<void>> =>
        apiRequest('post', communityPath(COMMUNITY_PROGRAMS_REORDER_API_PATH, communityCuid), null, couldNot('change the order'), {
          programs,
        }),
      /**
       * What the managers should know before people start the program (#1867). It is about the version that is saved
       */
      check: (communityCuid: string, programCuid: string): Promise<ApiResult<ProgramCheckLine[]>> =>
        apiRequest(
          'get',
          programPath(communityCuid, programCuid, COMMUNITY_PROGRAM_CHECK_API_PATH),
          z.array(programCheckLineSchema),
          couldNot('check the program'),
        ),
      /**
       * What a program can point at, among what the current user reads (#1863). An empty text gives the courses and the
       * pages that changed last
       */
      findTargets: (communityCuid: string, search: string, signal?: AbortSignal): Promise<ApiResult<ProgramTargets>> =>
        apiRequest(
          'get',
          `${communityPath(COMMUNITY_PROGRAM_TARGETS_API_PATH, communityCuid)}?search=${encodeURIComponent(search)}`,
          programTargetsSchema,
          couldNot('search'),
          undefined,
          signal,
        ),
      /**
       * What is behind an address of the community: a page, a lesson, an event or a resource of a space, or the course or the
       * space itself. A 404 for what the current user cannot open
       */
      targetsAt: (communityCuid: string, at: ProgramTargetAddress, signal?: AbortSignal): Promise<ApiResult<ProgramTargets>> =>
        apiRequest(
          'get',
          `${communityPath(COMMUNITY_PROGRAM_TARGETS_AT_API_PATH, communityCuid)}?${new URLSearchParams(at).toString()}`,
          programTargetsSchema,
          couldNot('search'),
          undefined,
          signal,
        ),
      /**
       * A course with its sections and their lessons, in their order
       */
      targetCourse: (communityCuid: string, courseCuid: string, signal?: AbortSignal): Promise<ApiResult<ProgramTargetCourse>> =>
        apiRequest(
          'get',
          apiPath(COMMUNITY_PROGRAM_TARGET_COURSE_API_PATH, {
            [SPACE_API_PARAM_COMMUNITY]: communityCuid,
            [COMMUNITY_API_PARAM_COURSE]: courseCuid,
          }),
          programTargetCourseSchema,
          couldNot('load the lessons'),
          undefined,
          signal,
        ),
      remove: (communityCuid: string, programCuid: string): Promise<ApiResult<void>> =>
        apiRequest('delete', programPath(communityCuid, programCuid), null, couldNot('delete the program')),
      /**
       * The next six are about the progress of the current user (#1864). Start the program: a second start changes nothing
       */
      start: (communityCuid: string, programCuid: string): Promise<ApiResult<Program>> =>
        apiRequest(
          'put',
          programPath(communityCuid, programCuid, COMMUNITY_PROGRAM_ENROLMENT_API_PATH),
          programSchema,
          couldNot('start the program for you'),
        ),
      /**
       * Leave the program. With `forget`, the marks on its steps go too, not the lessons that are done
       */
      leave: (communityCuid: string, programCuid: string, forget: boolean): Promise<ApiResult<void>> =>
        apiRequest(
          'delete',
          programPath(communityCuid, programCuid, COMMUNITY_PROGRAM_ENROLMENT_API_PATH),
          null,
          couldNot('take you out of the program'),
          { forget },
        ),
      markStep: (communityCuid: string, programCuid: string, stepCuid: string): Promise<ApiResult<Program>> =>
        apiRequest('put', programStepMarkPath(communityCuid, programCuid, stepCuid), programSchema, couldNot('mark the step as done')),
      unmarkStep: (communityCuid: string, programCuid: string, stepCuid: string): Promise<ApiResult<Program>> =>
        apiRequest(
          'delete',
          programStepMarkPath(communityCuid, programCuid, stepCuid),
          programSchema,
          couldNot('mark the step as not done'),
        ),
      /**
       * "I know this already": mark every required step of the stage that is open. `metadata` holds the steps that this call marked, and
       * the lessons of the whole courses among them (#1865)
       */
      markStage: (
        communityCuid: string,
        programCuid: string,
        stageCuid: string,
      ): Promise<ApiResult<{ data: Program; metadata: { marked: string[]; marked_lessons: string[] } }>> =>
        apiRequestWith(
          'put',
          programStagePath(COMMUNITY_PROGRAM_STAGE_MARKS_API_PATH, communityCuid, programCuid, stageCuid),
          programSchema,
          z.object({ marked: z.array(z.string()), marked_lessons: z.array(z.string()) }),
          couldNot('mark the steps as done'),
        ),
      /**
       * Takes back what one call of `markStage` marked. Of a whole course, only these lessons
       */
      unmarkStage: (
        communityCuid: string,
        programCuid: string,
        stageCuid: string,
        { steps, lessons }: { steps: string[]; lessons: string[] },
      ): Promise<ApiResult<Program>> =>
        apiRequest(
          'delete',
          programStagePath(COMMUNITY_PROGRAM_STAGE_MARKS_API_PATH, communityCuid, programCuid, stageCuid),
          programSchema,
          couldNot('mark the steps as not done'),
          { steps, lessons },
        ),
      /**
       * "I have the result" of a stage (#1865): the word of the current user about it. It completes nothing
       */
      markResult: (communityCuid: string, programCuid: string, stageCuid: string): Promise<ApiResult<Program>> =>
        apiRequest(
          'put',
          programStagePath(COMMUNITY_PROGRAM_STAGE_RESULT_API_PATH, communityCuid, programCuid, stageCuid),
          programSchema,
          couldNot('mark the result'),
        ),
      unmarkResult: (communityCuid: string, programCuid: string, stageCuid: string): Promise<ApiResult<Program>> =>
        apiRequest(
          'delete',
          programStagePath(COMMUNITY_PROGRAM_STAGE_RESULT_API_PATH, communityCuid, programCuid, stageCuid),
          programSchema,
          couldNot('take the mark back'),
        ),
    },
    memberTags: {
      /**
       * The member tags of the community, by name (#1389, ADR 0060): every tag with its member count for the people who
       * manage the members, the tags of the members without a count for another member.
       */
      list: (communityCuid: string): Promise<ApiResult<MemberTag[]>> =>
        apiRequest(
          'get',
          communityPath(COMMUNITY_MEMBER_TAGS_API_PATH, communityCuid),
          z.array(memberTagSchema),
          couldNot('load the member tags'),
        ),
      create: (communityCuid: string, input: MemberTagForm): Promise<ApiResult<MemberTag>> =>
        apiRequest(
          'post',
          communityPath(COMMUNITY_MEMBER_TAGS_API_PATH, communityCuid),
          memberTagSchema,
          couldNot('create the tag'),
          input,
        ),
      update: (communityCuid: string, tagCuid: string, input: Partial<MemberTagForm>): Promise<ApiResult<MemberTag>> =>
        apiRequest('patch', memberTagPath(communityCuid, tagCuid), memberTagSchema, couldNot('save the tag'), input),
      remove: (communityCuid: string, tagCuid: string): Promise<ApiResult<void>> =>
        apiRequest('delete', memberTagPath(communityCuid, tagCuid), null, couldNot('delete the tag')),
      members: {
        /**
         * A page of the members who have the tag, by name (the people who manage the members only).
         */
        list: (communityCuid: string, tagCuid: string, limit: number, offset: number): Promise<ApiResult<Paginated<Author>>> =>
          apiPageRequest(
            `${memberTagPath(communityCuid, tagCuid, COMMUNITY_MEMBER_TAG_MEMBERS_API_PATH)}?limit=${limit}&offset=${offset}`,
            authorSchema,
            couldNot('load the members of the tag'),
          ),
        /**
         * Put the tag on a member, named by cuid or username. Twice changes nothing.
         */
        add: (communityCuid: string, tagCuid: string, input: MemberTagMemberInput): Promise<ApiResult<Author>> =>
          apiRequest(
            'post',
            memberTagPath(communityCuid, tagCuid, COMMUNITY_MEMBER_TAG_MEMBERS_API_PATH),
            authorSchema,
            couldNot('add the tag to the member'),
            input,
          ),
        remove: (communityCuid: string, tagCuid: string, memberCuid: string): Promise<ApiResult<void>> =>
          apiRequest(
            'delete',
            memberTagPath(communityCuid, tagCuid, COMMUNITY_MEMBER_TAG_MEMBER_API_PATH, memberCuid),
            null,
            couldNot('remove the tag from the member'),
          ),
      },
    },
    inviteLinks: {
      /**
       * The invite links of the community, newest first (#1391, ADR 0062): the owner and the admins only.
       */
      list: (communityCuid: string): Promise<ApiResult<InviteLink[]>> =>
        apiRequest(
          'get',
          communityPath(COMMUNITY_INVITE_LINKS_API_PATH, communityCuid),
          z.array(inviteLinkSchema),
          couldNot('load the invite links'),
        ),
      create: (communityCuid: string, input: InviteLinkForm): Promise<ApiResult<InviteLink>> =>
        apiRequest(
          'post',
          communityPath(COMMUNITY_INVITE_LINKS_API_PATH, communityCuid),
          inviteLinkSchema,
          couldNot('create the invite link'),
          input,
        ),
      show: (communityCuid: string, linkCuid: string): Promise<ApiResult<InviteLink>> =>
        apiRequest('get', inviteLinkPath(communityCuid, linkCuid), inviteLinkSchema, couldNot('load the invite link')),
      /**
       * Change the fields of the input only: the lists replace the old ones, null clears the end and the maximum
       */
      update: (communityCuid: string, linkCuid: string, input: InviteLinkUpdate): Promise<ApiResult<InviteLink>> =>
        apiRequest('patch', inviteLinkPath(communityCuid, linkCuid), inviteLinkSchema, couldNot('save the invite link'), input),
      remove: (communityCuid: string, linkCuid: string): Promise<ApiResult<void>> =>
        apiRequest('delete', inviteLinkPath(communityCuid, linkCuid), null, couldNot('delete the invite link')),
      /**
       * A page of who joined through the link, newest first
       */
      uses: (communityCuid: string, linkCuid: string, limit: number, offset: number): Promise<ApiResult<Paginated<InviteLinkUse>>> =>
        apiPageRequest(
          `${inviteLinkPath(communityCuid, linkCuid, COMMUNITY_INVITE_LINK_USES_API_PATH)}?limit=${limit}&offset=${offset}`,
          inviteLinkUseSchema,
          couldNot('load the people who joined with the link'),
        ),
    },
    accessGroups: {
      /**
       * The access groups of the community, by name, with their counts (#1241).
       */
      list: (communityCuid: string): Promise<ApiResult<AccessGroup[]>> =>
        apiRequest(
          'get',
          communityPath(COMMUNITY_ACCESS_GROUPS_API_PATH, communityCuid),
          z.array(accessGroupSchema),
          couldNot('load the access groups'),
        ),
      create: (communityCuid: string, input: AccessGroupForm): Promise<ApiResult<AccessGroup>> =>
        apiRequest(
          'post',
          communityPath(COMMUNITY_ACCESS_GROUPS_API_PATH, communityCuid),
          accessGroupSchema,
          couldNot('create the access group'),
          input,
        ),
      update: (communityCuid: string, groupCuid: string, input: Partial<AccessGroupForm>): Promise<ApiResult<AccessGroup>> =>
        apiRequest('patch', accessGroupPath(communityCuid, groupCuid), accessGroupSchema, couldNot('save the access group'), input),
      delete: (communityCuid: string, groupCuid: string): Promise<ApiResult<void>> =>
        apiRequest('delete', accessGroupPath(communityCuid, groupCuid), null, couldNot('delete the access group')),
      spaceGroups: {
        /**
         * The space groups that the group opens whole, in navigation order (#1422).
         */
        list: (communityCuid: string, groupCuid: string): Promise<ApiResult<AccessGroupSpaceGroup[]>> =>
          apiRequest(
            'get',
            accessGroupPath(communityCuid, groupCuid, COMMUNITY_ACCESS_GROUP_SPACE_GROUPS_API_PATH),
            z.array(accessGroupSpaceGroupSchema),
            couldNot('load the space groups'),
          ),
        /**
         * Replace the space groups that the group opens whole (#1422). An empty list removes them all.
         */
        set: (communityCuid: string, groupCuid: string, spaceGroupCuids: string[]): Promise<ApiResult<AccessGroupSpaceGroup[]>> =>
          apiRequest(
            'put',
            accessGroupPath(communityCuid, groupCuid, COMMUNITY_ACCESS_GROUP_SPACE_GROUPS_API_PATH),
            z.array(accessGroupSpaceGroupSchema),
            couldNot('save the space groups'),
            { space_groups: spaceGroupCuids },
          ),
      },
      rules: {
        /**
         * Replace the entitlement keys that give members the group (#1386, ADR 0047). An empty list removes every rule.
         */
        set: (communityCuid: string, groupCuid: string, entitlementKeys: string[]): Promise<ApiResult<{ entitlement_keys: string[] }>> =>
          apiRequest(
            'put',
            accessGroupPath(communityCuid, groupCuid, COMMUNITY_ACCESS_GROUP_RULES_API_PATH),
            z.object({ entitlement_keys: z.array(z.string()) }),
            couldNot('save the rules'),
            { entitlement_keys: entitlementKeys },
          ),
      },
      members: {
        /**
         * A page of the members of a group, by name, with the reasons of each one (#1241, #1452).
         */
        list: (
          communityCuid: string,
          groupCuid: string,
          limit: number,
          offset: number,
          endsBefore?: string | null,
        ): Promise<ApiResult<Paginated<AccessGroupMember>>> =>
          apiPageRequest(
            `${accessGroupPath(communityCuid, groupCuid, COMMUNITY_ACCESS_GROUP_MEMBERS_API_PATH)}?limit=${limit}&offset=${offset}${endsBefore ? `&ends_before=${encodeURIComponent(endsBefore)}` : ''}`,
            accessGroupMemberSchema,
            couldNot('load the members of the group'),
          ),
        /**
         * Add a member of the community, named by cuid, username or email (#1241). Adding twice changes nothing. By cuid
         * or username the answer is the member. By email the answer holds no member (204), whether a member of the
         * community has the address or not: `data` is then undefined.
         */
        add: (communityCuid: string, groupCuid: string, input: AccessGroupMemberInput): Promise<ApiResult<Author | undefined>> =>
          apiRequest(
            'post',
            accessGroupPath(communityCuid, groupCuid, COMMUNITY_ACCESS_GROUP_MEMBERS_API_PATH),
            authorSchema.optional(),
            couldNot('add the member'),
            input,
          ),
        /**
         * End the reasons that people gave (#1452). The member, with what stays, when they stay in the group; no `data` (204)
         * when they left it.
         */
        remove: (communityCuid: string, groupCuid: string, memberCuid: string): Promise<ApiResult<AccessGroupMember | undefined>> =>
          apiRequest(
            'delete',
            accessGroupPath(communityCuid, groupCuid, COMMUNITY_ACCESS_GROUP_MEMBER_API_PATH, memberCuid),
            accessGroupMemberSchema.optional(),
            couldNot('remove the member'),
          ),
      },
    },
    accessGrants: {
      /**
       * Change the end of one reason that a person gave (#1452); null takes it away
       */
      update: (communityCuid: string, grantCuid: string, input: { ends_at: string | null }): Promise<ApiResult<AccessGroupMember>> =>
        apiRequest(
          'patch',
          apiPath(COMMUNITY_ACCESS_GRANT_API_PATH, {
            [SPACE_API_PARAM_COMMUNITY]: communityCuid,
            [COMMUNITY_API_PARAM_ACCESS_GRANT]: grantCuid,
          }),
          accessGroupMemberSchema,
          couldNot('change the end of the access'),
          input,
        ),
    },
    reactions: {
      /**
       * Add the reaction of the member, or remove it. Returns the new summary.
       */
      toggle: (target: ReactionTarget, emoji: string): Promise<ApiResult<ReactionSummary>> =>
        apiRequest('post', reactionsPath(target), reactionSummarySchema, couldNot('save the reaction'), { emoji }),
      whoReacted: (target: ReactionTarget): Promise<ApiResult<WhoReacted>> =>
        apiRequest('get', reactionsPath(target), whoReactedSchema, couldNot('load the reactions')),
    },
  },
  inviteLinks: {
    /**
     * What an invite link opens, for the person who has it (#1391, ADR 0062): the community, the state, and why nobody can join
     * now (`is_full`, `joins_paused_until`). A link that does not work gives one error (404).
     */
    open: (token: string): Promise<ApiResult<InviteLinkOpening>> =>
      apiRequest('get', inviteLinkTokenPath(token), inviteLinkOpeningSchema, couldNot('open the invite link')),
    /**
     * Join the community of the link, as a member. Answers the community as a member sees it, whether the join hid the
     * person from the member lists (#1396), and the path of the page to open after the join (#1398).
     */
    join: async (token: string): Promise<ApiResult<CommunityJoin>> => {
      const result = await apiRequestWith(
        'post',
        inviteLinkTokenPath(token, INVITE_LINK_MEMBERSHIP_API_PATH),
        communitySchema,
        communityJoinMetadataSchema,
        couldNot('add you to the community'),
      );
      return result.ok
        ? { ok: true, message: result.message, data: { community: result.data.data, metadata: result.data.metadata } }
        : result;
    },
  },
  resources: {
    /**
     * A page of resources of a resources space, newest first, with the pagination metadata of the guide (ADR 0011)
     */
    list: (communityCuid: string, spaceCuid: string, limit: number, offset: number): Promise<ApiResult<Paginated<CommunityResource>>> =>
      apiPageRequest(
        `${resourcesPath(communityCuid, spaceCuid)}?limit=${limit}&offset=${offset}`,
        communityResourceSchema,
        couldNot('load the resources'),
      ),
    /**
     * One resource, with its captured Markdown (ADR 0018)
     */
    get: (communityCuid: string, spaceCuid: string, resourceCuid: string): Promise<ApiResult<CommunityResource>> =>
      apiRequest(
        'get',
        apiPath(COMMUNITY_SPACE_RESOURCE_API_PATH, {
          [SPACE_API_PARAM_COMMUNITY]: communityCuid,
          [SPACE_API_PARAM_SPACE]: spaceCuid,
          [SPACE_API_PARAM_RESOURCE]: resourceCuid,
        }),
        communityResourceSchema,
        couldNot('load the resource'),
      ),
    /**
     * Add a link to a resources space (ADR 0015). The answer comes at once, "pending": a queued job captures the page
     * (ADR 0018)
     */
    create: (
      communityCuid: string,
      spaceCuid: string,
      input: NewCommunityResource,
      key: TextKey,
    ): Promise<ApiTextResult<CommunityResource>> =>
      apiTextRequest(resourcesPath(communityCuid, spaceCuid), communityResourceSchema, couldNot('add the resource'), input, key),
    /**
     * Delete a resource with its comments, reactions and captured content (#324): the curator, or a moderator of
     * the space who ranks above the curator (#1394). A resource without a curator: a member who manages the spaces too
     */
    delete: (
      communityCuid: string,
      spaceCuid: string,
      resourceCuid: string,
      reason: Partial<ContentRemovalInput> = {},
    ): Promise<ApiResult<unknown>> =>
      apiRequest(
        'delete',
        apiPath(COMMUNITY_SPACE_RESOURCE_API_PATH, {
          [SPACE_API_PARAM_COMMUNITY]: communityCuid,
          [SPACE_API_PARAM_SPACE]: spaceCuid,
          [SPACE_API_PARAM_RESOURCE]: resourceCuid,
        }),
        null,
        couldNot('delete the resource'),
        bodyOrNone(reason),
      ),
    /**
     * Change the type or the level of a resource (#1246): the curator, or a member who manages the spaces
     */
    update: (
      communityCuid: string,
      spaceCuid: string,
      resourceCuid: string,
      input: CommunityResourceChanges,
    ): Promise<ApiResult<CommunityResource>> =>
      apiRequest(
        'patch',
        apiPath(COMMUNITY_SPACE_RESOURCE_API_PATH, {
          [SPACE_API_PARAM_COMMUNITY]: communityCuid,
          [SPACE_API_PARAM_SPACE]: spaceCuid,
          [SPACE_API_PARAM_RESOURCE]: resourceCuid,
        }),
        communityResourceSchema,
        couldNot('save the resource'),
        input,
      ),
    /**
     * Start the capture of a resource again (ADR 0018): the curator, or a member who manages the spaces
     */
    capture: (communityCuid: string, spaceCuid: string, resourceCuid: string): Promise<ApiResult<CommunityResource>> =>
      apiRequest(
        'post',
        apiPath(COMMUNITY_SPACE_RESOURCE_CAPTURE_API_PATH, {
          [SPACE_API_PARAM_COMMUNITY]: communityCuid,
          [SPACE_API_PARAM_SPACE]: spaceCuid,
          [SPACE_API_PARAM_RESOURCE]: resourceCuid,
        }),
        communityResourceSchema,
        couldNot('start the capture'),
      ),
  },
  users: {
    /**
     * Replace the avatar of the current user (multipart, #109). Returns the URL of the new avatar.
     */
    updateAvatar: async (file: File): Promise<ApiResult<string | null>> => {
      const body = new FormData();
      body.append('file', file);
      const result = await apiRequest('post', USER_AVATAR_API_PATH, avatarResponseSchema, couldNot('save the picture'), body);
      return result.ok ? { ok: true, message: result.message, data: result.data.avatar_url } : result;
    },
    /**
     * Remove the avatar of the current user (#109): the initials show again.
     */
    deleteAvatar: (): Promise<ApiResult<unknown>> => apiRequest('delete', USER_AVATAR_API_PATH, null, couldNot('remove the picture')),
    /**
     * Show or hide when the current user is online (#1187, ADR 0027)
     */
    /**
     * The emoji that the current member reacts with most (#1204): the "Frequently used" row of the picker
     */
    frequentEmoji: (): Promise<ApiResult<string[]>> =>
      apiRequest('get', USER_FREQUENT_EMOJI_API_PATH, z.array(reactionEmojiSchema), couldNot('load your frequently used emoji')),
    /**
     * The members the current user blocked (#1186): they cannot write to each other
     */
    blocks: {
      list: (): Promise<ApiResult<Author[]>> =>
        apiRequest('get', USER_BLOCKS_API_PATH, z.array(authorSchema), couldNot('load the blocked members')),
      block: (userCuid: string): Promise<ApiResult<unknown>> =>
        apiRequest('put', `${USER_BLOCKS_API_PATH}/${encodeURIComponent(userCuid)}`, null, couldNot('block the member')),
      unblock: (userCuid: string): Promise<ApiResult<unknown>> =>
        apiRequest('delete', `${USER_BLOCKS_API_PATH}/${encodeURIComponent(userCuid)}`, null, couldNot('unblock the member')),
    },
    /**
     * The open "Getting started" cards of the current member (#1398), the newest join first. Only the first one has its steps
     */
    gettingStarted: (): Promise<ApiResult<GettingStarted[]>> =>
      apiRequest('get', USER_GETTING_STARTED_API_PATH, z.array(gettingStartedSchema), couldNot('load the first steps')),
    /**
     * "Your events" of the current member (#1515): the events that they answered Yes or Replay only and the ones they host,
     * in all their communities. `upcoming`: their drafts first, then the next start first. `past`: the newest start
     * first. Each event carries its space and its community. No description in a list.
     */
    events: {
      list: (scope: EventScope, limit: number = EVENTS_PER_PAGE, offset = 0): Promise<ApiResult<Paginated<SpaceEvent>>> =>
        apiPageRequest(
          `${USER_EVENTS_API_PATH}?${new URLSearchParams({ scope, limit: String(limit), offset: String(offset) }).toString()}`,
          eventSchema,
          couldNot('load your events'),
        ),
    },
    /**
     * The programs that the current member started, in all their communities (#1868): the ones that run first, then the
     * completed ones, and in each part the last activity first
     */
    programs: {
      list: (offset: number, limit: number = USER_PROGRAMS_PER_PAGE): Promise<ApiResult<Paginated<UserProgram>>> =>
        apiPageRequest(`${USER_PROGRAMS_API_PATH}?limit=${limit}&offset=${offset}`, userProgramSchema, couldNot('load your programs')),
    },
    /**
     * The cohorts that the current user is in or hosts, and the kept places without an answer, in all their communities (#2063): the ones that
     * are over last, and in each part the one that starts first
     */
    cohorts: {
      list: (offset: number, limit: number): Promise<ApiResult<Paginated<UserCohort>>> =>
        apiPageRequest(`${USER_COHORTS_API_PATH}?limit=${limit}&offset=${offset}`, userCohortSchema, couldNot('load your cohorts')),
    },
    /**
     * The events where the current member said yes to a recording (#1941), newest first, also in a community that they left. `takeOut`
     * takes them out of all recordings and of the replay of one event, and gives what is true then. A second time gives the same. `ask` tells
     * the people who run the event that they are in the replay and did not agree
     */
    recordings: {
      list: (offset: number, limit = 20): Promise<ApiResult<Paginated<UserRecording>>> =>
        apiPageRequest(
          `${USER_RECORDINGS_API_PATH}?limit=${limit}&offset=${offset}`,
          userRecordingSchema,
          couldNot('load your recordings'),
        ),
      takeOut: (eventCuid: string): Promise<ApiResult<UserRecording>> =>
        apiRequest(
          'delete',
          apiPath(USER_RECORDING_API_PATH, { [SPACE_API_PARAM_EVENT]: eventCuid }),
          userRecordingSchema,
          couldNot('take you out'),
        ),
      ask: (eventCuid: string, input: { at_ms?: number; sentence?: string }): Promise<ApiResult<UserRecording>> =>
        apiRequest(
          'post',
          apiPath(USER_RECORDING_REQUESTS_API_PATH, { [SPACE_API_PARAM_EVENT]: eventCuid }),
          userRecordingSchema,
          couldNot('tell the host'),
          input,
        ),
    },
    /**
     * The reports that the current member sent, in all their communities, newest first (#1394)
     */
    reports: {
      list: (limit: number, offset: number): Promise<ApiResult<Paginated<Report>>> =>
        apiPageRequest(`${USER_REPORTS_API_PATH}?limit=${limit}&offset=${offset}`, reportSchema, couldNot('load your reports')),
    },
    /**
     * The decisions of the teams about the content or the membership of the current member, newest first (#1394)
     */
    moderationDecisions: {
      list: (limit: number, offset: number): Promise<ApiResult<Paginated<ModerationDecision>>> =>
        apiPageRequest(
          `${USER_MODERATION_DECISIONS_API_PATH}?limit=${limit}&offset=${offset}`,
          moderationDecisionSchema,
          couldNot('load the decisions'),
        ),
    },
    /**
     * The provider accounts that the current member connected (#1385). The sign-in itself is a browser flow
     */
    identities: {
      remove: (identityCuid: string): Promise<ApiResult<unknown>> =>
        apiRequest('delete', `${USER_IDENTITIES_API_PATH}/${encodeURIComponent(identityCuid)}`, null, couldNot('disconnect the account')),
    },
    /**
     * Set the time zone of the current member (#1476, ADR 0048): an IANA name like `Europe/Brussels`, or `UTC`. Only the member
     * sets it: the app calls this after a click, or one time when the account has no zone. Answers with the own account.
     */
    setTimeZone: (timeZone: string): Promise<ApiResult<OwnAccountSettings>> =>
      apiRequest('put', USER_TIME_ZONE_API_PATH, ownAccountSettingsSchema, couldNot('save your time zone'), { time_zone: timeZone }),
    /**
     * Show or hide the pop-ups of the app for the current member (#1476). Answers with the own account.
     */
    setNotificationPopups: (popups: boolean): Promise<ApiResult<OwnAccountSettings>> =>
      apiRequest('put', USER_NOTIFICATION_SETTINGS_API_PATH, ownAccountSettingsSchema, couldNot('save the pop-up choice'), { popups }),
    updateOnlineStatus: (show: boolean): Promise<ApiResult<unknown>> =>
      apiRequest('patch', USER_ONLINE_STATUS_API_PATH, null, couldNot('save this choice'), { show_online_status: show }),
    /**
     * Show or hide the current member in the member list of their communities (#1466). The team of a community is always
     * in its list, and the managers see everyone.
     */
    updateMemberListVisibility: (show: boolean): Promise<ApiResult<unknown>> =>
      apiRequest('patch', USER_MEMBER_LIST_API_PATH, null, couldNot('save this choice'), {
        show_in_member_list: show,
      }),
    /**
     * Whether the current user can take this username
     */
    isUsernameAvailable: (input: IsUsernameAvailableRequest, signal?: AbortSignal): Promise<ApiResult<{ isUsernameAvailable: boolean }>> =>
      apiRequest('post', USERS_API_IS_USERNAME_AVAILABLE_PATH, usernameAvailabilitySchema, couldNot('check the username'), input, signal),
  },
  /**
   * The notifications of the current member, in every community (#1484, ADR 0042). The server holds the count: the client
   * never computes it.
   */
  notifications: {
    /**
     * A page of the "Needs you" notifications, newest news first. `older`: the ones that are older than 14 days.
     */
    list: (input: { limit?: number; offset?: number; older?: boolean } = {}, signal?: AbortSignal) => listNotifications(input, 1, signal),
    /**
     * A page of "Following" (level 2): the last 14 days, newest news first, never counted by the bell (#1497)
     */
    listFollowing: (input: { limit?: number; offset?: number } = {}, signal?: AbortSignal) => listNotifications(input, 2, signal),
    /**
     * "I am caught up": every open line of "Following" is read, in every community or in the one given. It never touches
     * "Needs you" (#1497).
     */
    caughtUp: (communityCuid?: string): Promise<ApiResult<{ marked: number }>> =>
      apiRequest(
        'post',
        NOTIFICATIONS_CAUGHT_UP_API_PATH,
        z.object({ marked: z.number().int() }),
        couldNot('clear the list'),
        communityCuid === undefined ? {} : { community: communityCuid },
      ),
    /**
     * The email status of the member (#1478): whether the notification emails to the address stopped after a report of the
     * mail provider, why and since when, and the state of each notification email group
     */
    emailStatus: (signal?: AbortSignal): Promise<ApiResult<EmailStatus>> =>
      apiRequest('get', NOTIFICATIONS_EMAIL_STATUS_API_PATH, emailStatusSchema, couldNot('load your email status'), undefined, signal),
    /**
     * "Try this address again" (#1478): the notification emails go again. Once an hour: a second call answers 429
     */
    tryAddressAgain: (): Promise<ApiResult<EmailStatus>> =>
      apiRequest('delete', NOTIFICATIONS_EMAIL_SUPPRESSION_API_PATH, emailStatusSchema, couldNot('turn your email on again')),
    /**
     * The settings of the notification email of the member (#1393), for every community
     */
    emailSettings: (signal?: AbortSignal): Promise<ApiResult<NotificationEmailSettings>> =>
      apiRequest(
        'get',
        NOTIFICATIONS_EMAIL_SETTINGS_API_PATH,
        notificationEmailSettingsSchema,
        couldNot('load your email settings'),
        undefined,
        signal,
      ),
    /**
     * Change the settings of the notification email: what is not given does not change (#1393)
     */
    updateEmailSettings: (change: NotificationEmailSettingsChange): Promise<ApiResult<NotificationEmailSettings>> =>
      apiRequest(
        'patch',
        NOTIFICATIONS_EMAIL_SETTINGS_API_PATH,
        notificationEmailSettingsSchema,
        couldNot('save your email settings'),
        change,
      ),
    /**
     * "Pause all email" (#1393): from now, for two weeks or one month. The pause ends by itself
     */
    pauseEmail: (duration: NotificationEmailPause): Promise<ApiResult<NotificationEmailSettings>> =>
      apiRequest('put', NOTIFICATIONS_EMAIL_PAUSE_API_PATH, notificationEmailSettingsSchema, couldNot('pause your email'), { duration }),
    /**
     * "End the pause" (#1393)
     */
    endEmailPause: (): Promise<ApiResult<NotificationEmailSettings>> =>
      apiRequest('delete', NOTIFICATIONS_EMAIL_PAUSE_API_PATH, notificationEmailSettingsSchema, couldNot('end the pause of your email')),
    /**
     * "Stop all email from this community" (#1393), for the current member. Members of the community only
     */
    stopCommunityEmail: (communityCuid: string): Promise<ApiResult<NotificationEmailSettings>> =>
      apiRequest(
        'put',
        communityPath(COMMUNITY_EMAIL_STOP_API_PATH, communityCuid),
        notificationEmailSettingsSchema,
        couldNot('stop the email of the community'),
      ),
    /**
     * "Turn on again" (#1393): the email of a community that the member stopped
     */
    turnOnCommunityEmail: (communityCuid: string): Promise<ApiResult<NotificationEmailSettings>> =>
      apiRequest(
        'delete',
        communityPath(COMMUNITY_EMAIL_STOP_API_PATH, communityCuid),
        notificationEmailSettingsSchema,
        couldNot('turn on the email of the community'),
      ),
    /**
     * The number of the bell: the notifications that the member did not see, 14 days old at most
     */
    count: (): Promise<ApiResult<{ count: number; messages: number }>> =>
      apiRequest(
        'get',
        NOTIFICATIONS_COUNT_API_PATH,
        // `messages`: the conversations with new messages, in every community (#1476). The tab title adds it to the bell number
        z.object({ count: z.number().int(), messages: z.number().int().default(0) }),
        couldNot('load the notification count'),
      ),
    /**
     * What the member missed in a community since a date, for the "Catch up" card (#1476): at most 5 lines and whether more
     * exists. Members of the community only. There is no count of missed things.
     */
    catchUp: (communityCuid: string, since: string, signal?: AbortSignal): Promise<ApiResult<CatchUp>> =>
      apiRequest(
        'get',
        `${communityPath(COMMUNITY_CATCH_UP_API_PATH, communityCuid)}?${new URLSearchParams({ since }).toString()}`,
        catchUpSchema,
        couldNot('load the catch-up'),
        undefined,
        signal,
      ),
    /**
     * The member visited a space (#1476): the dot of the navigation goes. The web app does not need it: the server writes the
     * visit when a page of the space opens.
     */
    visitSpace: (communityCuid: string, spaceCuid: string): Promise<ApiResult<undefined>> =>
      apiRequest(
        'put',
        apiPath(COMMUNITY_SPACE_VISIT_API_PATH, { [SPACE_API_PARAM_COMMUNITY]: communityCuid, [SPACE_API_PARAM_SPACE]: spaceCuid }),
        null,
        couldNot('save the visit'),
      ),
    /**
     * The lines were on screen. `asOf`: by cuid, the `updated_at` of the line that was on screen. A line that changed after it
     * (a new reply joined it) stays new
     */
    seen: (notificationCuids: string[], asOf?: Record<string, string>): Promise<ApiResult<undefined>> =>
      apiOwnRequest('post', NOTIFICATIONS_SEEN_API_PATH, couldNot('save your place'), {
        notification_cuids: notificationCuids,
        as_of: asOf,
      }),
    /**
     * The line was opened or marked "Done"
     */
    read: (notificationCuid: string): Promise<ApiResult<Notification>> =>
      apiRequest(
        'put',
        apiPath(NOTIFICATION_READ_API_PATH, { [NOTIFICATION_API_PARAM_NOTIFICATION]: notificationCuid }),
        notificationSchema,
        couldNot('mark the notification as done'),
      ),
    /**
     * Undo "Done". A newer notification about the same thing makes it fail with status 422.
     */
    unread: (notificationCuid: string): Promise<ApiResult<Notification>> =>
      apiRequest(
        'post',
        apiPath(NOTIFICATION_UNREAD_API_PATH, { [NOTIFICATION_API_PARAM_NOTIFICATION]: notificationCuid }),
        notificationSchema,
        couldNot('undo this'),
      ),
  },
  /**
   * The follow state of a thread for the current member, and the actions "Follow", "Stop following", "Mute this thread" and its undo
   * (#1497, #1509: the undo gives back the exact state before the mute). A thread is a post or a first-level chat message.
   */
  threads: {
    getPost: (communityCuid: string, spaceCuid: string, postCuid: string): Promise<ApiResult<ThreadFollow>> =>
      apiRequest(
        'get',
        postsPath(communityCuid, spaceCuid, postCuid, COMMUNITY_SPACE_POST_FOLLOW_API_PATH),
        threadFollowSchema,
        FOLLOW_FAILURE,
      ),
    followPost: (communityCuid: string, spaceCuid: string, postCuid: string): Promise<ApiResult<ThreadFollow>> =>
      apiRequest(
        'put',
        postsPath(communityCuid, spaceCuid, postCuid, COMMUNITY_SPACE_POST_FOLLOW_API_PATH),
        threadFollowSchema,
        FOLLOW_FAILURE,
      ),
    stopPost: (communityCuid: string, spaceCuid: string, postCuid: string): Promise<ApiResult<ThreadFollow>> =>
      apiRequest(
        'delete',
        postsPath(communityCuid, spaceCuid, postCuid, COMMUNITY_SPACE_POST_FOLLOW_API_PATH),
        threadFollowSchema,
        FOLLOW_FAILURE,
      ),
    mutePost: (communityCuid: string, spaceCuid: string, postCuid: string): Promise<ApiResult<ThreadFollow>> =>
      apiRequest(
        'put',
        postsPath(communityCuid, spaceCuid, postCuid, COMMUNITY_SPACE_POST_MUTE_API_PATH),
        threadFollowSchema,
        FOLLOW_FAILURE,
      ),
    unmutePost: (communityCuid: string, spaceCuid: string, postCuid: string): Promise<ApiResult<ThreadFollow>> =>
      apiRequest(
        'delete',
        postsPath(communityCuid, spaceCuid, postCuid, COMMUNITY_SPACE_POST_MUTE_API_PATH),
        threadFollowSchema,
        FOLLOW_FAILURE,
      ),
    getMessage: (communityCuid: string, spaceCuid: string, messageCuid: string): Promise<ApiResult<ThreadFollow>> =>
      apiRequest(
        'get',
        messagesPath(communityCuid, spaceCuid, messageCuid, COMMUNITY_SPACE_MESSAGE_FOLLOW_API_PATH),
        threadFollowSchema,
        FOLLOW_FAILURE,
      ),
    followMessage: (communityCuid: string, spaceCuid: string, messageCuid: string): Promise<ApiResult<ThreadFollow>> =>
      apiRequest(
        'put',
        messagesPath(communityCuid, spaceCuid, messageCuid, COMMUNITY_SPACE_MESSAGE_FOLLOW_API_PATH),
        threadFollowSchema,
        FOLLOW_FAILURE,
      ),
    stopMessage: (communityCuid: string, spaceCuid: string, messageCuid: string): Promise<ApiResult<ThreadFollow>> =>
      apiRequest(
        'delete',
        messagesPath(communityCuid, spaceCuid, messageCuid, COMMUNITY_SPACE_MESSAGE_FOLLOW_API_PATH),
        threadFollowSchema,
        FOLLOW_FAILURE,
      ),
    muteMessage: (communityCuid: string, spaceCuid: string, messageCuid: string): Promise<ApiResult<ThreadFollow>> =>
      apiRequest(
        'put',
        messagesPath(communityCuid, spaceCuid, messageCuid, COMMUNITY_SPACE_MESSAGE_MUTE_API_PATH),
        threadFollowSchema,
        FOLLOW_FAILURE,
      ),
    unmuteMessage: (communityCuid: string, spaceCuid: string, messageCuid: string): Promise<ApiResult<ThreadFollow>> =>
      apiRequest(
        'delete',
        messagesPath(communityCuid, spaceCuid, messageCuid, COMMUNITY_SPACE_MESSAGE_MUTE_API_PATH),
        threadFollowSchema,
        FOLLOW_FAILURE,
      ),
  },
  /**
   * The level of the current member for the spaces: Everything, Only what is for me, Muted (#1497)
   */
  notificationLevels: {
    /**
     * The levels for every space of a community that the member can view, in the order of the navigation
     */
    forCommunity: (communityCuid: string): Promise<ApiResult<CommunitySpaceLevel[]>> =>
      apiRequest(
        'get',
        communityPath(COMMUNITY_NOTIFICATION_LEVELS_API_PATH, communityCuid),
        z.array(communitySpaceLevelSchema),
        couldNot('load the notification levels'),
      ),
    get: (communityCuid: string, spaceCuid: string): Promise<ApiResult<SpaceLevel>> =>
      apiRequest('get', spaceLevelPath(communityCuid, spaceCuid), spaceLevelSchema, couldNot('load the notification level')),
    set: (communityCuid: string, spaceCuid: string, level: SpaceNotificationLevel): Promise<ApiResult<SpaceLevel>> =>
      apiRequest('put', spaceLevelPath(communityCuid, spaceCuid), spaceLevelSchema, couldNot('save the notification level'), { level }),
    /**
     * Forget the choice: the default of the space applies again
     */
    reset: (communityCuid: string, spaceCuid: string): Promise<ApiResult<SpaceLevel>> =>
      apiRequest('delete', spaceLevelPath(communityCuid, spaceCuid), spaceLevelSchema, couldNot('reset the notification level')),
  },
  markdown: {
    /**
     * Render Markdown with the server renderer, so the preview equals the published content
     */
    preview: async (
      markdown: string,
      signal?: AbortSignal,
      communityCuid?: string,
      options?: {
        /**
         * False: a video link stays a link, as in the text of a lock screen (#1421). Absent: the players of every other text
         */
        videos?: boolean;
      },
    ): Promise<string | null> => {
      const result = await apiRequest(
        'post',
        MARKDOWN_PREVIEW_API_PATH,
        htmlSchema,
        couldNot('show the preview'),
        {
          markdown,
          community_cuid: communityCuid ?? null,
          ...(options?.videos === undefined ? {} : { videos: options.videos }),
        },
        signal,
      );
      return result.ok ? result.data.html : null;
    },
  },
  features: {
    /**
     * The features of the instance (#1908): everybody can read them. A feature that is not in the list has no routes there
     */
    list: (): Promise<ApiResult<InstanceFeatures>> =>
      apiRequest('get', FEATURES_API_PATH, instanceFeaturesSchema, couldNot('load the features of this instance')),
  },
};
