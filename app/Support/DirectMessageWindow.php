<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiReportItemKind;
use App\Http\Resources\AuthorResource;
use App\Models\ChatMessage;
use App\Models\ModerationCase;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * The window of a reported direct message (#1394, slice R2c, section 5.3 and decision 10 of the reports design): the
 * messages of the same conversation that come right before the reported one, read when the team reads the case.
 *
 * Up to Constants::REPORT_MESSAGE_CONTEXT messages count: those of the two people of the report, its author and the people
 * who reported it (a withdrawn report no longer counts; a reporter who left the conversation or the community still does).
 * A run of messages of other participants between them is one line "A message of another participant", without text,
 * name or date, and does not count. A deleted message shows without its text. The lines "left the conversation" name a
 * person and are left out. Nothing after the reported message, no reaction, no read marker, no name or cuid of the
 * conversation. The window shows while the case is open: a decided or closed case has none.
 *
 * The text of a direct message (the copy of a case, its excerpt, the item now and the window) reaches a token only when
 * it has `messages:read` too (ADR 0028, point 8): textReaches().
 */
final class DirectMessageWindow
{
    public const string KIND_MESSAGE = 'message';

    public const string KIND_OTHER = 'other';

    /**
     * Whether the reader gets the text of the item of the case: always for a kind other than a direct message; for a direct
     * message, a session, or a token with `messages:read`
     */
    public static function textReaches(ModerationCase $case, ?User $reader): bool
    {
        return $case->item_kind !== KnowiiReportItemKind::DirectMessage
            || ($reader !== null && InvitationGrants::tokenAllows($reader, 'messages:read'));
    }

    /**
     * The window of the case, oldest first; null for a case of another kind, empty when the case is no longer open or when
     * the conversation or the message is gone. The reports of the case must be loaded.
     *
     * @return list<array{kind: string, author: ?AuthorResource, body: ?string, is_deleted: bool, created_at: ?Carbon}>|null
     */
    public static function of(ModerationCase $case): ?array
    {
        if ($case->item_kind !== KnowiiReportItemKind::DirectMessage) {
            return null;
        }
        if (! $case->isOpen()) {
            return [];
        }
        $reported = $case->chat_message_id !== null && $case->conversation_id !== null
            ? ChatMessage::query()->whereKey($case->chat_message_id)->where('conversation_id', $case->conversation_id)->first()
            : null;
        if ($reported === null) {
            return [];
        }

        $people = self::peopleOf($case);
        $counted = self::before($reported)->whereIn('author_id', $people)->with('author')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(Constants::REPORT_MESSAGE_CONTEXT)
            ->get()
            ->reverse()
            ->values();

        $lines = [];
        foreach ($counted as $index => $message) {
            $lines[] = self::messageLine($message);
            // The messages of other people between this one and the next one of the window, or the reported message
            $next = $counted[$index + 1] ?? $reported;
            if (self::othersBetween($message, $next, $people)) {
                $lines[] = ['kind' => self::KIND_OTHER, 'author' => null, 'body' => null, 'is_deleted' => false, 'created_at' => null];
            }
        }

        return $lines;
    }

    /**
     * The two people of the report: the author of the case and each person whose report stands
     *
     * @return list<int>
     */
    private static function peopleOf(ModerationCase $case): array
    {
        $people = $case->author_id !== null ? [$case->author_id] : [];
        foreach ($case->reports as $report) {
            if ($report->reporter_id !== null && ! in_array($report->reporter_id, $people, true)) {
                $people[] = $report->reporter_id;
            }
        }

        return $people;
    }

    /**
     * The messages of the conversation before the message, by creation order, without the lines "left the conversation"
     *
     * @return Builder<ChatMessage>
     */
    private static function before(ChatMessage $message): Builder
    {
        return ChatMessage::query()
            ->where('conversation_id', $message->conversation_id)
            ->whereNull('notice')
            ->where(static fn (Builder $earlier) => $earlier->where('created_at', '<', $message->created_at)
                ->orWhere(static fn (Builder $same) => $same->where('created_at', $message->created_at)->where('id', '<', $message->id)));
    }

    /**
     * Whether another participant wrote between the two messages
     *
     * @param  list<int>  $people
     */
    private static function othersBetween(ChatMessage $from, ChatMessage $to, array $people): bool
    {
        return self::before($to)
            ->where(static fn (Builder $later) => $later->where('created_at', '>', $from->created_at)
                ->orWhere(static fn (Builder $same) => $same->where('created_at', $from->created_at)->where('id', '>', $from->id)))
            ->where(static fn (Builder $other) => $other->whereNull('author_id')->orWhereNotIn('author_id', $people))
            ->exists();
    }

    /**
     * @return array{kind: string, author: ?AuthorResource, body: ?string, is_deleted: bool, created_at: ?Carbon}
     */
    private static function messageLine(ChatMessage $message): array
    {
        $deleted = $message->isDeleted();
        /** @var User|null $author */
        $author = $message->author;

        return [
            'kind' => self::KIND_MESSAGE,
            'author' => $author?->toResource(AuthorResource::class),
            'body' => $deleted ? null : $message->body,
            'is_deleted' => $deleted,
            'created_at' => $message->created_at,
        ];
    }
}
