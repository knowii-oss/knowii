<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiNotificationKind;
use App\Models\ChatMessage;
use App\Models\Post;

/**
 * The words of the email about replies and mentions (#1393, ADR 0084, design 5.6), in one place: another language changes this
 * file. The sentences are the ones of the list of the notifications (notificationSentence(), notification.schema.ts).
 *
 * Every name and title is one clean line. The views escape them.
 */
final class NotificationMailWords
{
    public const string ANSWER = 'Open the thread to answer.';

    /**
     * "Anna replied to your post"
     */
    public static function headline(NotificationMailItem $item): string
    {
        $who = self::name($item);

        return match ($item->kind) {
            KnowiiNotificationKind::PostComment => $who.' replied to your post',
            KnowiiNotificationKind::EventComment => $who.' commented on your event',
            KnowiiNotificationKind::CommentReply => $who.' replied to your comment',
            default => $who.' mentioned you in '.MailText::subject($item->space->name),
        };
    }

    /**
     * The subject. A restricted space, and a title that the email may not show, give the name of the space in place of the title
     */
    public static function subject(NotificationMailContent $content): string
    {
        $count = count($content->items);
        if ($count === 1) {
            $item = $content->items[0];
            $headline = self::headline($item);

            return match (true) {
                ! $item->isRestricted && $item->title !== null => $headline.': '.MailText::subject($item->title),
                $item->kind === KnowiiNotificationKind::Mention => $headline,
                default => $headline.' in '.MailText::subject($item->space->name),
            };
        }

        $mentions = count(array_filter($content->items, static fn (NotificationMailItem $item): bool => $item->kind === KnowiiNotificationKind::Mention));
        $things = match ($mentions) {
            0 => 'replies',
            $count => 'mentions',
            default => 'replies and mentions',
        };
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

        $authors = array_unique(array_map(static fn (NotificationMailItem $item): int => $item->author->id, $content->items));

        return (count($authors) === 1 ? self::name($content->items[0]).' on ' : '').MailText::subject($community->name);
    }

    /**
     * "Open the reply from Anna": the button names its target
     */
    public static function button(NotificationMailItem $item): string
    {
        $what = match (true) {
            $item->item instanceof ChatMessage => 'message',
            $item->item instanceof Post => 'post',
            $item->kind === KnowiiNotificationKind::EventComment, $item->kind === KnowiiNotificationKind::Mention && $item->item->parent_id === null => 'comment',
            default => 'reply',
        };

        return 'Open the '.$what.' from '.self::name($item);
    }

    /**
     * "You got this because you wrote this post."
     */
    public static function reason(NotificationMailItem $item): string
    {
        return 'You got this because '.match ($item->kind) {
            KnowiiNotificationKind::PostComment => 'you wrote this post.',
            KnowiiNotificationKind::EventComment => 'you host this event.',
            KnowiiNotificationKind::CommentReply => 'you wrote this comment.',
            default => self::name($item).' mentioned you.',
        };
    }

    /**
     * The text of the item with its paragraphs, or a sentence for a text without words
     *
     * @return list<string>
     */
    public static function text(NotificationMailItem $item): array
    {
        $text = MailMemberText::ofHtml($item->item->body_html, Constants::NOTIFICATION_MAIL_TEXT_MAX_LENGTH);

        return match (true) {
            $text->paragraphs !== [] => $text->paragraphs,
            $text->hasImage => [self::name($item).' sent an image.'],
            $text->hasVideo => [self::name($item).' sent a video.'],
            default => [],
        };
    }

    /**
     * "In Open discussion", and its community when the email holds several ones
     */
    public static function place(NotificationMailItem $item, bool $withCommunity): string
    {
        return 'In '.MailText::subject($item->space->name).($withCommunity ? ', '.MailText::subject($item->community->name) : '');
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
            KnowiiNotificationKind::CommentReply => 'Your comment:',
            default => 'In answer to:',
        };
    }

    /**
     * The items that are not in the email
     */
    public static function more(int $count): string
    {
        return 'and '.$count.' more';
    }

    private static function name(NotificationMailItem $item): string
    {
        return MailText::subject($item->author->name);
    }

    private static function instance(): string
    {
        return MailText::subject(config()->string('app.name'));
    }
}
