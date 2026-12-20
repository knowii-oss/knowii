<?php

namespace App\Enums;

/**
 * The kinds of items that a member reports (#1394, ADR 0081). A comment of a post, of a resource and of an event is one
 * kind: it is one table. A direct message is a chat message of a conversation; R1 takes every kind but `direct_message`,
 * which comes with slice R2c. App\Support\ReportableItems is the only place that finds an item of a kind.
 * WARNING: aligned with REPORT_ITEM_KINDS (report.schema.ts) and the checks of the table `moderation_cases`
 */
enum KnowiiReportItemKind: string
{
    case Post = 'post';
    case Comment = 'comment';
    case ChatMessage = 'chat_message';
    case DirectMessage = 'direct_message';
    case Resource = 'resource';
    // The profile of a member: its item cuid is the cuid of the user
    case Profile = 'profile';

    /**
     * The column of `moderation_cases` that points at an item of this kind
     */
    public function column(): string
    {
        return match ($this) {
            self::Post => 'post_id',
            self::Comment => 'comment_id',
            self::ChatMessage, self::DirectMessage => 'chat_message_id',
            self::Resource => 'community_resource_id',
            self::Profile => 'profile_user_id',
        };
    }

    /**
     * The word of the kind in a sentence: "This post is no longer there."
     */
    public function label(): string
    {
        return match ($this) {
            self::Post => 'post',
            self::Comment => 'comment',
            self::ChatMessage => 'chat message',
            self::DirectMessage => 'direct message',
            self::Resource => 'resource',
            self::Profile => 'profile',
        };
    }

    /**
     * @return list<string>
     */
    public static function toStringArray(): array
    {
        return array_column(self::cases(), 'value');
    }
}
