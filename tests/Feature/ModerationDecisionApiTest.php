<?php

use App\ApiRoutes;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiModerationGround;
use App\Enums\KnowiiReportItemKind;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Report;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Laravel\Jetstream\Jetstream;
use Laravel\Sanctum\Sanctum;

/*
 * The decisions about the content of a member (#1394, slice R2b of the reports design, decision 12 and section 11.3):
 * the removals of their content and of their membership, with the rule, the note and the copy, never who reported or
 * who decided.
 */

const MDA_KEYS = [
    'cuid', 'community', 'item_kind', 'item_cuid', 'source', 'content_action', 'member_removed', 'ground', 'note', 'decided_at',
    'content_title', 'content_copy', 'content_copied_at',
];

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]))->create();
    $this->reporters = [User::factory()->create(), User::factory()->create()];
});

/**
 * A decided case on a new post of the author, reported by the two reporters and decided by the admin, some days ago
 */
function mdaDecided(User $author, KnowiiModerationContentAction $action, int $daysAgo, array $state = []): ModerationCase
{
    $test = test();
    $post = Post::factory()->inSpace($test->space)->create(['author_id' => $author->id, 'title' => 'A loud post', 'body' => 'Buy now']);
    $case = ModerationCase::factory()->onPost($post)->decided($action, $test->c['admin'])->create([
        'decided_at' => now()->subDays($daysAgo), 'closed_at' => now()->subDays($daysAgo), ...$state,
    ]);
    foreach ($test->reporters as $reporter) {
        Report::factory()->on($case)->by($reporter)->create(['text' => 'Qxmda words of a reporter']);
    }

    return $case;
}

test('the decisions about the content of the member: the removals, newest first, with the rule, the note and the copy', function () {
    $older = mdaDecided($this->c['member'], KnowiiModerationContentAction::Removed, 3, ['ground' => KnowiiModerationGround::CommunityRules, 'note' => 'Rule 3: no selling.']);
    $newer = mdaDecided($this->c['member'], KnowiiModerationContentAction::RemovedWithReplies, 1);
    $removedMember = ModerationCase::factory()->onProfile($this->c['member'], $this->c['community'])->decided(KnowiiModerationContentAction::Kept, $this->c['admin'])
        ->create(['member_removed' => true, 'ground' => KnowiiModerationGround::PolicyImpersonation, 'decided_at' => now()->subDays(2), 'closed_at' => now()->subDays(2)]);
    // A keep acts on nobody; an open case is not a decision; the decisions about another person are theirs
    mdaDecided($this->c['member'], KnowiiModerationContentAction::Kept, 0);
    ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create(['author_id' => $this->c['member']->id]))->create();
    mdaDecided($this->c['moderator'], KnowiiModerationContentAction::Removed, 0);
    Sanctum::actingAs($this->c['member'], ['reports:read']);

    $response = $this->getJson(ApiRoutes::path(ApiRoutes::USER_MODERATION_DECISIONS))->assertOk();

    expect(array_column($response->json('data'), 'cuid'))->toBe([$newer->cuid, $removedMember->cuid, $older->cuid])
        ->and(array_keys($response->json('data.0')))->toEqualCanonicalizing(MDA_KEYS)
        ->and($response->json('data.2'))->toMatchArray([
            'item_kind' => 'post', 'item_cuid' => $older->item_cuid, 'source' => 'report', 'content_action' => 'removed', 'member_removed' => false,
            'ground' => 'community_rules', 'note' => 'Rule 3: no selling.', 'content_title' => 'A loud post', 'content_copy' => 'Buy now',
            'community' => ['cuid' => $this->c['community']->cuid, 'slug' => $this->c['community']->slug, 'name' => $this->c['community']->name],
        ])
        ->and($response->json('data.1'))->toMatchArray(['item_kind' => KnowiiReportItemKind::Profile->value, 'content_action' => 'kept', 'member_removed' => true])
        ->and($response->json('data.0.content_action'))->toBe('removed_with_replies')
        ->and($response->json('metadata.pagination.totalCount'))->toBe(3);

    // Never who reported, what they wrote, or who decided
    $body = (string) $response->getContent();
    foreach ([...$this->reporters, $this->c['admin']] as $person) {
        expect(str_contains($body, $person->cuid))->toBeFalse('the answer names '.$person->cuid)
            ->and(str_contains($body, $person->username))->toBeFalse('the answer names '.$person->username);
    }
    expect(str_contains($body, 'Qxmda'))->toBeFalse('the answer holds the text of a report')
        ->and(str_contains($body, 'decided_by'))->toBeFalse('the answer has the field decided_by')
        ->and(str_contains($body, 'reports'))->toBeFalse('the answer has the reports');
});

test('a member removed from the community still reads the decision', function () {
    $case = mdaDecided($this->c['member'], KnowiiModerationContentAction::Removed, 1, ['member_removed' => true]);
    $this->c['community']->users()->detach($this->c['member']->id);
    Sanctum::actingAs($this->c['member'], ['reports:read']);

    expect(array_column($this->getJson(ApiRoutes::path(ApiRoutes::USER_MODERATION_DECISIONS))->assertOk()->json('data'), 'cuid'))->toBe([$case->cuid]);
});

test('the list has pages, and needs reports:read, which a new token does not have', function () {
    foreach ([1, 2, 3] as $days) {
        mdaDecided($this->c['member'], KnowiiModerationContentAction::Removed, $days);
    }
    $path = ApiRoutes::path(ApiRoutes::USER_MODERATION_DECISIONS);

    Sanctum::actingAs($this->c['member'], ['reports:read']);
    $page = $this->getJson($path.'?limit=2&offset=2')->assertOk();
    expect($page->json('data'))->toHaveCount(1)
        ->and($page->json('metadata.pagination.totalCount'))->toBe(3);

    expect(Jetstream::$defaultPermissions)->not->toContain('reports:read');
    foreach ([['moderation:read', 'user:read'], ['reports:write']] as $abilities) {
        Sanctum::actingAs($this->c['member'], $abilities);
        $this->getJson($path)->assertForbidden();
    }
});

test('the copy of a removed direct message reaches a token only with messages:read too', function () {
    $case = mdaDecided($this->c['member'], KnowiiModerationContentAction::Removed, 1, [
        'item_kind' => KnowiiReportItemKind::DirectMessage, 'post_id' => null, 'space_id' => null, 'content_title' => null, 'content_copy' => 'Qxmda a private line',
    ]);

    Sanctum::actingAs($this->c['member'], ['reports:read']);
    $hidden = $this->getJson(ApiRoutes::path(ApiRoutes::USER_MODERATION_DECISIONS))->assertOk();
    Sanctum::actingAs($this->c['member'], ['reports:read', 'messages:read']);
    $shown = $this->getJson(ApiRoutes::path(ApiRoutes::USER_MODERATION_DECISIONS))->assertOk();

    expect($hidden->json('data.0.cuid'))->toBe($case->cuid)
        ->and(array_keys($hidden->json('data.0')))->toEqualCanonicalizing(MDA_KEYS)
        ->and($hidden->json('data.0.content_copy'))->toBeNull()
        ->and((string) $hidden->getContent())->not->toContain('Qxmda a private line')
        ->and($shown->json('data.0.content_copy'))->toBe('Qxmda a private line');
});
