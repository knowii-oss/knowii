<?php

use App\Contracts\Reports\ClosesModerationCases;
use App\Contracts\Reports\ReportsContent;
use App\Contracts\Reports\WithdrawsReports;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\ModerationCases\ModerationCasesChanged;
use App\Jobs\TellAboutModerationCases;
use App\Models\AccessGroup;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Report;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/*
 * The live update of the queue of the team (#1394, slice R2a of the reports design, section 8.3): a new case, a new person
 * on a case, a withdrawn report and the close of the cases whose item went send ModerationCasesChanged to the private
 * channel of each person who may decide on the case, with the cuid of the community only.
 */

beforeEach(function () {
    Mail::fake();
    Event::fake([ModerationCasesChanged::class]);
    $this->c = communityWithMembers();
    $community = $this->c['community'];
    $this->author = User::factory()->withUserProfile()->create();
    $this->secondReporter = User::factory()->withUserProfile()->create();
    foreach ([$this->author, $this->secondReporter] as $user) {
        $community->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);
    }
    $this->group = SpaceGroup::factory()->create(['community_id' => $community->id]);
    $this->space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members, 'posting_policy' => KnowiiSpacePostingPolicy::Members]);
    $this->post = Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]);
});

function mccReport(User $user, Post $post): Report
{
    return app(ReportsContent::class)->report($user, test()->c['community'], ['item_kind' => 'post', 'item_cuid' => $post->cuid, 'reason' => 'spam']);
}

/**
 * The channels of each event sent, in the order of the events
 *
 * @return list<list<string>>
 */
function mccChannels(): array
{
    return Event::dispatched(ModerationCasesChanged::class)
        ->map(static fn (array $arguments): array => array_map(static fn (PrivateChannel $channel): string => $channel->name, $arguments[0]->broadcastOn()))
        ->values()
        ->all();
}

/**
 * The private channels of the given people
 *
 * @param  list<User>  $users
 * @return list<string>
 */
function mccChannelsOf(array $users): array
{
    return array_map(static fn (User $user): string => 'private-user.'.$user->cuid, $users);
}

test('a new case and a new person on it update the queue of the people who may decide; the same person again does not', function () {
    $deciders = mccChannelsOf([$this->c['owner'], $this->c['admin'], $this->c['moderator']]);

    mccReport($this->c['member'], $this->post);
    mccReport($this->c['member'], $this->post);
    mccReport($this->secondReporter, $this->post);

    $channels = mccChannels();
    expect($channels)->toHaveCount(2)
        ->and($channels[0])->toEqualCanonicalizing($deciders)
        ->and($channels[1])->toEqualCanonicalizing($deciders);

    $event = Event::dispatched(ModerationCasesChanged::class)->first()[0];
    expect($event->broadcastWith())->toBe(['community_cuid' => $this->c['community']->cuid])
        ->and($event->broadcastAs())->toBe('moderation_cases.changed')
        ->and($event->broadcastQueue())->toBe('broadcasts')
        ->and((string) json_encode($event->broadcastWith()))->not->toContain($this->c['member']->cuid);
});

test('the update goes only to the people who may decide: not the author, not a moderator outside the groups space, not a moderator without the right', function () {
    $groups = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Groups, 'posting_policy' => KnowiiSpacePostingPolicy::Members]);
    $accessGroup = AccessGroup::query()->create(['community_id' => $this->c['community']->id, 'name' => 'Buyers']);
    $groups->accessGroups()->attach($accessGroup);
    $accessGroup->members()->attach([$this->author->id, $this->c['member']->id]);
    $hidden = Post::factory()->inSpace($groups)->create(['author_id' => $this->author->id]);

    mccReport($this->c['member'], $hidden);

    $community = $this->c['community'];
    $community->update(['moderator_permissions' => [...$community->moderatorPermissions(), 'delete_content' => false]]);
    mccReport($this->c['member'], $this->post);

    expect(mccChannels())->toBe([
        mccChannelsOf([$this->c['owner'], $this->c['admin']]),
        mccChannelsOf([$this->c['owner'], $this->c['admin']]),
    ]);
});

test('a withdrawn report updates the queue, also when the case goes with it', function () {
    $first = mccReport($this->c['member'], $this->post);
    $second = mccReport($this->secondReporter, $this->post);

    app(WithdrawsReports::class)->withdraw($this->secondReporter, $this->c['community'], $second);
    app(WithdrawsReports::class)->withdraw($this->c['member'], $this->c['community'], $first);

    expect(ModerationCase::query()->count())->toBe(0)
        ->and(mccChannels())->toHaveCount(4)
        ->and(mccChannels()[3])->toEqualCanonicalizing(mccChannelsOf([$this->c['owner'], $this->c['admin'], $this->c['moderator']]));
});

test('the close of the cases whose item went sends one update per community; a dry run and an open item send none', function () {
    $other = communityWithMembers();
    $otherSpace = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $other['community']->id]))->create(['visibility' => KnowiiSpaceVisibility::Members]);
    $gone = [
        ModerationCase::factory()->onPost($this->post)->create(),
        ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]))->create(),
        ModerationCase::factory()->onPost(Post::factory()->inSpace($otherSpace)->create(['author_id' => $other['member']->id]))->create(),
    ];
    $stays = ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]))->create();
    foreach ($gone as $case) {
        Post::query()->whereKey($case->post_id)->delete();
    }

    expect(app(ClosesModerationCases::class)->closeGone(dryRun: true))->toBe(3)
        ->and(mccChannels())->toBe([]);

    expect(app(ClosesModerationCases::class)->closeGone())->toBe(3)
        ->and($stays->fresh()?->isOpen())->toBeTrue();
    $channels = mccChannels();
    expect($channels)->toHaveCount(2)
        ->and($channels)->toContain(mccChannelsOf([$this->c['owner'], $this->c['admin'], $this->c['moderator']]))
        ->and($channels)->toContain(mccChannelsOf([$other['owner'], $other['admin'], $other['moderator']]));
});

test('the nightly close reads the team of a community once: its queries do not grow with the number of closed cases', function () {
    // The messages about the decisions are written in a job of their own (#1480)
    Queue::fake([TellAboutModerationCases::class]);
    $close = function (int $cases): int {
        for ($i = 0; $i < $cases; $i++) {
            $post = Post::factory()->inSpace($this->space)->create(['author_id' => User::factory()->create()->id]);
            ModerationCase::factory()->onPost($post)->create();
            Post::query()->whereKey($post->id)->delete();
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(app(ClosesModerationCases::class)->closeGone())->toBe($cases);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    expect($close(20))->toBe($close(2))
        ->and(mccChannels())->toHaveCount(2);
});

test('the nightly close reads the people who may decide in a fixed number of queries, whatever the number of communities and the size of their teams', function () {
    // The messages about the decisions are written in a job of their own (#1480)
    Queue::fake([TellAboutModerationCases::class]);
    $close = function (int $communities, int $extraModerators): int {
        $expected = [];
        for ($i = 0; $i < $communities; $i++) {
            $c = communityWithMembers();
            for ($m = 0; $m < $extraModerators; $m++) {
                $c['community']->users()->attach(User::factory()->create(), ['role' => KnowiiCommunityMemberRole::Moderator]);
            }
            $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $c['community']->id]))->create(['visibility' => KnowiiSpaceVisibility::Members]);
            $post = Post::factory()->inSpace($space)->create(['author_id' => $c['member']->id]);
            ModerationCase::factory()->onPost($post)->create();
            Post::query()->whereKey($post->id)->delete();
            $expected[] = 3 + $extraModerators;
        }
        Event::fake([ModerationCasesChanged::class]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(app(ClosesModerationCases::class)->closeGone())->toBe($communities);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        expect(collect(mccChannels())->map(static fn (array $channels): int => count($channels))->all())->toEqualCanonicalizing($expected);

        return $queries;
    };

    $one = $close(1, 0);
    expect($close(5, 0))->toBe($one)
        ->and($close(3, 4))->toBe($one)
        ->and($one)->toBeLessThanOrEqual(4);
});
