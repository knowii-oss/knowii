<?php

use App\Contracts\Comments\CreatesComments;
use App\Contracts\Notifications\Notifies;
use App\Contracts\Notifications\PausesNotificationEmail;
use App\Contracts\Notifications\StopsCommunityEmail;
use App\Contracts\Notifications\StopsEmailGroups;
use App\Contracts\Notifications\UpdatesNotificationEmailSettings;
use App\Contracts\Posts\CreatesPosts;
use App\Contracts\Users\UpdatesTimeZones;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationKind;
use App\Models\Comment;
use App\Models\Community;
use App\Models\MailDelivery;
use App\Models\MailDeliveryItem;
use App\Models\Notification;
use App\Models\NotificationMailWait;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;
use App\Support\NotificationMailWaits;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

/*
 * What waits for a notification email (#1393, ADR 0084): since when a line is not seen, the row of an account that waits, and
 * the changes that make the planner compute its moment again.
 */

beforeEach(function () {
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-23T10:00:00Z'));
    $this->c = communityWithMembers();
    $this->ada = $this->c['member'];
    $this->space = Space::factory()->create(['community_id' => $this->c['community']->id]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function nmwPost(User $author, Space $space): Post
{
    return app(CreatesPosts::class)->create($author, $space, ['title' => 'A post for the tests', 'body' => 'Text']);
}

function nmwComment(User $author, Post $post, string $time): Comment
{
    Carbon::setTestNow(CarbonImmutable::parse($time));

    return app(CreatesComments::class)->create($author, $post, ['body' => 'An answer']);
}

function nmwLine(User $user): Notification
{
    return Notification::query()->where('user_id', $user->id)->sole();
}

test('a line says since when it is not seen: the first reply that the member did not see (#1393)', function () {
    $post = nmwPost($this->ada, $this->space);
    nmwComment($this->c['owner'], $post, '2026-11-23T10:01:00Z');
    expect(nmwLine($this->ada)->unseen_since?->toIso8601ZuluString())->toBe('2026-11-23T10:01:00Z');

    // Not seen: the older date stays
    nmwComment($this->c['admin'], $post, '2026-11-23T10:05:00Z');
    expect(nmwLine($this->ada)->unseen_since?->toIso8601ZuluString())->toBe('2026-11-23T10:01:00Z');

    // Seen: the next reply is the first one that is not seen
    Notification::query()->update(['seen_at' => now()]);
    nmwComment($this->c['owner'], $post, '2026-11-23T10:09:00Z');
    $line = nmwLine($this->ada);
    expect($line->unseen_since?->toIso8601ZuluString())->toBe('2026-11-23T10:09:00Z')
        ->and($line->seen_at)->toBeNull();
});

test('the jobs of two replies can run in any order: the older date stays (#1393)', function () {
    $post = nmwPost($this->ada, $this->space);
    nmwComment($this->c['owner'], $post, '2026-11-23T10:01:00Z');
    Notification::query()->update(['seen_at' => now()]);
    $older = Comment::factory()->create(['community_id' => $post->community_id, 'post_id' => $post->id, 'author_id' => $this->c['admin']->id, 'created_at' => '2026-11-23 10:04:00']);
    nmwComment($this->c['owner'], $post, '2026-11-23T10:05:00Z');

    app(Notifies::class)->deliver($older);

    expect(nmwLine($this->ada)->unseen_since?->toIso8601ZuluString())->toBe('2026-11-23T10:04:00Z');
});

test('an account has one row, and something new makes it due now; a moment that passed stays (#1393)', function () {
    NotificationMailWaits::add($this->ada->id);
    expect(NotificationMailWait::query()->sole()->due_at->equalTo(now()))->toBeTrue();
    NotificationMailWait::query()->update(['due_at' => now()->addHours(7)]);

    Carbon::setTestNow(now()->addMinute());
    NotificationMailWaits::add($this->ada->id);
    $due = now();
    expect(NotificationMailWait::query()->sole()->due_at->equalTo($due))->toBeTrue();

    Carbon::setTestNow(now()->addMinute());
    NotificationMailWaits::add($this->ada->id);
    expect(NotificationMailWait::query()->sole()->due_at->equalTo($due))->toBeTrue();
});

test('several accounts wait with one statement, in the order of the accounts; no account is no statement (#1393)', function () {
    $ben = User::factory()->create();
    $values = [];
    DB::listen(static function (QueryExecuted $query) use (&$values): void {
        $values[] = $query->bindings;
    });

    NotificationMailWaits::add();
    expect($values)->toBe([]);

    NotificationMailWaits::add($ben->id, $this->ada->id);
    expect($values)->toHaveCount(1)
        ->and([$values[0][1], $values[0][6]])->toBe([$this->ada->id, $ben->id])
        ->and(NotificationMailWait::query()->pluck('user_id')->all())->toEqualCanonicalizing([$this->ada->id, $ben->id]);
});

test('a change of a choice wakes the row of the account that waits, and of no other one (#1393)', function (Closure $change) {
    $other = User::factory()->create();
    $slot = now()->addDay();
    foreach ([$this->ada, $other] as $user) {
        NotificationMailWait::query()->create(['user_id' => $user->id, 'due_at' => $slot]);
    }

    $change($this->ada, $this->c['community']);

    expect(NotificationMailWait::query()->where('user_id', $this->ada->id)->sole()->due_at->equalTo(now()))->toBeTrue()
        ->and(NotificationMailWait::query()->where('user_id', $other->id)->sole()->due_at->equalTo($slot))->toBeTrue();

    // An account where nothing waits gets no row
    NotificationMailWait::query()->delete();
    $change($this->ada, $this->c['community']);
    expect(NotificationMailWait::query()->count())->toBe(0);
})->with([
    'the rhythm' => [fn (User $user) => app(UpdatesNotificationEmailSettings::class)->update($user, ['rhythm' => 'twice_a_day'])],
    'the quiet hours' => [fn (User $user) => app(UpdatesNotificationEmailSettings::class)->update($user, ['quiet_hours' => ['from' => '20:00', 'until' => '06:00']])],
    'a group' => [fn (User $user) => app(UpdatesNotificationEmailSettings::class)->update($user, ['groups' => ['direct_messages' => false]])],
    'a pause' => [fn (User $user) => app(PausesNotificationEmail::class)->pause($user, ['duration' => 'two_weeks'])],
    'the zone, on its own' => [fn (User $user) => app(UpdatesTimeZones::class)->update($user, ['time_zone' => 'Asia/Kolkata'])],
    'the zone, with the profile' => [fn (User $user) => app(UpdatesUserProfileInformation::class)->update($user, ['name' => $user->name, 'username' => $user->username, 'email' => $user->email, 'time_zone' => 'Asia/Kolkata'])],
]);

test('a stop, its undo, the stop of a community and the end of a pause wake the row too, and only when they change something (#1393)', function () {
    $slot = now()->addDay();
    NotificationMailWait::query()->create(['user_id' => $this->ada->id, 'due_at' => $slot]);
    $wakes = function (Closure $change) use ($slot): bool {
        NotificationMailWait::query()->update(['due_at' => $slot]);
        $change();

        return NotificationMailWait::query()->sole()->due_at->equalTo(now());
    };
    $group = [KnowiiNotificationEmailGroup::RepliesAndMentions];
    [$links, $communities, $pauses] = [app(StopsEmailGroups::class), app(StopsCommunityEmail::class), app(PausesNotificationEmail::class)];
    $community = Community::query()->findOrFail($this->c['community']->id);

    expect([
        $wakes(fn () => $links->stop($this->ada, $group)),
        $wakes(fn () => $links->stop($this->ada, $group)),
        $wakes(fn () => $links->undo($this->ada, $group)),
        $wakes(fn () => $links->undo($this->ada, $group)),
        $wakes(fn () => $communities->stop($this->ada, $community)),
        $wakes(fn () => $communities->stop($this->ada, $community)),
        $wakes(fn () => $communities->turnOn($this->ada, $community)),
        $wakes(fn () => $communities->turnOn($this->ada, $community)),
        $wakes(fn () => $pauses->end($this->ada)),
    ])->toBe([true, false, true, false, true, false, true, false, false]);
    $pauses->pause($this->ada, ['duration' => 'one_month']);
    expect($wakes(fn () => $pauses->end($this->ada)))->toBeTrue();
});

test('what a mail carried is a line or a conversation, exactly one, and goes with the row of the mail (#1393)', function () {
    $post = nmwPost($this->ada, $this->space);
    $comment = nmwComment($this->c['owner'], $post, '2026-11-23T10:01:00Z');
    $delivery = MailDelivery::query()->forceCreate(['kind' => 'replies_and_mentions', 'user_id' => $this->ada->id, 'status' => 'sent']);
    $item = ['mail_delivery_id' => $delivery->id, 'through_item_id' => $comment->id];
    expect(fn () => DB::transaction(fn () => MailDeliveryItem::query()->create($item)))->toThrow(QueryException::class, 'mail_delivery_items_one_subject');

    MailDeliveryItem::query()->create([...$item, 'notification_id' => nmwLine($this->ada)->id]);
    $delivery->delete();

    expect(MailDeliveryItem::query()->count())->toBe(0);
});

test('a reply and a mention make the member wait for an email, in the transaction of the line; the email goes 10 minutes later (#1393)', function () {
    config(['queue.default' => 'sync', 'mail.default' => 'array', 'mail.rate_limit_per_second' => 0]);
    Mail::purge('array');
    $sent = static function (): int {
        $transport = Mail::mailer('array')->getSymfonyTransport();

        return $transport instanceof ArrayTransport ? $transport->messages()->count() : 0;
    };
    $post = nmwPost($this->ada, $this->space);
    nmwComment($this->c['owner'], $post, '2026-11-23T10:01:00Z');
    expect(NotificationMailWait::query()->sole()->user_id)->toBe($this->ada->id);

    $this->artisan('notifications:mail')->assertSuccessful();
    expect($sent())->toBe(0);

    // A second reply joins the line, and the email holds both
    nmwComment($this->c['admin'], $post, '2026-11-23T10:05:00Z');
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-23T10:11:00Z'));
    $this->artisan('notifications:mail')->assertSuccessful();
    expect($sent())->toBe(1)
        ->and(MailDeliveryItem::query()->sole()->through_item_id)->toBe(Comment::query()->max('id'));

    // The member sees the line, then one more reply comes: only this one is in the email of the evening
    Notification::query()->update(['seen_at' => now()]);
    $last = nmwComment($this->c['owner'], $post, '2026-11-23T11:00:00Z');
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-23T17:00:00Z'));
    $this->artisan('notifications:mail')->assertSuccessful();
    expect($sent())->toBe(2)
        ->and(MailDeliveryItem::query()->max('through_item_id'))->toBe($last->id);
});

test('a line and its wait are written together, or none of them (#1393)', function (bool $joins) {
    $post = nmwPost($this->ada, $this->space);
    $reply = static fn (User $author): Comment => Comment::factory()->onPost($post)->create(['author_id' => $author->id]);
    if ($joins) {
        app(Notifies::class)->deliver($reply($this->c['owner']));
        Notification::query()->update(['seen_at' => now()]);
    }
    $last = $reply($this->c['owner']);
    DB::connection()->beforeExecuting(static function (string $query): void {
        throw_if(str_contains($query, 'insert into notification_mail_waits'), new RuntimeException('No'));
    });

    expect(fn () => app(Notifies::class)->deliver($last))->toThrow(RuntimeException::class);

    expect(Notification::query()->where('user_id', $this->ada->id)->whereNull('seen_at')->count())->toBe(0);
})->with(['a new line' => [false], 'a line that is joined' => [true]]);

test('the writing of a line costs one more statement (#1393)', function () {
    $post = nmwPost($this->ada, $this->space);
    $statements = [];
    DB::listen(static function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    nmwComment($this->c['owner'], $post, '2026-11-23T10:01:00Z');

    expect(array_filter($statements, static fn (string $sql): bool => str_contains($sql, 'notification_mail_waits')))->toHaveCount(1);
});

test('a line that joins a line that waits writes the row again when the planner deleted it (#1393)', function () {
    $post = nmwPost($this->ada, $this->space);
    nmwComment($this->c['owner'], $post, '2026-11-23T10:01:00Z');
    NotificationMailWait::query()->delete();

    nmwComment($this->c['admin'], $post, '2026-11-23T10:05:00Z');

    expect(NotificationMailWait::query()->sole()->due_at->toIso8601ZuluString())->toBe('2026-11-23T10:05:00Z');
});

test('a line of a kind without an email makes nobody wait (#1393)', function () {
    $post = nmwPost($this->ada, $this->space);
    nmwComment($this->c['owner'], $post, '2026-11-23T10:01:00Z');
    // The owner follows the thread now
    nmwComment($this->c['admin'], $post, '2026-11-23T10:02:00Z');

    expect(Notification::query()->where('user_id', $this->c['owner']->id)->sole()->kind)->toBe(KnowiiNotificationKind::ThreadComment)
        ->and(NotificationMailWait::query()->sole()->user_id)->toBe($this->ada->id);
});
