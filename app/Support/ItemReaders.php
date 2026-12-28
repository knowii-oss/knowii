<?php

namespace App\Support;

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiReportItemKind;
use App\Models\Comment;
use App\Models\Community;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\Quiz;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * How many members of a community, other than the author, read a reported item (#1394, section 10.3 of the reports
 * design): the people who could have reported it. Only members report, so a visitor of a public space does not count.
 *
 * A report keeps the count of the time of the report (`reports.readers_at_report`), and the export of the author compares
 * the smaller of that count and the count of today with the number of reports of the case: when the reporters are all the
 * people who could read the item, telling the report would show who reported (GDPR art. 15(4)).
 *
 * The rule of each kind is the rule of its page: a profile is read by the members of the community (the owner, and each
 * membership); a direct message by the participants of its conversation who are still members (ConversationPolicy::view);
 * an item of a space by the members who read the space (App\Support\SpaceReaders, as SpacePolicy::view); a draft event by
 * its host, the owner and the admins (EventPolicy::view); a comment of a lesson with a quiz that gives a grade by the members
 * who answered the quiz, and by the people who manage the lessons (LessonCommentAccess, #1440).
 */
final class ItemReaders
{
    /**
     * The readers of the item now, at the time of its report
     */
    public static function ofItem(ReportableItem $item): int
    {
        $isDraft = $item->model instanceof Event && $item->model->isDraft();

        return self::count($item->community, $item->kind, $item->spaceId, $item->conversationId, $item->authorId, $isDraft, $item->model instanceof Comment ? $item->model->id : null) ?? 0;
    }

    /**
     * The readers of the item of the case today; null when its conversation or its space is gone, so that nobody can count
     * them any more
     */
    public static function ofCase(ModerationCase $case): ?int
    {
        $isDraft = $case->event_id !== null
            && Event::query()->whereKey($case->event_id)->where('state', KnowiiEventState::Draft->value)->exists();

        return self::count($case->community, $case->item_kind, $case->space_id, $case->conversation_id, $case->author_id, $isDraft, $case->comment_id);
    }

    private static function count(Community $community, KnowiiReportItemKind $kind, ?int $spaceId, ?int $conversationId, ?int $authorId, bool $isDraftEvent, ?int $commentId): ?int
    {
        $quizId = $commentId === null ? null : self::quizBefore($commentId);
        // The owner reads every item of the community
        $owner = $community->owner_id !== $authorId ? 1 : 0;

        return match (true) {
            $kind === KnowiiReportItemKind::Profile => $owner + self::members($community, $authorId)->count(),
            $kind === KnowiiReportItemKind::DirectMessage => $conversationId === null ? null : self::participants($community, $conversationId, $authorId),
            $isDraftEvent => $owner + self::members($community, $authorId)->where('reader.role', KnowiiCommunityMemberRole::Admin->value)->count(),
            default => $spaceId === null ? null : $owner + self::members($community, $authorId)
                ->crossJoin('spaces as reader_space')
                ->where('reader_space.id', $spaceId)
                ->whereExists(SpaceReaders::exists('reader_space.id', 'reader.user_id'))
                ->when($quizId !== null, static fn (QueryBuilder $query) => $query->where(static fn (QueryBuilder $open) => $open
                    // The roles of SpacePolicy::managePages
                    ->whereIn('reader.role', [KnowiiCommunityMemberRole::Admin->value, KnowiiCommunityMemberRole::Moderator->value])
                    ->orWhereExists(static fn (QueryBuilder $result) => $result->selectRaw('1')->from('quiz_results')
                        ->where('quiz_results.quiz_id', $quizId)
                        ->whereColumn('quiz_results.user_id', 'reader.user_id'))))
                ->count(),
        };
    }

    /**
     * The quiz that opens this comment, or null: a quiz of the lesson that gives a grade
     */
    private static function quizBefore(int $commentId): ?int
    {
        return Quiz::query()
            ->whereIn('page_id', Comment::query()->whereKey($commentId)->select('page_id'))
            ->where('pass_mark', '>', 0)
            ->first(['id'])?->id;
    }

    /**
     * The memberships of the community, without the owner and the author
     */
    private static function members(Community $community, ?int $authorId): QueryBuilder
    {
        return DB::table('community_members as reader')
            ->where('reader.community_id', $community->id)
            ->where('reader.user_id', '!=', $community->owner_id)
            ->when($authorId !== null, static fn (QueryBuilder $query) => $query->where('reader.user_id', '!=', $authorId));
    }

    /**
     * The participants of the conversation other than the author who are still members of the community
     */
    private static function participants(Community $community, int $conversationId, ?int $authorId): int
    {
        return DB::table('conversation_participants')
            ->where('conversation_participants.conversation_id', $conversationId)
            ->when($authorId !== null, static fn (QueryBuilder $query) => $query->where('conversation_participants.user_id', '!=', $authorId))
            ->where(static function (QueryBuilder $member) use ($community): void {
                $member->where('conversation_participants.user_id', $community->owner_id)
                    ->orWhereExists(static fn (QueryBuilder $membership) => $membership->selectRaw('1')->from('community_members')
                        ->where('community_members.community_id', $community->id)
                        ->whereColumn('community_members.user_id', 'conversation_participants.user_id'));
            })
            ->count();
    }
}
