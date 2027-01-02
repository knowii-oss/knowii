<?php

namespace App\Enums;

/**
 * The notification email groups (#1478, ADR 0054, design 5.6 point 8): what "Stop emails like this" stops, from the link
 * of a notification email and from its `List-Unsubscribe` header. The member knows a group, not a kind of notification.
 * Account mail (the sign-in link, the address check, the invitations) has no group and no stop link.
 */
enum KnowiiNotificationEmailGroup: string
{
    case RepliesAndMentions = 'replies_and_mentions';
    case DirectMessages = 'direct_messages';
    case ImportantNews = 'important_news';
    case WeeklySummary = 'weekly_summary';
    case Events = 'events';
    // A community that the person manages is nearly full or full (#1910): only on an instance with plans
    case MemberPlaces = 'member_places';
    // The cohorts of the person (#2064): only for who is in one, or has a kept place
    case Cohorts = 'cohorts';

    /**
     * The groups in the order of the enum, each one once: one list of groups has one kind and one stop link
     *
     * @param  list<self>  $groups
     * @return list<self>
     */
    public static function inOrder(array $groups): array
    {
        return array_values(array_filter(self::cases(), static fn (self $group): bool => in_array($group, $groups, true)));
    }

    /**
     * @return list<string>
     */
    public static function toStringArray(): array
    {
        return array_column(self::cases(), 'value');
    }
}
