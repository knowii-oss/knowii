<?php

use App\Contracts\Comments\HoldsComments;
use App\Contracts\Quizzes\SavesQuizzes;
use App\Contracts\Search\BuildsSearch;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiSearchKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event as EventModel;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\CommunityMemberQuery;
use App\Support\Search\SearchIndex;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

/*
 * A search answers as if everything that the reader cannot open did not exist (#123, ADR 0099): for each reader and each kind, the results
 * and their number are the items that the policies open, one by one. Every item of the community holds the same word.
 */

const SEARCH_WORD = 'kumquat';

beforeEach(function () {
    Queue::fake();
    Sleep::fake();
    $this->withoutMiddleware(ThrottleRequests::class);
    searchReachSetUp($this->c = communityWithMembers(KnowiiCommunityVisibility::Public));
});

/**
 * A community with each kind of space for each kind of reader, and the readers of the design (2.1)
 *
 * @param  array<string, Community|User>  $c
 */
function searchReachSetUp(array $c): void
{
    $test = test();
    $community = $c['community'];
    $group = SpaceGroup::factory()->create(['community_id' => $community->id]);
    $test->staff = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Staff']);
    $other = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Nobody']);

    $spaces = [];
    $readers = ['public' => [KnowiiSpaceVisibility::Public, null], 'members' => [KnowiiSpaceVisibility::Members, null], 'staff' => [KnowiiSpaceVisibility::Groups, $test->staff], 'nobody' => [KnowiiSpaceVisibility::Groups, $other]];
    foreach ($readers as $who => [$visibility, $opens]) {
        foreach ([KnowiiSpaceType::Discussion, KnowiiSpaceType::Course, KnowiiSpaceType::Pages, KnowiiSpaceType::Events, KnowiiSpaceType::Resources] as $type) {
            $space = Space::factory()->inGroup($group)->create(['type' => $type, 'visibility' => $visibility, 'comments_enabled' => true, 'show_locked' => $who === 'nobody', 'name' => ucfirst($type->value).' for '.$who]);
            if ($opens !== null) {
                $space->accessGroups()->attach($opens);
            }
            $spaces[$who][$type->value] = $space;
            searchReachFill($space, $c['owner']);
        }
    }

    $test->spaces = $spaces;
    searchReachIndex();

    $join = static function (array $more = []) use ($community): User {
        $user = User::factory()->withUserProfile()->create($more);
        $community->users()->attach($user, ['role' => 'member']);

        return $user;
    };
    $insider = $join();
    $answered = $join();
    $staffModerator = User::factory()->withUserProfile()->create();
    $community->users()->attach($staffModerator, ['role' => 'moderator']);
    foreach ([$insider, $answered, $staffModerator] as $user) {
        $test->staff->members()->attach($user);
    }
    foreach (Page::query()->where('community_id', $community->id)->whereHas('quiz')->get() as $lesson) {
        lessonQuizAnswered($lesson, $answered);
    }

    $test->readers = [
        'owner' => $c['owner'], 'admin' => $c['admin'], 'moderator' => $c['moderator'], 'moderator of the group' => $staffModerator, 'member' => $c['member'],
        'member of the group' => $insider, 'member of the group who answered the quiz' => $answered, 'hidden member' => $join(['show_in_member_list' => false]),
    ];
}

/**
 * Each kind of item that the space can hold, with comments. Every text holds the word
 */
function searchReachFill(Space $space, User $author): void
{
    $word = ['title' => 'A '.SEARCH_WORD, 'body' => 'Text with '.SEARCH_WORD, 'body_html' => '<p>Text with '.SEARCH_WORD.'</p>'];
    $page = static fn (array $more = []): Page => Page::factory()->inSpace($space)->create([...$word, 'author_id' => $author->id, ...$more]);
    match ($space->type) {
        KnowiiSpaceType::Discussion => searchReachComments(Post::factory()->inSpace($space)->create([...$word, 'author_id' => $author->id]), $author),
        KnowiiSpaceType::Course, KnowiiSpaceType::Pages => (static function () use ($page, $space, $author): void {
            searchReachComments($page(), $author);
            searchReachComments($page(['free_preview' => $space->visibility === KnowiiSpaceVisibility::Groups]), $author);
            $page(['kind' => KnowiiPageKind::Section]);
            if ($space->type === KnowiiSpaceType::Course) {
                foreach ([80, 0] as $passMark) {
                    lessonQuiz($graded = $page(['free_preview' => $space->visibility === KnowiiSpaceVisibility::Groups]), $passMark);
                    searchReachComments($graded, $author);
                }
            }
        })(),
        KnowiiSpaceType::Events => (static function () use ($space, $author): void {
            searchReachComments(EventModel::factory()->inSpace($space)->create(['title' => 'An event', 'host_id' => $author->id, 'state' => KnowiiEventState::Published]), $author);
            EventModel::factory()->inSpace($space)->create(['title' => 'A draft with '.SEARCH_WORD, 'host_id' => $author->id, 'state' => KnowiiEventState::Draft]);
        })(),
        KnowiiSpaceType::Resources => searchReachComments(CommunityResource::factory()->create(['community_id' => $space->community_id, 'space_id' => $space->id]), $author),
        default => throw new LogicException('A new type of space: say what it holds here'),
    };
}

/**
 * The factories write no words
 */
function searchReachIndex(): void
{
    expect(app(BuildsSearch::class)->build()['isComplete'] ?? null)->toBeTrue();
}

/**
 * A comment, an answer below it, and a marker
 */
function searchReachComments(HoldsComments $on, User $author): void
{
    $more = [$on->comments()->getForeignKeyName() => $on->id, 'community_id' => $on->community_id, 'author_id' => $author->id];
    $first = Comment::factory()->create([...$more, 'body' => SEARCH_WORD, 'body_html' => '<p>'.SEARCH_WORD.'</p>', 'post_id' => $more['post_id'] ?? null]);
    Comment::factory()->create([...$more, 'parent_id' => $first->id, 'body' => SEARCH_WORD, 'body_html' => '<p>'.SEARCH_WORD.'</p>', 'post_id' => $more['post_id'] ?? null]);
    Comment::factory()->create([...$more, 'body' => '', 'body_html' => '', 'deleted_at' => now(), 'author_id' => null, 'post_id' => $more['post_id'] ?? null]);
}

/**
 * Every item of a kind that a search could give. A new kind needs its line here
 *
 * @return Collection<int, covariant Post|Page|Comment>
 */
function searchReachItems(KnowiiSearchKind $kind, Community $in): Collection
{
    return match ($kind) {
        KnowiiSearchKind::Post => Post::query()->with(searchReachSpace('space'))->where('community_id', $in->id)->whereNull('deleted_at')->get(),
        KnowiiSearchKind::Page => Page::query()->with(searchReachSpace('space'))->where('community_id', $in->id)->where('kind', KnowiiPageKind::Page)->get(),
        KnowiiSearchKind::Comment => Comment::query()->with(array_merge(...array_map(searchReachSpace(...), ['post.space', 'page.space', 'event.space', 'communityResource.space'])))->where('community_id', $in->id)->whereNull('deleted_at')->get(),
    };
}

/**
 * What the policies read of a space
 *
 * @return list<string>
 */
function searchReachSpace(string $space): array
{
    return [$space.'.community', $space.'.accessGroups', $space.'.spaceGroup.accessGroups'];
}

/**
 * What the policies open to a person, item by item
 *
 * @return list<string>
 */
function searchReachOf(User $reader, KnowiiSearchKind $kind, ?Community $in = null): array
{
    $gate = Gate::forUser(User::query()->findOrFail($reader->id));

    return array_values(searchReachItems($kind, $in ?? test()->c['community'])->filter(static fn (Post|Page|Comment $item): bool => $gate->allows('view', $item))->map(static fn (Post|Page|Comment $item): string => $item->cuid)->all());
}

test('each reader finds the items that the policies open to them, and no other one (#123)', function (string $who, array $numbers) {
    $reader = $this->readers[$who];

    foreach (KnowiiSearchKind::cases() as $index => $kind) {
        $open = searchReachOf($reader, $kind);
        // The numbers say that the policies open more to some readers than to others, so this test compares something
        expect($found = searchFindsAll($reader, $kind, SEARCH_WORD))->toEqualCanonicalizing($open)->toHaveCount($numbers[$index]);

        // The search page has the same ones, in the same order, and the same numbers when it shows every kind
        $tab = ['Post' => 'posts', 'Page' => 'pages', 'Comment' => 'comments'][$kind->name];
        $ask = fn (array $query): array => previewAsk($reader, 'GET', route('search.index', ['communitySlug' => $this->c['community']->slug, 'query' => SEARCH_WORD, ...$query]))->assertOk()->json('props.search.results');
        expect(array_column($ask(['kind' => $tab, 'shown' => 500])[$tab]['items'], 'cuid'))->toBe($found);
        $all = $ask([]);
        expect(array_column($all[$tab]['items'], 'cuid'))->toBe(array_slice($found, 0, 3))->and($all[$tab]['total'])->toBe(count($found));
    }
})->with([
    'owner' => ['owner', [4, 24, 72]],
    'admin' => ['admin', [4, 24, 72]],
    'moderator' => ['moderator', [2, 20, 36]],
    'moderator of the group' => ['moderator of the group', [3, 22, 54]],
    'member' => ['member', [2, 20, 32]],
    'member of the group' => ['member of the group', [3, 22, 48]],
    'member of the group who answered the quiz' => ['member of the group who answered the quiz', [3, 22, 54]],
    'hidden member' => ['hidden member', [2, 20, 32]],
]);

test('a person who is not a member gets no answer, also when the community has public spaces, and a visitor signs in first (#123)', function () {
    foreach (KnowiiSearchKind::cases() as $kind) {
        $refused = searchAsk($this->c['outsider'], $kind, SEARCH_WORD)->assertForbidden();
        // The same words with and without a match, and before the question is read
        expect($refused->getContent())->toBe(searchAsk($this->c['outsider'], $kind, 'nothing')->getContent())->toBe(searchAsk($this->c['outsider'], $kind, '')->assertForbidden()->getContent());
        searchAsk(null, $kind, SEARCH_WORD)->assertUnauthorized();
    }
    // The page: the same answer for each question
    $page = fn (string $question): TestResponse => previewAsk($this->c['outsider'], 'GET', route('search.index', ['communitySlug' => $this->c['community']->slug, 'query' => $question]))->assertForbidden();
    expect(json_encode($page(SEARCH_WORD)->json('props')))->toBe(json_encode($page('nothing')->json('props')))->not->toContain(SEARCH_WORD);
});

test('the person of a personal community finds everything in it, and nobody else (#123)', function () {
    $c = communityWithMembers(KnowiiCommunityVisibility::Personal);
    DB::table('community_members')->where('community_id', $c['community']->id)->delete();
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $c['community']->id]))->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members]);
    searchReachFill($space, $c['owner']);
    searchReachIndex();

    foreach (KnowiiSearchKind::cases() as $kind) {
        expect(searchFindsAll($c['owner'], $kind, SEARCH_WORD, $c['community']))->toEqualCanonicalizing(searchReachItems($kind, $c['community'])->pluck('cuid')->all());
        searchAsk($c['member'], $kind, SEARCH_WORD, [], $c['community'])->assertForbidden();
        // And nothing of it is in the answers of another community
        expect(array_intersect(searchFindsAll($this->c['owner'], $kind, SEARCH_WORD), searchReachItems($kind, $c['community'])->pluck('cuid')->all()))->toBe([]);
    }
});

test('an answer says nothing of what is closed: no number, no title, no space (#123)', function () {
    foreach (['nobody', 'staff'] as $who) {
        foreach ($this->spaces[$who] as $space) {
            DB::table('posts')->where('space_id', $space->id)->update(['title' => 'Secretword']);
            DB::table('pages')->where('space_id', $space->id)->where('free_preview', false)->update(['title' => 'Secretword']);
        }
    }
    foreach ([KnowiiSearchKind::Post, KnowiiSearchKind::Page] as $kind) {
        foreach (searchReachItems($kind, $this->c['community']) as $item) {
            DB::transaction(static fn () => SearchIndex::put($item));
        }
        $closed = searchAsk($this->c['member'], $kind, 'secretword')->assertOk();
        // The answer for closed texts is the one for a word that nobody wrote
        expect($closed->getContent())->toBe(searchAsk($this->c['member'], $kind, 'neverwritten')->getContent())
            ->and($closed->json('data'))->toBe([])
            ->and($closed->json('metadata.pagination.totalCount'))->toBe(0)
            ->and(searchAsk($this->c['owner'], $kind, 'secretword')->json('data'))->not->toBe([]);
    }
});

test('the next question follows each change of an access (#123)', function () {
    $member = $this->c['member'];
    $check = function (int $posts, int $pages, int $comments) use ($member): void {
        foreach ([[KnowiiSearchKind::Post, $posts], [KnowiiSearchKind::Page, $pages], [KnowiiSearchKind::Comment, $comments]] as [$kind, $number]) {
            expect(searchFindsAll($member, $kind, SEARCH_WORD))->toEqualCanonicalizing(searchReachOf($member, $kind))->toHaveCount($number);
        }
    };
    $check(2, 20, 32);

    // An access starts, and ends
    $this->staff->members()->attach($member);
    $check(3, 22, 48);
    $this->staff->members()->detach($member);
    $check(2, 20, 32);

    // A space changes who reads it: closed, then open to the members. A space for every member has no free preview
    $this->spaces['members']['discussion']->update(['visibility' => KnowiiSpaceVisibility::Groups]);
    $check(1, 20, 30);
    $this->spaces['nobody']['discussion']->update(['visibility' => KnowiiSpaceVisibility::Members, 'show_locked' => false]);
    $check(2, 20, 32);

    // A lesson becomes a free preview, and stops: its comments stay closed
    $closed = Page::query()->where('space_id', $this->spaces['nobody']['course']->id)->where('kind', KnowiiPageKind::Page)->where('free_preview', false)->firstOrFail();
    DB::table('pages')->where('id', $closed->id)->update(['free_preview' => true]);
    $check(2, 21, 32);
    DB::table('pages')->where('id', $closed->id)->update(['free_preview' => false]);
    $check(2, 20, 32);

    // The member answers the quiz, and gets new questions
    $lesson = Page::query()->where('space_id', $this->spaces['members']['course']->id)->whereHas('quiz', fn ($quiz) => $quiz->where('pass_mark', '>', 0))->firstOrFail();
    lessonQuizAnswered($lesson, $member);
    $check(2, 20, 34);
    app(SavesQuizzes::class)->save($this->c['admin'], $lesson, ['pass_mark' => 80, 'questions' => [['kind' => 'single', 'prompt' => 'New?', 'choices' => [['label' => '1', 'correct' => false], ['label' => '2', 'correct' => true]]]]]);
    $check(2, 20, 32);

    // The role
    DB::table('community_members')->where('user_id', $member->id)->update(['role' => 'admin']);
    $check(4, 24, 72);
    DB::table('community_members')->where('user_id', $member->id)->delete();
    foreach (KnowiiSearchKind::cases() as $kind) {
        searchAsk($member, $kind, SEARCH_WORD)->assertForbidden();
    }
});

test('a member who hides from the member list leaves it, and what they wrote stays in the results with their name (#123)', function () {
    $hidden = $this->readers['hidden member'];
    $post = Post::factory()->inSpace($this->spaces['members']['discussion'])->create(['title' => 'Mine', 'body_html' => '<p>grapefruit</p>', 'author_id' => $hidden->id]);
    DB::transaction(static fn () => SearchIndex::put($post));

    expect(searchAsk($this->c['member'], KnowiiSearchKind::Post, 'grapefruit')->json('data.0.author.username'))->toBe($hidden->username)
        ->and(CommunityMemberQuery::for($this->c['community'], User::query()->findOrFail($this->c['member']->id), $hidden->username)->count())->toBe(0);
});
