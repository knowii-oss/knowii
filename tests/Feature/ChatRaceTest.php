<?php

use App\Contracts\Chat\CreatesChatMessages;
use App\Contracts\Chat\DeletesChatMessages;
use App\Contracts\Chat\UpdatesChatMessages;
use App\Contracts\Conversations\SendsDirectMessages;
use App\Contracts\Conversations\StartsConversations;
use App\Contracts\Notifications\FollowsThreads;
use App\Contracts\Reactions\TogglesReactions;
use App\Contracts\Users\DeletesMemberContent;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiFollowReason;
use App\Enums\KnowiiSpaceType;
use App\Exceptions\BusinessException;
use App\Models\ChatMessage;
use App\Models\Community;
use App\Models\Conversation;
use App\Models\Mention;
use App\Models\NotificationFollow;
use App\Models\Reaction;
use App\Models\Space;
use App\Models\User;
use App\Support\ChatWrites;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * A write in a chat at the same moment as another write or a delete (App\Support\ChatWrites), on two real connections to the database
 */

/**
 * A chat space with a first message of its owner, outside of the transaction of the test. The act of a person reads each model again:
 * a model stays on its connection
 *
 * @param  Closure(Community, User, ChatMessage, Closure(string, ?string=): string): void  $test
 */
function chatRace(Closure $test): void
{
    // The jobs of the notifications hold rows of their own
    Queue::fake();
    withoutTestTransaction(function () use ($test): void {
        ['community' => $community, 'owner' => $owner, 'member' => $member] = communityWithMembers();
        $space = Space::factory()->create(['community_id' => $community->id, 'type' => KnowiiSpaceType::Chat]);
        $first = app(CreatesChatMessages::class)->create($owner, $space, ['body' => 'The first message']);
        $direct = app(StartsConversations::class)->start($member, $community, ['participant_cuids' => [$owner->cuid], 'body' => 'Hello']);

        $test($community, $member, $first, static function (string $act, ?string $cuid = null) use ($community, $owner, $member, $space, $first, $direct): string {
            $who = User::query()->findOrFail($member->id);
            $message = ChatMessage::query()->where('cuid', $cuid ?? $first->cuid)->firstOrFail();
            $in = Space::query()->findOrFail($space->id);
            $write = match ($act) {
                'message' => fn () => app(CreatesChatMessages::class)->create($who, $in, ['body' => 'A message']),
                'reply' => fn () => app(CreatesChatMessages::class)->create($who, $in, ['body' => 'A reply', 'parent_cuid' => $first->cuid]),
                'edit' => fn () => app(UpdatesChatMessages::class)->update($who, $message, ['body' => 'Other words']),
                'reaction' => fn () => app(TogglesReactions::class)->toggle($who, $message, ['emoji' => '👍']),
                'delete' => fn () => app(DeletesChatMessages::class)->delete($who, $message),
                'direct message' => fn () => app(SendsDirectMessages::class)->send($who, Conversation::query()->findOrFail($direct->id), ['body' => 'Again']),
                'start' => fn () => app(StartsConversations::class)->start($who, Community::query()->findOrFail($community->id), ['participant_cuids' => [$owner->cuid], 'body' => 'Again']),
            };
            try {
                $write();
            } catch (BusinessException $e) {
                return $e->getMessage();
            } catch (AuthenticationException) {
                return 'signed out';
            }

            return 'done';
        });
    });
}

const CHAT_RACE_FIRST = '/from "chat_messages" .* for no key update$/';

/**
 * @return array{0: int, 1: int, 2: bool} the count that the first message has, the replies that are there, and whether it has the time of the last one
 */
function chatRaceCounts(ChatMessage $first): array
{
    $now = ChatMessage::query()->findOrFail($first->id);
    $replies = ChatMessage::query()->where('parent_id', $first->id)->whereNull('deleted_at')->orderByDesc('created_at')->get();

    return [$now->reply_count, $replies->count(), $now->last_reply_at?->equalTo($replies->first()?->created_at) ?? $replies->isEmpty()];
}

test('two changes of a thread at the same moment leave the right count of replies', function (string $one, string $other, int $count) {
    chatRace(function (Community $community, User $member, ChatMessage $first, Closure $act) use ($one, $other, $count): void {
        $act('reply');
        $act('reply');
        [$a, $b] = ChatMessage::query()->where('parent_id', $first->id)->orderBy('id')->pluck('cuid')->all();
        $run = static fn (string $change, string $cuid): mixed => $change === 'content'
            ? app(DeletesMemberContent::class)->delete(User::query()->findOrFail($member->id))
            : $act($change, $cuid);

        changesAtTheSameMoment(fn () => $run($one, $a), fn () => $run($other, $b), CHAT_RACE_FIRST);

        expect(chatRaceCounts($first))->toBe([$count, $count, true]);
    });
})->with([
    'two replies' => ['reply', 'reply', 4],
    'a reply, then a delete' => ['reply', 'delete', 2],
    'a delete, then a reply' => ['delete', 'reply', 2],
    'two deletes' => ['delete', 'delete', 0],
    'the content of a person, after a reply of theirs' => ['reply', 'content', 0],
]);

test('a write beside the end of its chat says so, and stores nothing', function (string $act, string $end, string $answer) {
    chatRace(function (Community $community, User $member, ChatMessage $first, Closure $do) use ($act, $end, $answer): void {
        $own = $act === 'edit' ? tap(ChatMessage::query()->where('author_id', $member->id)->whereNotNull('conversation_id')->firstOrFail(), static fn (ChatMessage $one) => $one->update(['conversation_id' => null, 'space_id' => $first->space_id]))->cuid : null;
        $before = ChatMessage::query()->max('id');
        $said = changesAtTheSameMoment(
            fn () => DB::table($end)->where('id', ['communities' => $community->id, 'spaces' => $first->space_id, 'users' => $member->id][$end])->delete(),
            fn (): string => $do($act, $own),
            '/from "'.$end.'" .* for key share$/',
        );

        expect($said)->toBe($answer)->and(ChatMessage::query()->where('id', '>', $before)->count())->toBe(0)->and(Reaction::query()->count())->toBe(0);
    });
})->with([
    ...collect(['message', 'reply', 'edit', 'reaction', 'direct message', 'start'])->mapWithKeys(static fn (string $act): array => ["{$act}, community" => [$act, 'communities', ChatWrites::GONE_MESSAGE], "{$act}, account" => [$act, 'users', 'signed out']])->all(),
    ...collect(['message', 'reply', 'edit', 'reaction'])->mapWithKeys(static fn (string $act): array => ["{$act}, space" => [$act, 'spaces', ChatWrites::GONE_MESSAGE]])->all(),
]);

test('the delete of a message beside the end of its space says so', function () {
    chatRace(function (Community $community, User $member, ChatMessage $first, Closure $do): void {
        $first->update(['author_id' => $member->id]);
        $said = changesAtTheSameMoment(
            fn () => DB::table('spaces')->where('id', $first->space_id)->delete(),
            fn (): string => $do('delete'),
            '/from "chat_messages" .* for update$/',
        );

        expect($said)->toBe(ChatWrites::GONE_MESSAGE)->and(ChatMessage::query()->find($first->id))->toBeNull();
    });
});

test('a write to a chat that went before its rights are read says so', function (string $act) {
    ['community' => $community, 'owner' => $owner, 'member' => $member] = communityWithMembers();
    $space = Space::factory()->create(['community_id' => $community->id, 'type' => KnowiiSpaceType::Chat]);
    $message = app(CreatesChatMessages::class)->create($member, $space, ['body' => 'Mine']);
    $direct = app(StartsConversations::class)->start($member, $community, ['participant_cuids' => [$owner->cuid], 'body' => 'Hello']);
    [$space, $message, $direct] = [$space->fresh(), $message->fresh(), $direct->fresh()];
    DB::table('communities')->where('id', $community->id)->delete();

    expect(fn () => match ($act) {
        'message' => app(CreatesChatMessages::class)->create($member, $space, ['body' => 'A message']),
        'edit' => app(UpdatesChatMessages::class)->update($member, $message, ['body' => 'Other words']),
        'reaction' => app(TogglesReactions::class)->toggle($member, $message, ['emoji' => '👍']),
        'delete' => app(DeletesChatMessages::class)->delete($member, $message),
        'direct message' => app(SendsDirectMessages::class)->send($member, $direct, ['body' => 'Again']),
    })->toThrow(BusinessException::class, ChatWrites::GONE_MESSAGE);
})->with(['message', 'edit', 'reaction', 'delete', 'direct message']);

test('a reply, an edit and a reaction beside the delete of the message say so, and its marker stays empty', function (string $act, bool $isRow) {
    chatRace(function (Community $community, User $member, ChatMessage $first, Closure $do) use ($act, $isRow): void {
        $first->update(['author_id' => $member->id]);
        $said = changesAtTheSameMoment(
            fn () => $isRow ? ChatMessage::query()->whereKey($first->id)->delete() : $do('delete'),
            fn (): string => $do($act),
            CHAT_RACE_FIRST,
        );

        expect($said)->toBe(ChatWrites::DELETED_MESSAGE)
            ->and(ChatMessage::query()->where('parent_id', $first->id)->count())->toBe(0)
            ->and(ChatMessage::query()->find($first->id)?->body)->toBe($isRow ? null : '')
            ->and(Reaction::query()->count())->toBe(0);
    });
})->with(['reply', 'edit', 'reaction'])->with(['a marker' => false, 'gone' => true]);

test('the end of a community waits for a write that came first', function (string $act) {
    chatRace(function (Community $community, User $member, ChatMessage $first, Closure $do) use ($act): void {
        $said = null;
        changesAtTheSameMoment(function () use ($do, $act, &$said): void {
            $said = $do($act);
        }, fn () => DB::table('communities')->where('id', $community->id)->delete(), '/^delete from "communities"/');

        expect($said)->toBe('done')->and(Community::query()->find($community->id))->toBeNull()->and(ChatMessage::query()->count())->toBe(0);
    });
})->with(['message', 'reply', 'reaction', 'direct message', 'start']);

test('a message that names an account that goes at this moment tells the others', function () {
    chatRace(function (Community $community, User $member, ChatMessage $first): void {
        $gone = User::factory()->withUserProfile()->create();
        $community->users()->attach($gone->id, ['role' => KnowiiCommunityMemberRole::Member]);
        $body = "Hello @{$gone->username}";
        $space = $first->space_id;
        changesAtTheSameMoment(
            fn () => DB::table('users')->where('id', $gone->id)->delete(),
            fn () => app(CreatesChatMessages::class)->create(User::query()->findOrFail($member->id), Space::query()->findOrFail($space), ['body' => $body]),
            // After the names of the text were read, and before their accounts are held
            '/^delete from "mentions"/',
        );

        expect(ChatMessage::query()->where('body', $body)->count())->toBe(1)->and(Mention::query()->count())->toBe(0);
    });
});

test('a write in a chat starts again after a deadlock', function (string $act, string $statement) {
    chatRace(function (Community $community, User $member, ChatMessage $first, Closure $do) use ($act, $statement): void {
        $ended = deadlockOnce($statement);
        $before = ChatMessage::query()->count() + Reaction::query()->count();

        expect($do($act))->toBe('done')->and($ended)->toHaveCount(1)
            ->and(ChatMessage::query()->count() + Reaction::query()->count())->toBe($before + 1);
    });
})->with([
    'message' => ['message', 'insert into "chat_messages"'],
    'reaction' => ['reaction', 'insert into "reactions"'],
    'direct message' => ['direct message', 'insert into "chat_messages"'],
    'start' => ['start', 'insert into "chat_messages"'],
]);

test('a reply beside the end of the account that wrote the first message is stored, and this account follows nothing', function () {
    chatRace(function (Community $community, User $member, ChatMessage $first, Closure $do): void {
        $gone = User::factory()->withUserProfile()->create();
        $community->users()->attach($gone->id, ['role' => KnowiiCommunityMemberRole::Member]);
        $first->update(['author_id' => $gone->id]);
        $said = changesAtTheSameMoment(
            fn () => DB::table('users')->where('id', $gone->id)->delete(),
            fn (): string => $do('reply'),
            // Both accounts, before anything else: the delete of an account then never waits for a row that this write holds
            '/from "users" where "users"\."id" in \(\d+, \d+\) .* for key share$/',
        );

        expect($said)->toBe('done')->and(chatRaceCounts($first))->toBe([1, 1, true])
            ->and(NotificationFollow::query()->where('chat_message_id', $first->id)->pluck('user_id')->all())->toBe([$member->id]);
    });
});

test('a reply of a person who follows the thread at the same moment is stored', function () {
    chatRace(function (Community $community, User $member, ChatMessage $first, Closure $do): void {
        $first->update(['author_id' => $member->id]);
        $said = changesAtTheSameMoment(
            fn () => app(FollowsThreads::class)->follow(User::query()->findOrFail($member->id), ChatMessage::query()->findOrFail($first->id)),
            fn (): string => $do('reply'),
            '/^insert into "notification_follows"/',
        );

        expect($said)->toBe('done')->and(chatRaceCounts($first))->toBe([1, 1, true])
            ->and(NotificationFollow::query()->where('user_id', $member->id)->sole()->reason)->toBe(KnowiiFollowReason::Manual);
    });
});

test('an account that a message names is held before its mention is stored', function () {
    chatRace(function (Community $community, User $member, ChatMessage $first): void {
        $gone = User::factory()->withUserProfile()->create();
        $community->users()->attach($gone->id, ['role' => KnowiiCommunityMemberRole::Member]);
        $body = "Hello @{$gone->username}";
        $space = $first->space_id;
        changesAtTheSameMoment(
            fn () => DB::table('users')->where('id', $gone->id)->delete(),
            fn () => app(CreatesChatMessages::class)->create(User::query()->findOrFail($member->id), Space::query()->findOrFail($space), ['body' => $body]),
            '/from "users" where "users"\."id" in \('.$gone->id.'\) .* for key share$/',
        );

        expect(ChatMessage::query()->where('body', $body)->count())->toBe(1)->and(Mention::query()->count())->toBe(0);
    });
});

test('a direct message beside the end of its conversation says so, and stores nothing', function (string $act) {
    chatRace(function (Community $community, User $member, ChatMessage $first, Closure $do) use ($act): void {
        $before = ChatMessage::query()->max('id');
        $said = changesAtTheSameMoment(
            fn () => DB::table('conversations')->where('community_id', $community->id)->delete(),
            fn (): string => $do($act),
            '/from "conversations" .* for no key update$/',
        );

        expect($said)->toBe(ChatWrites::GONE_MESSAGE)->and(ChatMessage::query()->where('id', '>', $before)->count())->toBe(0);
    });
})->with(['direct message', 'start']);

test('an edit that gives the message the words that the page had before stores them', function () {
    ['community' => $community, 'member' => $member] = communityWithMembers();
    $space = Space::factory()->create(['community_id' => $community->id, 'type' => KnowiiSpaceType::Chat]);
    $message = app(CreatesChatMessages::class)->create($member, $space, ['body' => 'First words']);
    // Another tab changes it after this request read it
    app(UpdatesChatMessages::class)->update($member, $message->fresh(), ['body' => 'Other words']);

    app(UpdatesChatMessages::class)->update($member, $message, ['body' => 'First words']);

    expect($message->fresh()->only(['body', 'body_html']))->toBe(['body' => 'First words', 'body_html' => $message->body_html]);
});
