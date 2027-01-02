<?php

namespace App\Enums;

/**
 * What a sent mail is, on its row of the delivery log (#1478, ADR 0054): the group of a notification mail, an invitation, a
 * mail about the account, one of the two emails about a decision on a report or the email about new reports (#1480), the one about
 * a full storage (#1909), the reminder of the end of an access (#1452), a mail that the person asked for a moment ago (the
 * sign-in link, the address check, the password reset, the confirmation of a new address), or the alert of the operator. App\Support\MailKinds maps each mail class to it.
 */
enum KnowiiMailKind: string
{
    case RepliesAndMentions = 'replies_and_mentions';
    case DirectMessages = 'direct_messages';
    case ImportantNews = 'important_news';
    case WeeklySummary = 'weekly_summary';
    case Events = 'events';
    case MemberPlaces = 'member_places';
    case Cohorts = 'cohorts';
    case Invitation = 'invitation';
    case Account = 'account';
    // About a decision on a report: to the author, and to a reporter. The limit of these emails counts each kind
    case ModerationDecision = 'moderation_decision';
    case ReportResult = 'report_result';
    // About new reports, to a person who may decide on them: a notification mail without a group
    case NewReport = 'report_new';
    // The storage of a community is nearly full or full, to the people who manage it (#1909)
    case Storage = 'storage';
    // Before the end of an access (#1452): a notification mail without a group
    case AccessEndsSoon = 'access_ends_soon';
    case AskedFor = 'asked_for';
    case Operator = 'operator';

    public static function ofGroup(KnowiiNotificationEmailGroup $group): self
    {
        return self::from($group->value);
    }

    /**
     * The kind of a mail that holds several groups: its first group, in the order of the enum (#1393)
     *
     * @param  non-empty-list<KnowiiNotificationEmailGroup>  $groups
     */
    public static function ofGroups(array $groups): self
    {
        return self::ofGroup(KnowiiNotificationEmailGroup::inOrder($groups)[0] ?? $groups[0]);
    }

    /**
     * @return list<string>
     */
    public static function toStringArray(): array
    {
        return array_column(self::cases(), 'value');
    }
}
