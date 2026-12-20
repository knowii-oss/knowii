<?php

use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiReportItemKind;
use App\Enums\KnowiiReportResult;
use App\Models\Comment;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * The tables of reports and moderation cases (#1394, ADR 0081): the checks of the item columns (the exception to ADR 0014),
 * one open case per item, one report per person and case, the states, and what a reporter reads of a case.
 */

beforeEach(function () {
    $this->post = Post::factory()->create();
});

test('a case points at one item at most, through the column of its kind', function () {
    $comment = Comment::factory()->onPost($this->post)->create();

    expect(fn () => mctRefused(fn () => ModerationCase::factory()->onPost($this->post)->create(['comment_id' => $comment->id])))
        ->toThrow(QueryException::class, 'moderation_cases_')
        ->and(fn () => mctRefused(fn () => ModerationCase::factory()->onPost($this->post)->create(['item_kind' => KnowiiReportItemKind::Comment])))
        ->toThrow(QueryException::class, 'moderation_cases_item_column_check');
});

test('a case outlives its item: the column becomes null and the kind and the cuid stay', function () {
    $case = ModerationCase::factory()->onPost($this->post)->kept()->create();

    $this->post->delete();

    $case->refresh();
    expect($case->post_id)->toBeNull()
        ->and($case->item_kind)->toBe(KnowiiReportItemKind::Post)
        ->and($case->item_cuid)->toBe($this->post->cuid)
        ->and($case->content_copy)->not->toBeNull();
});

test('an item has one open case at most, and a new case after a decision', function () {
    ModerationCase::factory()->onPost($this->post)->kept()->create();
    ModerationCase::factory()->onPost($this->post)->create();

    expect(fn () => mctRefused(fn () => ModerationCase::factory()->onPost($this->post)->create()))
        ->toThrow(QueryException::class, 'moderation_cases_open_item_unique');
});

test('the states hold what they need: a decision has its action and its close, a removal its rule, a gone case no copy', function () {
    $case = ModerationCase::factory()->onPost($this->post)->create();

    expect(fn () => mctRefused(fn () => $case->fresh()?->update(['status' => KnowiiModerationCaseStatus::Decided])))
        ->toThrow(QueryException::class, 'moderation_cases_states_check')
        ->and(fn () => mctRefused(fn () => $case->fresh()?->update(['status' => KnowiiModerationCaseStatus::Decided, 'content_action' => KnowiiModerationContentAction::Removed, 'decided_at' => now(), 'closed_at' => now()])))
        ->toThrow(QueryException::class, 'moderation_cases_removal_ground_check')
        ->and(fn () => mctRefused(fn () => $case->fresh()?->update(['status' => KnowiiModerationCaseStatus::Gone, 'closed_at' => now()])))
        ->toThrow(QueryException::class, 'moderation_cases_states_check');
});

test('one report per person and case, and "Against the law" needs the statement of good faith', function () {
    $case = ModerationCase::factory()->onPost($this->post)->create();
    $reporter = User::factory()->create();
    Report::factory()->on($case)->by($reporter)->create();

    expect(fn () => mctRefused(fn () => Report::factory()->on($case)->by($reporter)->create()))
        ->toThrow(QueryException::class, 'reports_moderation_case_id_reporter_id_unique')
        ->and(fn () => mctRefused(fn () => Report::factory()->on($case)->create(['reason' => 'illegal', 'text' => 'A law', 'good_faith' => false])))
        ->toThrow(QueryException::class, 'reports_good_faith_check')
        ->and(fn () => mctRefused(fn () => Report::factory()->on($case)->create(['text' => str_repeat('a', 1001)])))
        ->toThrow(QueryException::class, 'reports_text_length_check');
});

test('the reports of a deleted account stay, as "Deleted member"; the reports go with their case', function () {
    $case = ModerationCase::factory()->onPost($this->post)->create();
    $reporter = User::factory()->create();
    $report = Report::factory()->on($case)->by($reporter)->create();

    $reporter->delete();
    expect($report->refresh()->reporter_id)->toBeNull();

    $case->delete();
    expect(Report::query()->whereKey($report->id)->exists())->toBeFalse();
});

test('a reporter reads the result of the item, never more', function (array $state, KnowiiReportResult $result) {
    $case = ModerationCase::factory()->onPost($this->post)->create();
    $case->forceFill($state)->save();

    expect($case->refresh()->resultForReporter())->toBe($result);
})->with([
    'open' => [[], KnowiiReportResult::Open],
    'kept' => [['status' => 'decided', 'content_action' => 'kept', 'decided_at' => now(), 'closed_at' => now()], KnowiiReportResult::Kept],
    'removed' => [['status' => 'decided', 'content_action' => 'removed', 'ground' => 'policy_spam', 'decided_at' => now(), 'closed_at' => now()], KnowiiReportResult::Removed],
    'removed with the replies' => [['status' => 'decided', 'content_action' => 'removed_with_replies', 'ground' => 'policy_spam', 'decided_at' => now(), 'closed_at' => now()], KnowiiReportResult::Removed],
    'kept, the member removed' => [['status' => 'decided', 'content_action' => 'kept', 'member_removed' => true, 'ground' => 'policy_spam', 'decided_at' => now(), 'closed_at' => now()], KnowiiReportResult::KeptMemberRemoved],
    'removed, the member removed' => [['status' => 'decided', 'content_action' => 'removed', 'member_removed' => true, 'ground' => 'policy_spam', 'decided_at' => now(), 'closed_at' => now()], KnowiiReportResult::Removed],
    'gone' => [['status' => 'gone', 'content_title' => null, 'content_copy' => null, 'closed_at' => now()], KnowiiReportResult::Gone],
    'not decided' => [['status' => 'not_decided', 'content_title' => null, 'content_copy' => null, 'closed_at' => now()], KnowiiReportResult::NotDecided],
]);

test('a profile case that removed the member reads "Removed from the community"', function () {
    $user = User::factory()->create();
    $case = ModerationCase::factory()->create([
        'item_kind' => KnowiiReportItemKind::Profile, 'post_id' => null, 'profile_user_id' => $user->id, 'item_cuid' => $user->cuid,
        'community_id' => $this->post->community_id, 'space_id' => null, 'author_id' => $user->id,
    ]);
    $case->forceFill(['status' => 'decided', 'content_action' => 'kept', 'member_removed' => true, 'ground' => 'policy_impersonation', 'decided_at' => now(), 'closed_at' => now()])->save();

    expect($case->refresh()->resultForReporter())->toBe(KnowiiReportResult::RemovedFromCommunity);
});

test('the queue has its indexes: the closed cases of a community by their close, and the cases of one item', function () {
    $definitions = collect(DB::select("SELECT indexname, indexdef FROM pg_indexes WHERE tablename = 'moderation_cases'"))
        ->mapWithKeys(static fn (object $row): array => [$row->indexname => $row->indexdef]);

    expect($definitions->get('moderation_cases_closed_queue_index'))->toBe("CREATE INDEX moderation_cases_closed_queue_index ON public.moderation_cases USING btree (community_id, closed_at DESC, id DESC) WHERE ((status)::text <> 'open'::text)")
        ->and($definitions->get('moderation_cases_item_index'))->toBe('CREATE INDEX moderation_cases_item_index ON public.moderation_cases USING btree (community_id, item_kind, item_cuid)');
});

/**
 * Runs a statement that the database refuses, in a savepoint: the refusal must not end the transaction of the test
 */
function mctRefused(callable $statement): mixed
{
    return DB::transaction($statement);
}
