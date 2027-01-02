<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiNotificationReason;
use App\Enums\KnowiiSpaceType;
use App\Models\ChatMessage;
use App\Models\Community;
use App\Models\Post;

/**
 * The words of the email about replies, mentions and direct messages (#1393, ADR 0084, design 5.6), in one place: another language changes this
 * file. The sentences are the ones of the list of the notifications (notificationSentence(), notification.schema.ts).
 *
 * Every name and title is one clean line. The views escape them.
 */
final class NotificationMailWords
{
    /**
     * The words of the stop link of an email with one group. An email with several groups has one link for each: stopGroup()
     */
    public const string STOP = 'Stop emails like this';

    /**
     * "Anna replied to your post", "Anna sent you a message"
     */
    public static function headline(NotificationMailItem|NotificationMailMessage $item): string
    {
        $who = self::name($item);
        if ($item instanceof NotificationMailMessage) {
            return $who.' sent you a message';
        }

        return match ($item->kind) {
            KnowiiNotificationKind::PostComment => $who.' replied to your post',
            KnowiiNotificationKind::EventComment => $who.' commented on your event',
            KnowiiNotificationKind::LessonComment => $who.' commented on '.($item->reason === KnowiiNotificationReason::WroteLesson ? 'your ' : 'a ').self::lesson($item),
            KnowiiNotificationKind::CommentReply => $who.' replied to your comment',
            default => $who.' mentioned you in '.MailText::subject($item->space->name),
        };
    }

    /**
     * The subject. A restricted space, and a title that the email may not show, give the name of the space in place of the title.
     * A direct message never gives its text
     */
    public static function subject(NotificationMailContent $content): string
    {
        $count = count($content->items);
        if ($count === 1) {
            $item = $content->items[0];
            $headline = self::headline($item);

            return match (true) {
                $item instanceof NotificationMailMessage => $headline,
                ! $item->isRestricted && $item->title !== null => $headline.': '.MailText::subject($item->title),
                $item->kind === KnowiiNotificationKind::Mention => $headline,
                default => $headline.' in '.MailText::subject($item->space->name),
            };
        }

        $found = array_map(static fn (NotificationMailItem|NotificationMailMessage $item): string => match (true) {
            $item instanceof NotificationMailMessage => 'messages',
            $item->kind === KnowiiNotificationKind::Mention => 'mentions',
            default => 'replies',
        }, $content->items);
        $names = array_values(array_intersect(['replies', 'mentions', 'messages'], $found));
        $last = array_pop($names);
        $things = $names === [] ? $last : implode(', ', $names).' and '.$last;
        $community = $content->community();

        return $count.' '.$things.' for you '.($community === null ? 'on '.self::instance() : 'in '.MailText::subject($community->name));
    }

    /**
     * The name of the sender: "Anna on <community>" for one author, the community for several, the instance for several
     * communities. Never an address of a person
     */
    public static function sender(NotificationMailContent $content): string
    {
        $community = $content->community();
        if ($community === null) {
            return self::instance();
        }

        $authors = array_unique(array_map(static fn (NotificationMailItem|NotificationMailMessage $item): int => $item->author->id, $content->items));

        return (count($authors) === 1 ? self::name($content->items[0]).' on ' : '').MailText::subject($community->name);
    }

    /**
     * "Open the reply from Anna": the button names its target
     */
    public static function button(NotificationMailItem|NotificationMailMessage $item): string
    {
        $what = match (true) {
            $item instanceof NotificationMailMessage,
            $item->item instanceof ChatMessage => 'message',
            $item->item instanceof Post => 'post',
            in_array($item->kind, [KnowiiNotificationKind::EventComment, KnowiiNotificationKind::LessonComment], true), $item->kind === KnowiiNotificationKind::Mention && $item->item->parent_id === null => 'comment',
            default => 'reply',
        };

        return 'Open the '.$what.' from '.self::name($item);
    }

    /**
     * Where the member answers, or null for a conversation where nobody writes any more and for the chat of a session: only the people in
     * the room write there (#1935)
     */
    public static function answer(NotificationMailItem|NotificationMailMessage $item): ?string
    {
        return match (true) {
            $item->item instanceof ChatMessage && $item->item->isOfSession() => null,
            $item instanceof NotificationMailItem => 'Open the thread to answer.',
            $item->community->allowsDirectMessages() => 'Open the conversation to answer.',
            default => null,
        };
    }

    /**
     * "You got this because you wrote this post."
     */
    public static function reason(NotificationMailItem|NotificationMailMessage $item): string
    {
        if ($item instanceof NotificationMailMessage) {
            return 'You got this because '.($item->conversation->isDirect() ? self::name($item).' wrote to you.' : 'you are in this conversation.');
        }

        return 'You got this because '.match ($item->kind) {
            KnowiiNotificationKind::PostComment => 'you wrote this post.',
            KnowiiNotificationKind::EventComment => 'you host this event.',
            KnowiiNotificationKind::LessonComment => $item->reason === KnowiiNotificationReason::WroteLesson
                ? 'you wrote this '.self::lesson($item).'.' : 'you manage the '.self::lesson($item).'s of '.MailText::subject($item->space->name).'.',
            KnowiiNotificationKind::CommentReply => 'you wrote this comment.',
            default => self::name($item).' mentioned you.',
        };
    }

    /**
     * The text of the item with its paragraphs, or a sentence for a text without words
     *
     * @return list<string>
     */
    public static function text(NotificationMailItem|NotificationMailMessage $item): array
    {
        $text = MailMemberText::ofHtml($item->item->body_html, Constants::NOTIFICATION_MAIL_TEXT_MAX_LENGTH);

        return match (true) {
            $text->paragraphs !== [] => $text->paragraphs,
            // "Picture: " and the words of the author about it, or "Video" (ContentPreview)
            $text->hasImage || $text->hasVideo => [ContentPreview::ofHtml($item->item->body_html, Constants::NOTIFICATION_MAIL_TEXT_MAX_LENGTH)->summary],
            default => [],
        };
    }

    /**
     * "In Open discussion", "In your conversation with Anna", and the community when the email holds several ones. The others of
     * a group conversation are not named: the member can have blocked one of them
     */
    public static function place(NotificationMailItem|NotificationMailMessage $item, bool $withCommunity): string
    {
        $where = match (true) {
            $item instanceof NotificationMailItem => MailText::subject($item->space->name),
            $item->conversation->isDirect() => 'your conversation with '.self::name($item),
            default => 'a group conversation',
        };

        return 'In '.$where.($withCommunity ? ', '.MailText::subject($item->community->name) : '');
    }

    /**
     * The start of what the item answers, about two lines, or null when the email shows none
     */
    public static function quote(NotificationMailItem $item): ?string
    {
        if ($item->quoted === null) {
            return null;
        }
        $words = ContentPreview::ofHtml($item->quoted->body_html, Constants::NOTIFICATION_MAIL_QUOTE_MAX_LENGTH)->summary;

        return $words === '' ? null : $words;
    }

    /**
     * What the quote is
     */
    public static function quoteLabel(NotificationMailItem $item): string
    {
        return match ($item->kind) {
            KnowiiNotificationKind::PostComment => 'Your post:',
            KnowiiNotificationKind::EventComment => 'Your event:',
            KnowiiNotificationKind::LessonComment => ($item->reason === KnowiiNotificationReason::WroteLesson ? 'Your ' : 'The ').self::lesson($item).':',
            KnowiiNotificationKind::CommentReply => 'Your comment:',
            default => 'In answer to:',
        };
    }

    /**
     * The replies and the mentions that are not in the email
     */
    public static function more(int $count): string
    {
        return 'and '.$count.' more';
    }

    /**
     * The direct messages of a community that are not in the email
     */
    public static function moreMessages(int $count, Community $community): string
    {
        return 'and '.$count.' more '.($count === 1 ? 'message' : 'messages').' in '.MailText::subject($community->name);
    }

    /**
     * The words of the stop link of one group. WARNING: aligned with EMAIL_GROUP_PARTS (mail-stop-words.ts)
     */
    public static function stopGroup(KnowiiNotificationEmailGroup $group): string
    {
        return 'Stop emails about '.match ($group) {
            KnowiiNotificationEmailGroup::RepliesAndMentions => 'replies and mentions',
            KnowiiNotificationEmailGroup::DirectMessages => 'direct messages',
            KnowiiNotificationEmailGroup::ImportantNews => 'important news',
            KnowiiNotificationEmailGroup::WeeklySummary => 'the weekly summary',
            KnowiiNotificationEmailGroup::Events => 'events',
            KnowiiNotificationEmailGroup::MemberPlaces => 'places for members',
            KnowiiNotificationEmailGroup::Cohorts => 'cohorts',
        };
    }

    /**
     * A page of a course is a lesson
     */
    private static function lesson(NotificationMailItem $item): string
    {
        return $item->space->type === KnowiiSpaceType::Course ? 'lesson' : 'page';
    }

    private static function name(NotificationMailItem|NotificationMailMessage $item): string
    {
        return MailText::subject($item->author->name);
    }

    private static function instance(): string
    {
        return MailText::subject(config()->string('app.name'));
    }
}
