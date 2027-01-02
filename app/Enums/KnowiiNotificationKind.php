<?php

namespace App\Enums;

/**
 * The kinds of notifications (#1474, ADR 0042). Each kind has one level, and the level gives the channel: a later kind
 * adds a case here, never a rule of its own. The kinds of level 0 ("Account") and 1 ("Needs you") show in the bell and in
 * the list.
 */
enum KnowiiNotificationKind: string
{
    // A first-level comment on my post
    case PostComment = 'post_comment';
    // A reply to my comment
    case CommentReply = 'comment_reply';
    // A mention in a post, a comment or a chat message
    case Mention = 'mention';
    // A new comment in a post thread that the member follows (#1475)
    case ThreadComment = 'thread_comment';
    // A new reply in a chat thread that the member follows (#1475)
    case ThreadReply = 'thread_reply';
    // A new post in a discussion space where the member chose "Everything" (or the space sends to everyone) (#1475)
    case SpacePost = 'space_post';
    // New messages in a chat space where the member chose "Everything" (#1475)
    case SpaceChat = 'space_chat';
    // A new lesson in a course that the member started (#1475)
    case LessonNew = 'lesson_new';
    // A new event in an events space where the member is at "Everything" (#1513, ADR 0053)
    case EventNew = 'event_new';
    // A first-level comment on an event that the member hosts (#1516, ADR 0053)
    case EventComment = 'event_comment';
    // A first-level comment on a lesson or a page that the member wrote, or that the member answers for as the owner of the
    // community (#1440, ADR 0097)
    case LessonComment = 'lesson_comment';
    // An event that the member answered Yes or Replay only moved, changed its place or meeting address, was cancelled or
    // is back on (#1482, ADR 0080, kind 26)
    case EventChanged = 'event_changed';
    // An event that the member answered Yes starts in 24 hours (kind 27)
    case EventReminder24h = 'event_reminder_24h';
    // An event that the member answered Yes starts in 1 hour (kind 28)
    case EventReminder1h = 'event_reminder_1h';
    // The replay of an event that the member answered Replay only is ready (kind 29, level 1)
    case EventReplay = 'event_replay';
    // The replay of an event that the member answered Yes is ready (kind 29, level 2)
    case EventReplayYes = 'event_replay_yes';
    // The team of a community removed content of the person, or the person from the community (#1480, ADR 0081, kind 21)
    case ModerationDecision = 'moderation_decision';
    // The case of a report that the person sent is closed: the result (#1480, ADR 0081, kind 21)
    case ReportResult = 'report_result';
    // A new report opened a moderation case that the person may decide on, or joined it (#1480, ADR 0081, kind 20)
    case ReportNew = 'report_new';
    // The storage of a community that the person manages is nearly full or full (#1909, ADR 0089)
    case Storage = 'storage';
    // The access of the person to a group ends in some days (#1452, ADR 0088, kind 16)
    case AccessEndsSoon = 'access_ends_soon';
    // The access of the person to a group ended at its date (#1452, ADR 0088, kind 17)
    case AccessEnded = 'access_ended';
    // A community that the person manages is nearly full or full: the number of members of its plan (#1910, ADR 0090)
    case MemberPlaces = 'member_places';
    // The question of the owner to a member about a new owner ended without an answer (#1910, ADR 0035)
    case OwnershipUnanswered = 'ownership_unanswered';
    // The person said yes, and is the owner of the community now (#1910, ADR 0035)
    case OwnershipReceived = 'ownership_received';
    // The film of a recorded session is ready to check, or there is none: for the people who run the event (#1940)
    case EventRecording = 'event_recording';
    // The film that the person went out of is deleted (#1941, ADR 0104): it could not be made again without them
    case ReplayGone = 'replay_gone';
    // The people who run the event, or the operator, took the person out of its replay (#1941)
    case ReplayOut = 'replay_out';
    // A place in a cohort is kept for the person (#2064, ADR 0108)
    case CohortPlace = 'cohort_place';
    // A host came after the person entered the cohort: they read what the person did in the program (#2064). No choice turns it off
    case CohortHost = 'cohort_host';
    // A host took the person out of the cohort (#2064)
    case CohortTakenOut = 'cohort_taken_out';

    /**
     * 0 Account, 1 Needs you, 2 Following, 3 Around you (design 2.1).
     */
    final public function level(): int
    {
        return match ($this) {
            self::ModerationDecision, self::ReportResult, self::Storage, self::ReplayGone, self::ReplayOut => 0,
            self::PostComment, self::CommentReply, self::Mention, self::EventComment, self::LessonComment, self::EventChanged, self::EventReminder24h, self::EventReminder1h, self::EventReplay, self::ReportNew, self::AccessEndsSoon, self::AccessEnded, self::MemberPlaces, self::OwnershipUnanswered, self::OwnershipReceived, self::EventRecording,
            self::CohortPlace, self::CohortHost, self::CohortTakenOut => 1,
            self::ThreadComment, self::ThreadReply, self::SpacePost, self::SpaceChat, self::LessonNew, self::EventNew, self::EventReplayYes => 2,
        };
    }

    /**
     * The group of notification emails (KnowiiNotificationEmailGroup, #1478, ADR 0054) of a kind, or null for a kind that is
     * never mailed. A kind is mailed only when it is mapped here: its lines then make the account wait for the email of the
     * group (#1393, ADR 0084). WARNING: aligned with NotificationMailItems::KINDS, which reads what these lines hold. The kinds
     * of events come with the email part of #1482 (T-24 h, T-1 h, the settle time of a change, the calendar file). The kinds of
     * level 0 have no group: their email is account mail, which no choice turns off (App\Mail\AccountNotice). A new report has
     * none either: its email goes at once and has no switch of its own. The same for the reminder of the end of an access (#1452). A
     * community that is nearly full or full (#1910) has an email with a group, which goes at once: no line waits for the planner.
     * The lines about a replay that has a last day (#1941) have one that goes at once and has no switch. The ones about a cohort (#2064)
     * have one that goes at once, with the group `cohorts` (CohortMessages).
     */
    final public function emailGroup(): ?KnowiiNotificationEmailGroup
    {
        return match ($this) {
            self::Mention, self::CommentReply, self::PostComment, self::EventComment, self::LessonComment => KnowiiNotificationEmailGroup::RepliesAndMentions,
            default => null,
        };
    }

    /**
     * The kinds that tell the members who answered an event (#1482, ADR 0080): about their own answer
     *
     * @return list<self>
     */
    final public static function ofEventAnswers(): array
    {
        return [self::EventChanged, self::EventReminder24h, self::EventReminder1h, self::EventReplay, self::EventReplayYes];
    }

    /**
     * The kinds about a decision on a report (#1480, ADR 0081): their item is a moderation case. They follow the role of the
     * person in the case, never the membership, so a person who left the community or was removed keeps them. The line about a
     * new report is not one of them: it goes with the right to decide (ModerationNotices::withStandingRole()).
     *
     * @return list<self>
     */
    final public static function ofModeration(): array
    {
        return [self::ModerationDecision, self::ReportResult];
    }

    /**
     * The kinds that a person keeps after they left the community: they are about the person, and not about the place
     *
     * @return list<self>
     */
    final public static function ofFormerMembers(): array
    {
        return [...self::ofModeration(), ...self::ofOwnReplay()];
    }

    /**
     * The kinds about a replay that the person went out of (#1941). Their reader may have no access to the event any more, and reads its title and
     * its date alone
     *
     * @return list<self>
     */
    final public static function ofOwnReplay(): array
    {
        return [self::ReplayGone, self::ReplayOut];
    }

    /**
     * The kinds about the end of an access (#1452): their item is the reason that ends
     *
     * @return list<self>
     */
    final public static function ofAccess(): array
    {
        return [self::AccessEndsSoon, self::AccessEnded];
    }

    /**
     * The ability that a token needs for the lines of the kind, next to `notifications:read`, or null. A line about a decision
     * on a report needs the one of the reports and the decisions themselves, a line about a new report the one of the queue
     * (#1480), and a line about the storage the one of its page (#1909). No `default`: a new kind says it here
     */
    final public function ability(): ?string
    {
        return match ($this) {
            self::ModerationDecision, self::ReportResult => 'reports:read',
            // The page of the case that the line opens
            self::ReportNew => 'moderation:read',
            // The one of the page "Storage", of the page "Plan" and of the settings, which the line opens
            self::Storage, self::MemberPlaces, self::OwnershipUnanswered, self::OwnershipReceived => 'communities:read',
            // The one of the cohort and of the program, which the line opens
            self::CohortPlace, self::CohortHost, self::CohortTakenOut => 'programs:read',
            self::PostComment, self::CommentReply, self::Mention, self::ThreadComment, self::ThreadReply, self::SpacePost, self::SpaceChat,
            self::LessonNew, self::EventNew, self::EventComment, self::LessonComment, self::EventChanged, self::EventReminder24h, self::EventReminder1h,
            self::EventReplay, self::EventReplayYes, self::EventRecording, self::ReplayGone, self::ReplayOut, self::AccessEndsSoon, self::AccessEnded => null,
        };
    }

    /**
     * The code of the reason, which the client turns into a sentence (design 8.1)
     */
    final public function reason(): KnowiiNotificationReason
    {
        return match ($this) {
            self::PostComment => KnowiiNotificationReason::WrotePost,
            self::CommentReply => KnowiiNotificationReason::WroteComment,
            self::Mention => KnowiiNotificationReason::Mentioned,
            self::ThreadComment, self::ThreadReply => KnowiiNotificationReason::FollowsThread,
            self::SpacePost, self::SpaceChat, self::EventNew => KnowiiNotificationReason::SpaceEverything,
            self::LessonNew => KnowiiNotificationReason::StartedCourse,
            self::EventComment => KnowiiNotificationReason::HostsEvent,
            // The owner in the place of the author has another one: Notification::reason()
            self::LessonComment => KnowiiNotificationReason::WroteLesson,
            self::EventChanged => KnowiiNotificationReason::AnsweredEvent,
            self::EventReminder24h, self::EventReminder1h, self::EventReplayYes => KnowiiNotificationReason::SaidYes,
            self::EventReplay => KnowiiNotificationReason::AskedReplay,
            self::ModerationDecision => KnowiiNotificationReason::DecisionAboutYou,
            self::ReportResult => KnowiiNotificationReason::SentReport,
            self::ReportNew => KnowiiNotificationReason::ModeratesCommunity,
            self::Storage, self::MemberPlaces, self::OwnershipUnanswered, self::OwnershipReceived => KnowiiNotificationReason::ManagesCommunity,
            self::AccessEndsSoon, self::AccessEnded => KnowiiNotificationReason::HasAccess,
            self::EventRecording => KnowiiNotificationReason::RunsEvent,
            self::ReplayGone, self::ReplayOut => KnowiiNotificationReason::WentOut,
            self::CohortPlace => KnowiiNotificationReason::HasPlace,
            self::CohortHost => KnowiiNotificationReason::InCohort,
            self::CohortTakenOut => KnowiiNotificationReason::WasInCohort,
        };
    }

    /**
     * The kinds of a level, as stored values
     *
     * @return list<string>
     */
    final public static function valuesOfLevel(int $level): array
    {
        return array_values(array_map(
            static fn (self $kind): string => $kind->value,
            array_filter(self::cases(), static fn (self $kind): bool => $kind->level() === $level),
        ));
    }

    /**
     * @return list<string>
     */
    public static function toStringArray(): array
    {
        return array_column(self::cases(), 'value');
    }
}
