<?php

use App\Contracts\Reports\ReportsContent;
use App\Contracts\Reports\WithdrawsReports;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiModerationGround;
use App\Enums\KnowiiReportItemKind;
use App\Enums\KnowiiReportReason;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\ChatMessage;
use App\Models\Community;
use App\Models\Conversation;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Report;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/*
 * The reports in the exports (#1394, slice R1b, section 10.3 of the reports design): `reports.json` of the member export
 * and `moderation.json` of the community export.
 */

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
    Storage::fake('public');

    $this->owner = User::factory()->create();
    $this->author = User::factory()->create();
    $this->ana = User::factory()->create();
    $this->ben = User::factory()->create();
    $this->carl = User::factory()->create();
    $this->community = Community::factory()->create(['owner_id' => $this->owner->id]);
    foreach ([$this->author, $this->ana, $this->ben, $this->carl] as $user) {
        $this->community->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);
    }
    $this->space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->community->id]))->create();
});

/**
 * A case on a post of the author, with one report per [reporter, text]
 *
 * @param  list<array{0: User, 1: string}>  $reports
 */
function rexPostCase(User $author, Space $space, ?KnowiiModerationContentAction $action, array $reports, ?User $decider = null): ModerationCase
{
    $post = Post::factory()->inSpace($space)->create(['author_id' => $author->id]);
    $factory = ModerationCase::factory()->onPost($post);
    $case = ($action === null ? $factory : $factory->decided($action, $decider))->create();
    foreach ($reports as [$reporter, $text]) {
        Report::factory()->on($case)->by($reporter)->create(['reason' => KnowiiReportReason::Harassment, 'text' => $text]);
    }

    return $case;
}

/**
 * A case on a direct message of the author in a conversation of these people, with a report of the reporter. A one-to-one
 * conversation has its direct key.
 *
 * @param  list<User>  $people
 */
function rexDirectCase(Community $community, User $author, array $people, User $reporter, string $text, KnowiiModerationContentAction $action = KnowiiModerationContentAction::Kept, bool $oneToOne = false): ModerationCase
{
    $conversation = Conversation::create(['community_id' => $community->id, 'created_by' => $author->id, 'direct_key' => $oneToOne ? Conversation::directKey($people[0], $people[1]) : null]);
    $conversation->participants()->attach(array_map(static fn (User $user): int => $user->id, $people));
    $message = ChatMessage::factory()->state(['space_id' => null, 'conversation_id' => $conversation->id, 'community_id' => $community->id, 'author_id' => $author->id, 'body' => 'A private line'])->create();
    $case = ModerationCase::factory()->decided($action)->create([
        'item_kind' => KnowiiReportItemKind::DirectMessage, 'post_id' => null, 'chat_message_id' => $message->id, 'conversation_id' => $conversation->id,
        'community_id' => $community->id, 'item_cuid' => $message->cuid, 'space_id' => null, 'author_id' => $author->id,
        'content_title' => null, 'content_copy' => 'A private line',
    ]);
    Report::factory()->on($case)->by($reporter)->create(['reason' => KnowiiReportReason::Harassment, 'text' => $text]);

    return $case;
}

/**
 * A report of the person on the item, through the action, so that it stores what it stores: its open case
 */
function rexReported(Community $community, User $reporter, Post $post): ModerationCase
{
    return app(ReportsContent::class)->report($reporter, $community, ['item_kind' => 'post', 'item_cuid' => $post->cuid, 'reason' => 'harassment'])->moderationCase;
}

/**
 * Runs an export command and reads the zip file that it prints
 *
 * @param  array<string, string|bool>  $arguments
 * @return array<string, string> the content of each file of the zip, by name
 */
function rexRun(string $command, array $arguments): array
{
    expect(Artisan::call($command, $arguments))->toBe(0);
    $zip = new ZipArchive;
    expect($zip->open(trim(Artisan::output())))->toBeTrue();
    $files = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $files[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
    }
    $zip->close();

    return $files;
}

test('the export of a member lists the reports that they sent, with their text and the result, and nothing of another reporter', function () {
    $removed = rexPostCase($this->author, $this->space, KnowiiModerationContentAction::Removed, [[$this->ana, 'Qxrex words of Ana'], [$this->ben, 'Qxrex words of Ben']], $this->owner);
    $removed->forceFill(['note' => 'Qxrex note of the team'])->save();
    $open = rexPostCase($this->author, $this->space, null, [[$this->ana, 'Qxrex open words of Ana']]);

    $files = rexRun('users:export', ['email' => $this->ana->email]);
    $sent = collect(json_decode($files['reports.json'], true)['reports_you_sent'])->keyBy('item');

    expect($sent)->toHaveCount(2)
        ->and(array_keys($sent[$removed->item_cuid]))->toBe(['cuid', 'community', 'community_slug', 'item_kind', 'item', 'reason', 'text', 'good_faith', 'result', 'created_at', 'closed_at', 'withdrawn_at'])
        ->and($files['reports.json'])->not->toContain($this->owner->cuid)->not->toContain('Qxrex note of the team')
        ->and($sent[$removed->item_cuid])->toMatchArray([
            'community' => $this->community->cuid, 'item_kind' => 'post', 'reason' => 'harassment', 'text' => 'Qxrex words of Ana', 'good_faith' => false, 'result' => 'removed',
        ])
        ->and($sent[$removed->item_cuid]['closed_at'])->not->toBeNull()
        ->and($sent[$open->item_cuid])->toMatchArray(['text' => 'Qxrex open words of Ana', 'result' => 'open', 'closed_at' => null, 'withdrawn_at' => null])
        ->and($files['reports.json'])->not->toContain('Qxrex words of Ben')->not->toContain($this->ben->cuid)->not->toContain('policy_spam')
        ->and($files['README.txt'])->toContain('reports.json: the reports that you sent');
});

test('the export of an author holds the reports about their content with the result, and no reporter cuid or text', function () {
    $removed = rexPostCase($this->author, $this->space, KnowiiModerationContentAction::Removed, [[$this->ana, 'Qxrex words of Ana'], [$this->ben, 'Qxrex words of Ben']], $this->owner);
    $kept = rexPostCase($this->author, $this->space, KnowiiModerationContentAction::Kept, [[$this->carl, 'Qxrex words of Carl']], $this->owner);
    $profile = ModerationCase::factory()->decided(KnowiiModerationContentAction::Kept, $this->owner)->create([
        'item_kind' => KnowiiReportItemKind::Profile, 'post_id' => null, 'profile_user_id' => $this->author->id, 'community_id' => $this->community->id,
        'item_cuid' => $this->author->cuid, 'space_id' => null, 'author_id' => $this->author->id, 'member_removed' => true, 'ground' => KnowiiModerationGround::CommunityRules,
        'note' => 'Qxrex note to the author', 'content_title' => $this->author->name, 'content_copy' => 'Username: '.$this->author->username,
    ]);
    Report::factory()->on($profile)->by($this->ana)->create(['reason' => KnowiiReportReason::Other, 'text' => 'Qxrex profile words of Ana']);

    $files = rexRun('users:export', ['email' => $this->author->email]);
    $reports = json_decode($files['reports.json'], true);
    $about = collect($reports['reports_about_you']);
    $decisions = collect($reports['decisions_about_you'])->keyBy('item');

    expect($about)->toHaveCount(4)
        ->and($about->where('item', $removed->item_cuid)->pluck('result')->all())->toBe(['removed', 'removed'])
        ->and($about->firstWhere('item', $kept->item_cuid))->toMatchArray(['item_kind' => 'post', 'reason' => 'harassment', 'result' => 'kept', 'community' => $this->community->cuid])
        ->and($about->firstWhere('item', $this->author->cuid))->toMatchArray(['item_kind' => 'profile', 'reason' => 'other', 'result' => 'removed_from_community'])
        ->and(array_keys($about->first()))->toBe(['community', 'community_slug', 'item_kind', 'item', 'reason', 'result', 'created_at'])
        // A decision that acts on the author: the removal of the post and the removal from the community, never a "keep"
        ->and($decisions->keys()->sort()->values()->all())->toBe(collect([$removed->item_cuid, $this->author->cuid])->sort()->values()->all())
        ->and($decisions[$removed->item_cuid])->toMatchArray(['cuid' => $removed->cuid, 'source' => 'report', 'content_action' => 'removed', 'member_removed' => false, 'ground' => 'policy_spam', 'content_copy' => $removed->content_copy])
        ->and($decisions[$this->author->cuid])->toMatchArray(['content_action' => 'kept', 'member_removed' => true, 'ground' => 'community_rules', 'note' => 'Qxrex note to the author'])
        ->and($decisions[$this->author->cuid]['decided_at'])->not->toBeNull();

    $all = implode("\n", $files);
    foreach ([$this->ana, $this->ben, $this->carl, $this->owner] as $person) {
        expect($all)->not->toContain($person->cuid)->not->toContain($person->username);
    }
    expect($all)->not->toContain('Qxrex words of')->not->toContain('Qxrex profile words')->not->toContain('good_faith')->not->toContain('decided_by')
        ->and($files['README.txt'])->toContain('5. Who reported your content or your profile, and what they wrote. A report whose case is still open is left out. So is a report on an item that few members could read: when the members other than you who could read it, at the time of the report or today, are not more than the people who reported it (for example a direct message between two people). A report on an item whose conversation or space is gone is left out too. Telling these would show who reported.');
});

test('the export of an author leaves out an open report and a report on a direct message whose reporters are all the other people of its conversation', function () {
    $open = rexPostCase($this->author, $this->space, null, [[$this->ana, 'Qxrex open words']]);
    $oneToOne = rexDirectCase($this->community, $this->author, [$this->author, $this->ana], $this->ana, 'Qxrex one to one', oneToOne: true);
    // A group of three where the third person left: two people now
    $groupOfTwo = rexDirectCase($this->community, $this->author, [$this->author, $this->ana, $this->ben], $this->ana, 'Qxrex group of two');
    Conversation::query()->findOrFail($groupOfTwo->conversation_id)->participants()->detach($this->ben->id);
    // A conversation that is gone: nobody can count its people
    $gone = rexDirectCase($this->community, $this->author, [$this->author, $this->ana, $this->ben], $this->ana, 'Qxrex conversation gone');
    $gone->forceFill(['conversation_id' => null])->save();
    // A group of three where both other people reported
    $groupAllReported = rexDirectCase($this->community, $this->author, [$this->author, $this->ana, $this->ben], $this->ana, 'Qxrex both reported');
    Report::factory()->on($groupAllReported)->by($this->ben)->create(['text' => 'Qxrex both reported too']);
    // A group of three with one report, and a group of four with two reports: one other person did not report
    $groupOfThree = rexDirectCase($this->community, $this->author, [$this->author, $this->ana, $this->ben], $this->ben, 'Qxrex group of three');
    $groupOfFour = rexDirectCase($this->community, $this->author, [$this->author, $this->ana, $this->ben, $this->carl], $this->ana, 'Qxrex group of four');
    Report::factory()->on($groupOfFour)->by($this->ben)->create(['text' => 'Qxrex group of four too']);
    $removedOneToOne = rexDirectCase($this->community, $this->author, [$this->author, $this->carl], $this->carl, 'Qxrex removed', KnowiiModerationContentAction::Removed, oneToOne: true);

    $reports = json_decode(rexRun('users:export', ['email' => $this->author->email])['reports.json'], true);

    expect(array_column($reports['reports_about_you'], 'item'))->toBe([$groupOfThree->item_cuid, $groupOfFour->item_cuid, $groupOfFour->item_cuid])
        ->and($reports['reports_about_you'][0])->toMatchArray(['item_kind' => 'direct_message', 'result' => 'kept'])
        ->and(json_encode($reports['reports_about_you']))->not->toContain($open->item_cuid)->not->toContain($oneToOne->item_cuid)->not->toContain($groupOfTwo->item_cuid)
        ->not->toContain($gone->item_cuid)->not->toContain($groupAllReported->item_cuid)
        // The removal itself reaches the author as a decision, as the statement of reasons does
        ->and(array_column($reports['decisions_about_you'], 'item'))->toBe([$removedOneToOne->item_cuid])
        ->and(json_encode($reports))->not->toContain($this->ana->cuid)->not->toContain($this->ben->cuid)->not->toContain($this->carl->cuid)->not->toContain('Qxrex');
});

test('a report withdrawn from a case that the operator holds stays in the export of its reporter until the release', function () {
    $case = rexPostCase($this->author, $this->space, null, [[$this->ana, 'Qxrex withdrawn words']]);
    $case->forceFill(['held_at' => now()])->save();
    $report = Report::query()->where('moderation_case_id', $case->id)->sole();
    app(WithdrawsReports::class)->withdraw($this->ana, $this->community, $report);

    $files = rexRun('users:export', ['email' => $this->ana->email]);
    $sent = json_decode($files['reports.json'], true)['reports_you_sent'];

    expect($sent)->toHaveCount(1)
        ->and($sent[0])->toMatchArray(['item' => $case->item_cuid, 'text' => 'Qxrex withdrawn words', 'result' => 'withdrawn'])
        ->and($sent[0]['withdrawn_at'])->not->toBeNull()
        ->and($files['README.txt'])->toContain('A report that you withdrew while the operator keeps its case, for a contest or a request of an authority, stays with the case and in reports.json until the operator releases the case.');

    expect(Artisan::call('moderation-cases:hold', ['case' => $case->cuid, '--release' => true]))->toBe(0);
    expect(json_decode(rexRun('users:export', ['email' => $this->ana->email])['reports.json'], true)['reports_you_sent'])->toBe([]);
});

test('the export of an author leaves out a report on an item that few people could read, at the time of the report or today', function () {
    // A community of two people: the owner reports a post of the only member, and the community grows after the report
    $small = Community::factory()->create(['owner_id' => $this->owner->id]);
    $small->users()->attach($this->author, ['role' => KnowiiCommunityMemberRole::Member]);
    $smallSpace = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $small->id]))->create(['visibility' => KnowiiSpaceVisibility::Members]);
    $grew = rexReported($small, $this->owner, Post::factory()->inSpace($smallSpace)->create(['author_id' => $this->author->id]));
    foreach ([$this->ana, $this->ben, $this->carl] as $user) {
        $small->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);
    }
    // A space for one access group that shrank after the report: Ana and the owner reported, Ben and Carl left the group
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Buyers']);
    $group->members()->attach([$this->author->id, $this->ana->id, $this->ben->id, $this->carl->id]);
    $groupSpace = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->community->id]))->create(['visibility' => KnowiiSpaceVisibility::Groups]);
    $groupSpace->accessGroups()->attach($group);
    $shrankPost = Post::factory()->inSpace($groupSpace)->create(['author_id' => $this->author->id]);
    $shrank = rexReported($this->community, $this->ana, $shrankPost);
    rexReported($this->community, $this->owner, $shrankPost);
    // The same two reports in a space of all the members: four other readers
    $largePost = Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]);
    $large = rexReported($this->community, $this->ana, $largePost);
    rexReported($this->community, $this->owner, $largePost);
    // A post whose space is gone: nobody can count its readers
    $spaceGone = rexReported($this->community, $this->ana, Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]));
    $group->members()->detach([$this->ben->id, $this->carl->id]);
    foreach ([$grew, $shrank, $large, $spaceGone] as $case) {
        $case->forceFill(['status' => 'decided', 'content_action' => 'kept', 'decided_at' => now(), 'closed_at' => now()])->save();
    }
    $spaceGone->forceFill(['space_id' => null])->save();

    $about = json_decode(rexRun('users:export', ['email' => $this->author->email])['reports.json'], true)['reports_about_you'];

    expect(array_column($about, 'item'))->toBe([$large->item_cuid, $large->item_cuid])
        ->and(Report::query()->where('moderation_case_id', $grew->id)->value('readers_at_report'))->toBe(1)
        ->and(Report::query()->where('moderation_case_id', $shrank->id)->pluck('readers_at_report')->all())->toBe([4, 4]);
});

test('the count of readers of a withdrawn report does not hide the reports that stand', function () {
    $case = rexPostCase($this->author, $this->space, KnowiiModerationContentAction::Kept, [[$this->ana, 'Qxrex standing']], $this->owner);
    Report::query()->where('moderation_case_id', $case->id)->update(['readers_at_report' => 4]);
    Report::factory()->on($case)->by($this->ben)->create(['readers_at_report' => 1, 'withdrawn_at' => now()]);
    $case->forceFill(['held_at' => now()])->save();

    $about = json_decode(rexRun('users:export', ['email' => $this->author->email])['reports.json'], true)['reports_about_you'];

    expect(array_column($about, 'item'))->toBe([$case->item_cuid]);
});

test('the owner of the community does not count as a reader of their own item: an author who became the owner', function () {
    $community = Community::factory()->create(['owner_id' => $this->owner->id]);
    foreach ([$this->author, $this->ana] as $user) {
        $community->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);
    }
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['visibility' => KnowiiSpaceVisibility::Members]);
    $case = rexPostCase($this->author, $space, KnowiiModerationContentAction::Kept, [[$this->ana, 'Qxrex words']], $this->owner);
    // The owner and Ana could read the post at the report
    Report::query()->where('moderation_case_id', $case->id)->update(['readers_at_report' => 2]);
    $community->users()->detach($this->author->id);
    $community->forceFill(['owner_id' => $this->author->id])->save();
    $community->users()->detach($this->owner->id);

    $about = json_decode(rexRun('users:export', ['email' => $this->author->email])['reports.json'], true)['reports_about_you'];

    expect($about)->toBe([]);
});

test('the export of a person of the team lists the decisions that they made, without the author, the copy or a reporter', function () {
    $removed = rexPostCase($this->author, $this->space, KnowiiModerationContentAction::Removed, [[$this->ana, 'Qxrex words of Ana']], $this->carl);
    $removed->forceFill(['ground' => KnowiiModerationGround::CommunityRules, 'note' => 'Qxrex rule 3: no selling.', 'member_removed' => true])->save();
    $kept = rexPostCase($this->ben, $this->space, KnowiiModerationContentAction::Kept, [[$this->ana, 'Qxrex kept words']], $this->carl);
    // The decision of another person of the team, and an open case
    rexPostCase($this->author, $this->space, KnowiiModerationContentAction::Kept, [[$this->ben, 'Qxrex other words']], $this->owner);
    rexPostCase($this->author, $this->space, null, [[$this->ana, 'Qxrex open words']]);
    // A profile case: its item is the member, so the export does not name it
    $profile = ModerationCase::factory()->decided(KnowiiModerationContentAction::Kept, $this->carl)->create([
        'item_kind' => KnowiiReportItemKind::Profile, 'post_id' => null, 'profile_user_id' => $this->author->id, 'community_id' => $this->community->id,
        'item_cuid' => $this->author->cuid, 'space_id' => null, 'author_id' => $this->author->id, 'member_removed' => true, 'ground' => KnowiiModerationGround::PolicyImpersonation,
        'content_title' => $this->author->name, 'content_copy' => 'Username: '.$this->author->username,
    ]);

    $files = rexRun('users:export', ['email' => $this->carl->email]);
    $rows = collect(json_decode($files['reports.json'], true)['decisions_you_made']);
    $made = $rows->whereNotNull('item')->keyBy('item');

    expect($rows)->toHaveCount(3)
        ->and($rows->firstWhere('cuid', $profile->cuid))->toMatchArray(['item_kind' => 'profile', 'item' => null, 'content_action' => 'kept', 'member_removed' => true, 'ground' => 'policy_impersonation'])
        ->and($made->keys()->sort()->values()->all())->toBe(collect([$removed->item_cuid, $kept->item_cuid])->sort()->values()->all())
        ->and(array_keys($made[$removed->item_cuid]))->toBe(['cuid', 'community', 'community_slug', 'item_kind', 'item', 'content_action', 'member_removed', 'ground', 'note', 'decided_at'])
        ->and($made[$removed->item_cuid])->toMatchArray([
            'cuid' => $removed->cuid, 'community' => $this->community->cuid, 'item_kind' => 'post', 'content_action' => 'removed', 'member_removed' => true,
            'ground' => 'community_rules', 'note' => 'Qxrex rule 3: no selling.',
        ])
        ->and($made[$removed->item_cuid]['decided_at'])->not->toBeNull()
        ->and($made[$kept->item_cuid])->toMatchArray(['content_action' => 'kept', 'ground' => null, 'note' => null])
        ->and($files['README.txt'])->toContain('the decisions that you made as a person of the team of a community (the item, what was done, the rule, your note and the date, never the author, the content or who reported; the member of a profile is left out)');

    $reports = $files['reports.json'];
    foreach ([$this->author, $this->ben, $this->ana, $this->owner] as $person) {
        expect(str_contains($reports, $person->cuid))->toBeFalse('reports.json names '.$person->cuid)
            ->and(str_contains($reports, $person->username))->toBeFalse('reports.json names '.$person->username);
    }
    foreach (['Qxrex words of Ana', 'Qxrex kept words', 'Qxrex other words', 'Qxrex open words', (string) $removed->content_copy] as $text) {
        expect(str_contains($reports, $text))->toBeFalse('reports.json holds '.$text);
    }
});

test('the community export holds the cases with their reporters and texts, and a case of a direct message only with the option', function () {
    $removed = rexPostCase($this->author, $this->space, KnowiiModerationContentAction::Removed, [[$this->ana, 'Qxrex words of Ana'], [$this->ben, 'Qxrex words of Ben']], $this->owner);
    $open = rexPostCase($this->author, $this->space, null, [[$this->carl, 'Qxrex open words of Carl']]);
    $direct = rexDirectCase($this->community, $this->author, [$this->author, $this->ana], $this->ana, 'Qxrex direct words', oneToOne: true);
    // A case of a direct message whose conversation is gone is still a case of a direct message
    $directGone = rexDirectCase($this->community, $this->author, [$this->author, $this->ana, $this->ben], $this->ben, 'Qxrex words of a gone conversation');
    $directGone->forceFill(['conversation_id' => null])->save();
    // Another community: nothing of it may leak
    $elsewhere = ModerationCase::factory()->create(['content_copy' => 'Qxrex copy of another community']);

    $without = rexRun('communities:export', ['slug' => $this->community->slug]);
    $cases = collect(json_decode($without['moderation.json'], true)['moderation_cases'])->keyBy('item');

    expect($cases->keys()->sort()->values()->all())->toBe(collect([$removed->item_cuid, $open->item_cuid])->sort()->values()->all())
        ->and($cases[$removed->item_cuid])->toMatchArray([
            'cuid' => $removed->cuid, 'item_kind' => 'post', 'author' => $this->author->cuid, 'source' => 'report', 'status' => 'decided',
            'content_action' => 'removed', 'member_removed' => false, 'ground' => 'policy_spam', 'decided_by' => $this->owner->cuid, 'content_copy' => $removed->content_copy,
        ])
        ->and(array_column($cases[$removed->item_cuid]['reports'], 'reporter'))->toBe([$this->ana->cuid, $this->ben->cuid])
        ->and(array_column($cases[$removed->item_cuid]['reports'], 'text'))->toBe(['Qxrex words of Ana', 'Qxrex words of Ben'])
        ->and($cases[$open->item_cuid])->toMatchArray(['status' => 'open', 'content_action' => null, 'decided_by' => null, 'decided_at' => null])
        ->and($without['moderation.json'])->not->toContain($direct->item_cuid)->not->toContain($direct->cuid)->not->toContain('Qxrex direct words')
        ->and($without['moderation.json'])->not->toContain($directGone->item_cuid)->not->toContain('Qxrex words of a gone conversation')
        ->and(implode("\n", $without))->not->toContain('Qxrex copy of another community')->not->toContain($elsewhere->cuid)
        ->and($without['README.txt'])->toContain('moderation.json: the reports of the members and the decisions of the team')
        ->and($without['README.txt'])->toContain('the copy of the content (for a profile, the fields that members could see) as it was at the first report')
        ->and($without['README.txt'])->toContain('3. The data of other communities, the avatars and profile fields of the members (a reported profile has its copy in moderation.json), the mentions and the read markers.')
        ->and($without['README.txt'])->toContain('1. The direct messages, the reactions to them and the reports on them: they are private between their participants.');

    $with = json_decode(rexRun('communities:export', ['slug' => $this->community->slug, '--with-direct-messages' => true])['moderation.json'], true);
    $directRow = collect($with['moderation_cases'])->firstWhere('item', $direct->item_cuid);

    expect($with['moderation_cases'])->toHaveCount(4)
        ->and(collect($with['moderation_cases'])->firstWhere('item', $directGone->item_cuid)['reports'][0]['text'])->toBe('Qxrex words of a gone conversation')
        ->and($directRow)->toMatchArray(['item_kind' => 'direct_message', 'author' => $this->author->cuid])
        ->and($directRow['reports'][0])->toMatchArray(['reporter' => $this->ana->cuid, 'text' => 'Qxrex direct words']);
});

test('the community export leaves out the cases about the content of the owner, and keeps a case of a deleted author', function () {
    $mine = rexPostCase($this->author, $this->space, KnowiiModerationContentAction::Kept, [[$this->ana, 'Qxrex words about the new owner']], $this->owner);
    $deleted = rexPostCase($this->carl, $this->space, null, [[$this->ben, 'Qxrex words about a deleted account']]);
    $deleted->forceFill(['author_id' => null])->save();
    // The author becomes the owner after the report
    $this->community->users()->detach($this->author);
    $this->community->forceFill(['owner_id' => $this->author->id])->save();
    $this->community->users()->attach($this->owner, ['role' => KnowiiCommunityMemberRole::Admin]);

    $files = rexRun('communities:export', ['slug' => $this->community->slug]);
    $cases = json_decode($files['moderation.json'], true)['moderation_cases'];

    expect(array_column($cases, 'item'))->toBe([$deleted->item_cuid])
        ->and($cases[0]['author'])->toBeNull()
        ->and($files['moderation.json'])->not->toContain($mine->item_cuid)->not->toContain($this->ana->cuid)->not->toContain('Qxrex words about the new owner')
        ->and($files['README.txt'])->toContain('4. The reports about the content and the profile of the owner: an author never reads who reported them.');
});

test('the community export names a reporter who left with their username and name, and a deleted one as null', function () {
    $case = rexPostCase($this->author, $this->space, null, [[$this->ana, 'Qxrex left'], [$this->ben, 'Qxrex deleted']]);
    $this->community->users()->detach($this->ana);
    Report::query()->where('reporter_id', $this->ben->id)->update(['reporter_id' => null]);

    $reports = json_decode(rexRun('communities:export', ['slug' => $this->community->slug])['moderation.json'], true)['moderation_cases'][0]['reports'];

    expect($reports[0])->toMatchArray(['reporter' => $this->ana->cuid, 'reporter_details' => ['username' => $this->ana->username, 'name' => $this->ana->name]])
        ->and($reports[1]['reporter'])->toBeNull()
        ->and($case->reports()->count())->toBe(2);
});
