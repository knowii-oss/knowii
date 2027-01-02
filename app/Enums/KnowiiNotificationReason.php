<?php

namespace App\Enums;

/**
 * The code that the client turns into the sentence "Why did I get this?" (#1475, ADR 0042, design 8.1). The text stays
 * on the client side, so that it can be translated.
 */
enum KnowiiNotificationReason: string
{
    // You wrote the post
    case WrotePost = 'wrote_post';
    // You wrote the comment
    case WroteComment = 'wrote_comment';
    // A member mentioned you
    case Mentioned = 'mentioned';
    // You follow the thread (the follow reason says why: wrote, replied, manual)
    case FollowsThread = 'follows_thread';
    // You chose "Everything" for the space, or the space sends to everyone
    case SpaceEverything = 'space_everything';
    // You started the course
    case StartedCourse = 'started_course';
    // You host the event (#1516)
    case HostsEvent = 'hosts_event';
    // You wrote the lesson or the page (#1440)
    case WroteLesson = 'wrote_lesson';
    // You manage the lessons or the pages of the space, and their author does not any more (#1440)
    case ManagesLessons = 'manages_lessons';
    // You answered Yes or Replay only to the event (#1482)
    case AnsweredEvent = 'answered_event';
    // You answered Yes to the event (#1482)
    case SaidYes = 'said_yes';
    // You answered Replay only to the event (#1482)
    case AskedReplay = 'asked_replay';
    // The team of the community decided about your content or your membership (#1480)
    case DecisionAboutYou = 'decision_about_you';
    // You sent a report (#1480)
    case SentReport = 'sent_report';
    // You are of the team that decides about the reports of the community (#1480)
    case ModeratesCommunity = 'moderates_community';
    // You are the owner or an admin of the community (#1909)
    case ManagesCommunity = 'manages_community';
    // You have an access group with an end, or had it until its end (#1452)
    case HasAccess = 'has_access';
    // You host the event, recorded it, or manage its community (#1940)
    case RunsEvent = 'runs_event';
    // They said yes to a recording, and went out of its replay later (#1941)
    case WentOut = 'went_out';
    // A place in the cohort is kept for you (#2064)
    case HasPlace = 'has_place';
    // You are in the cohort (#2064)
    case InCohort = 'in_cohort';
    // You were in the cohort (#2064)
    case WasInCohort = 'was_in_cohort';
}
