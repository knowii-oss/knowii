<?php

use App\ApiRoutes;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiStorageKind;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Events\Notifications\NotificationsChanged;
use App\Exceptions\StorageFullException;
use App\Jobs\Middleware\HoldModerationMail;
use App\Jobs\TellAboutStorage;
use App\Mail\AccountNotice;
use App\Mail\StorageNotice;
use App\Models\Community;
use App\Models\MailDelivery;
use App\Models\Notification;
use App\Models\StorageAlert;
use App\Models\Upload;
use App\Models\User;
use App\Support\ByteSizes;
use App\Support\MailKinds;
use App\Support\NotificationMailGate;
use App\Support\StorageAlerts;
use App\Support\StorageUse;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\StorageFiles;

/*
 * The managers of a community are told that its storage is nearly full and full, once, until there was room again (#1909,
 * ADR 0089). The queue is "sync" in the tests: the job runs when the file commits.
 */

const STORAGE_ALERT_GB = 1024 * 1024 * 1024;

beforeEach(function () {
    Storage::fake('public');
    Mail::fake();
    config()->set('communities.storage_bytes', 10 * STORAGE_ALERT_GB);
    config()->set('mail.rate_limit_per_second', 0);
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['name' => 'The Note Garden']);
    $this->owner = $this->c['owner'];
});

/**
 * One more file of so many percent of 10 GB, as an upload adds it
 */
function storageAlertAdd(float $percent, ?Community $community = null, ?User $by = null): Upload
{
    $community ??= test()->community;
    $bytes = (int) round($percent / 100 * 10 * STORAGE_ALERT_GB);
    $row = StorageUse::reserve($community, $by ?? test()->owner, KnowiiStorageKind::Images, $bytes, static fn (): Upload => Upload::create([
        'community_id' => $community->id, 'user_id' => test()->owner->id, 'disk' => 'public', 'path' => 'uploads/'.uniqid().'.webp', 'mime_type' => 'image/webp',
        'width' => 10, 'height' => 10, 'size_bytes' => 1, 'stored_bytes' => $bytes, 'alt' => 'A photo', 'sizes' => [],
    ]));
    assert($row instanceof Upload);

    return $row;
}

/**
 * The words of the lines about a storage in the list of the person, the newest one first
 *
 * @return list<string>
 */
function storageAlertLines(User $user): array
{
    $list = test()->actingAs($user)->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->json('data');

    return array_values(array_map(static fn (array $line): string => $line['message'], array_filter($list, static fn (array $line): bool => $line['kind'] === 'storage')));
}

/**
 * @return list<string> "<address>: <subject>"
 */
function storageAlertMails(): array
{
    return Mail::queued(StorageNotice::class)->map(static fn (StorageNotice $mail): string => $mail->reader->email.': '.$mail->alert->percent)->sort()->values()->all();
}

test('the owner and the admins are told at 80 %, and nobody else', function () {
    storageAlertAdd(79);
    expect(StorageAlert::query()->count())->toBe(0);

    storageAlertAdd(2);

    foreach (['owner', 'admin'] as $who) {
        expect(storageAlertLines($this->c[$who]))->toBe(['The Note Garden uses 8.1 of 10 GB of its storage']);
    }
    foreach (['moderator', 'member', 'outsider'] as $who) {
        expect(storageAlertLines($this->c[$who]))->toBe([]);
    }
    expect(storageAlertMails())->toEqualCanonicalizing([$this->owner->email.': 80', $this->c['admin']->email.': 80']);
});

test('a line has its reason, its community and the page that it opens, and names nobody', function () {
    storageAlertAdd(81);

    $line = $this->actingAs($this->owner)->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->json('data.0');

    expect($line)->toMatchArray(['kind' => 'storage', 'level' => 0, 'reason' => 'manages_community', 'actor' => null, 'actors' => [], 'space' => null, 'title' => null, 'excerpt' => ''])
        ->and($line['community']['cuid'])->toBe($this->community->cuid)
        ->and($line['target']['storage_alert_cuid'])->toBe(StorageAlert::query()->sole()->cuid);
});

test('each message comes once, also when more files follow', function () {
    storageAlertAdd(81);
    storageAlertAdd(5);
    storageAlertAdd(13.95);
    storageAlertAdd(0.01);

    expect(storageAlertLines($this->owner))->toBe(['The Note Garden has almost no room for new files'])
        ->and(StorageAlert::query()->orderBy('percent')->pluck('percent')->all())->toBe([80, 100])
        ->and(storageAlertMails())->toHaveCount(4);
});

test('"full" takes the place of a "nearly full" that the person did not read', function () {
    storageAlertAdd(81);
    $lineOf = static fn (User $user): Notification => Notification::query()->where('user_id', $user->id)->orderBy('id')->firstOrFail();
    $lineOf($this->c['admin'])->forceFill(['read_at' => now()])->save();
    $lineOf($this->owner)->forceFill(['seen_at' => now()])->save();
    $first = $lineOf($this->owner);
    Event::fake([NotificationsChanged::class]);

    storageAlertAdd(19);

    $line = Notification::query()->where('user_id', $this->owner->id)->sole();
    $alerts = StorageAlert::query()->orderBy('percent')->pluck('id')->all();
    expect($line->id)->not->toBe($first->id)
        ->and($line->storage_alert_id)->toBe($alerts[1])
        ->and(Notification::query()->where('user_id', $this->c['admin']->id)->orderBy('id')->pluck('storage_alert_id')->all())->toBe($alerts);
    // One event for each person, about the new line
    Event::assertDispatchedTimes(NotificationsChanged::class, 2);
    Event::assertDispatched(NotificationsChanged::class, static fn (NotificationsChanged $event): bool => $event->notificationCuid === $line->cuid);
});

test('a "nearly full" whose job runs after "full" tells nobody', function () {
    Queue::fake([TellAboutStorage::class]);
    storageAlertAdd(81);
    storageAlertAdd(19);
    $jobs = Queue::pushed(TellAboutStorage::class);
    expect($jobs)->toHaveCount(2);

    $jobs->reverse()->each(static fn (TellAboutStorage $job) => app()->call([$job, 'handle']));

    expect(storageAlertLines($this->owner))->toBe(['The Note Garden has almost no room for new files'])
        ->and(storageAlertMails())->toEqualCanonicalizing([$this->owner->email.': 100', $this->c['admin']->email.': 100']);
});

test('a full storage takes the line about itself only, and another storage still says that it is nearly full', function () {
    $other = fn (string $name): Community => Community::factory()->create(['owner_id' => $this->owner->id, 'name' => $name]);
    storageAlertAdd(81, $other('The Reading Room'));
    storageAlertAdd(81);
    storageAlertAdd(19);
    storageAlertAdd(81, $other('The Workshop'));

    expect(storageAlertLines($this->owner->refresh()))->toBe([
        'The Workshop uses 8.1 of 10 GB of its storage',
        'The Note Garden has almost no room for new files',
        'The Reading Room uses 8.1 of 10 GB of its storage',
    ]);
});

test('a jump from under 80 % to full tells about the full storage only', function () {
    storageAlertAdd(60);
    storageAlertAdd(40);

    expect(storageAlertLines($this->owner))->toBe(['The Note Garden has almost no room for new files'])
        ->and(storageAlertMails())->toEqualCanonicalizing([$this->owner->email.': 100', $this->c['admin']->email.': 100']);

    // From full to 85 % and back: the message of 80 % was not sent, and it does not come late
    Upload::query()->latest('id')->first()?->delete();
    storageAlertAdd(12);
    storageAlertAdd(13);
    expect(storageAlertMails())->toHaveCount(4);
});

test('the same message comes again only after the use was under 70 %', function (float $rest, int $mails) {
    $most = storageAlertAdd($rest);
    $gone = storageAlertAdd(81 - $rest);
    expect(storageAlertMails())->toHaveCount(2);

    $gone->delete();
    storageAlertAdd(81 - $rest);

    expect($most->exists)->toBeTrue()
        ->and(storageAlertMails())->toHaveCount($mails)
        ->and(storageAlertLines($this->owner))->toBe(['The Note Garden uses 8.1 of 10 GB of its storage']);
})->with(['under 70 %' => [69.9, 4], 'at 70 %' => [70, 2], 'above 70 %' => [75, 2]]);

test('a refused file tells the managers too, and the message stays although the file does not', function () {
    // The rows are older than the limit: no file was added since
    StorageFiles::image($this->owner, $this->community);
    DB::table('uploads')->update(['stored_bytes' => 10 * STORAGE_ALERT_GB]);

    expect(static fn () => storageAlertAdd(1))->toThrow(StorageFullException::class);

    expect(Upload::query()->count())->toBe(1)
        ->and(storageAlertLines($this->owner))->toBe(['The Note Garden has almost no room for new files']);
    expect(fn () => StorageUse::assertRoom($this->community, $this->owner, KnowiiStorageKind::Images))->toThrow(StorageFullException::class);
    expect(storageAlertMails())->toHaveCount(2);
});

test('a refused file in a storage that is not nearly full tells nobody', function () {
    expect(static fn () => storageAlertAdd(101))->toThrow(StorageFullException::class);

    expect(StorageAlert::query()->count())->toBe(0);
});

test('without a limit nobody is told, and a line of before goes', function () {
    storageAlertAdd(81);
    config()->set('communities.storage_bytes', null);

    expect(storageAlertLines($this->owner))->toBe([]);
    storageAlertAdd(500);
    expect(storageAlertMails())->toHaveCount(2);
});

test('the personal communities of an account count together, and the account is told once', function () {
    config()->set('communities.personal_storage_bytes', 10 * STORAGE_ALERT_GB);
    [$first, $second] = Community::factory()->count(2)->create(['owner_id' => $this->owner->id, 'visibility' => KnowiiCommunityVisibility::Personal])->all();

    storageAlertAdd(50, $first);
    storageAlertAdd(31, $second);
    storageAlertAdd(1, $first);

    expect(storageAlertLines($this->owner->refresh()))->toBe(['Your personal communities use 8.1 of 10 GB of their storage'])
        ->and(Notification::query()->sole()->community_id)->toBe($second->id)
        ->and(StorageAlert::query()->sole()->only(['community_id', 'user_id']))->toBe(['community_id' => null, 'user_id' => $this->owner->id])
        ->and(storageAlertMails())->toBe([$this->owner->email.': 80']);
});

test('a person who does not manage the community any more loses the line, and an email that waits does not go', function () {
    storageAlertAdd(81);
    $admin = $this->c['admin'];
    $mail = Mail::queued(StorageNotice::class, static fn (StorageNotice $mail): bool => $mail->reader->is($admin))->sole();
    expect($mail->refusal($admin))->toBeNull();

    DB::table('community_members')->where('community_id', $this->community->id)->where('user_id', $admin->id)->update(['role' => KnowiiCommunityMemberRole::Member->value]);
    CommunityMembersChanged::dispatch($this->community->cuid);

    expect($mail->refusal($admin->refresh()))->toBe(StorageNotice::NOT_FOR_THEM)
        ->and(Notification::query()->where('user_id', $admin->id)->count())->toBe(0)
        ->and(Notification::query()->where('user_id', $this->owner->id)->count())->toBe(1);
});

test('an admin who leaves loses the line', function () {
    storageAlertAdd(81);

    app(LeavesCommunities::class)->leave($this->c['admin'], $this->community);

    expect(Notification::query()->pluck('user_id')->all())->toBe([$this->owner->id]);
});

test('the lines go when there is room again and the next file comes', function () {
    storageAlertAdd(81)->delete();
    storageAlertAdd(1);

    expect(storageAlertLines($this->owner))->toBe([])->and(StorageAlert::query()->count())->toBe(0);
});

test('a second run of the job tells nobody twice, and a job without its message tells nobody', function () {
    storageAlertAdd(81);
    $alert = StorageAlert::query()->sole();

    (new TellAboutStorage($alert->id, $this->community->id))->handle();
    expect(Notification::query()->count())->toBe(2)->and(storageAlertMails())->toHaveCount(2);

    Notification::query()->delete();
    $alert->delete();
    (new TellAboutStorage($alert->id, $this->community->id))->handle();
    StorageAlerts::tell($alert, $this->community);
    expect(Notification::query()->count())->toBe(0)->and(storageAlertMails())->toHaveCount(2);
});

test('the job waits for the commit of the file', function () {
    Queue::fake();
    storageAlertAdd(81);

    Queue::assertPushedOn('notifications', TellAboutStorage::class, static fn (TellAboutStorage $job): bool => $job->afterCommit === true);
});

test('an address that gets no mail gets the line only', function () {
    $this->owner->forceFill(['email_verified_at' => null])->save();
    storageAlertAdd(81);

    expect(storageAlertMails())->toBe([$this->c['admin']->email.': 80'])
        ->and(Notification::query()->where('user_id', $this->owner->id)->count())->toBe(1);
});

test('the email says what happens, with one button and no stop link', function (int $percent, bool $isAccount, array $texts) {
    if ($isAccount) {
        $this->community->update(['visibility' => KnowiiCommunityVisibility::Personal]);
        config()->set('communities.personal_storage_bytes', 10 * STORAGE_ALERT_GB);
    }
    $alert = StorageAlert::query()->create([($isAccount ? 'user_id' : 'community_id') => $isAccount ? $this->owner->id : $this->community->id, 'percent' => $percent, 'used_bytes' => (int) (8.1 * STORAGE_ALERT_GB), 'limit_bytes' => 10 * STORAGE_ALERT_GB]);

    $mail = (new StorageNotice($this->owner, $alert, $this->community))->build();
    [$html, $plain] = [$mail->render(), view($mail->textView, $mail->viewData)->render()];

    expect($mail->subject)->toBe($texts[0])->and($plain)->toContain('See the files: '.route('communities.storage', ['communitySlug' => $this->community->slug]))
        ->and($html.$plain)->not->toContain('unsubscribe')->not->toContain('Stop emails');
    // The first sentence says it all without the subject
    expect($plain)->toContain($texts[0].'.')->and($html)->toContain($texts[0].'.');
    foreach (array_slice($texts, 1) as $text) {
        expect($html)->toContain($text)->and($plain)->toContain($text);
    }
})->with([
    'nearly full' => [80, false, ['The Note Garden uses 8.1 of 10 GB of its storage', 'Then nobody can add a file, and everything else goes on.', 'because you are the owner or an admin of The Note Garden.']],
    'full' => [100, false, ['The Note Garden has almost no room for new files', 'When a file finds no room, people still write, comment, learn and join as before.', 'Nothing is deleted. To make room, delete what you do not need.']],
    'nearly full, an account' => [80, true, ['Your personal communities use 8.1 of 10 GB of their storage', 'Then you cannot add a file, and everything else goes on.', 'because it is about your account.']],
    'full, an account' => [100, true, ['Your personal communities have almost no room for new files', 'When a file finds no room, you still write as before.']],
]);

test('the email is account mail with its row in the delivery log, which names its line', function () {
    storageAlertAdd(81);

    $row = MailDelivery::query()->where('user_id', $this->owner->id)->sole();
    expect($row->kind)->toBe(KnowiiMailKind::Storage)
        ->and($row->items()->sole()->notification_id)->toBe(Notification::query()->where('user_id', $this->owner->id)->sole()->id)
        ->and(MailKinds::of(StorageNotice::class))->toBe(KnowiiMailKind::Storage)
        ->and(is_subclass_of(StorageNotice::class, AccountNotice::class))->toBeTrue()
        ->and(KnowiiNotificationKind::Storage->emailGroup())->toBeNull();
});

test('a token reads the lines with the ability of the communities only', function (array $abilities, int $count) {
    storageAlertAdd(81);
    Sanctum::actingAs($this->owner, $abilities);

    expect($this->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->json('data'))->toHaveCount($count);
})->with(['with it' => [['notifications:read', 'communities:read'], 1], 'without it' => [['notifications:read'], 0]]);

test('the sizes of the tests are the ones of the application', fn () => expect(STORAGE_ALERT_GB)->toBe(ByteSizes::GB));

test('an email that waits does not go to an address that gets no mail any more', function () {
    storageAlertAdd(81);
    $mail = Mail::queued(StorageNotice::class, fn (StorageNotice $mail): bool => $mail->reader->is($this->owner))->sole();

    $this->owner->forceFill(['email_verified_at' => null])->save();

    expect($mail->refusal($this->owner->refresh()))->toBe(NotificationMailGate::ADDRESS_NOT_VERIFIED);
});

test('while the mail budget holds mail, the email does not go: its row is held, and the line stays', function () {
    $this->freezeTime();
    storageAlertAdd(81);
    $mail = Mail::queued(StorageNotice::class, fn (StorageNotice $mail): bool => $mail->reader->is($this->owner))->sole();
    DB::table('mail_usage_months')->insert(['cuid' => 'mailbudgetrowfortestsaac', 'month' => now()->startOfMonth()->toDateString(), 'sent_count' => 0, 'held_until' => now()->addMonth()->startOfMonth(), 'created_at' => now(), 'updated_at' => now()]);

    $isSent = false;
    (new HoldModerationMail)->handle(new SendQueuedMailable($mail), static function () use (&$isSent): void {
        $isSent = true;
    });

    expect($isSent)->toBeFalse()
        ->and(MailDelivery::query()->where('user_id', $this->owner->id)->sole()->status)->toBe(KnowiiMailDeliveryStatus::Held)
        ->and(Notification::query()->where('user_id', $this->owner->id)->count())->toBe(1);
});

test('the open screens hear of a new line, and of a line that goes', function () {
    Event::fake([NotificationsChanged::class]);
    $heard = fn (?string $line): int => Event::dispatched(NotificationsChanged::class, fn (NotificationsChanged $event): bool => $event->userCuid === $this->owner->cuid && $event->notificationCuid === $line)->count();

    $file = storageAlertAdd(81);
    expect($heard(Notification::query()->where('user_id', $this->owner->id)->sole()->cuid))->toBe(1)->and($heard(null))->toBe(0);

    $file->delete();
    storageAlertAdd(1);
    expect($heard(null))->toBe(1);
});

test('the job takes the community, then the account, then the message', function () {
    storageAlertAdd(81);
    $alert = StorageAlert::query()->sole();
    Notification::query()->delete();
    $locks = [];
    DB::beforeExecuting(static function (string $query) use (&$locks): void {
        if (preg_match('/from "(\w+)".* (for (?:no key update|key share|update|share))$/', $query, $found) === 1) {
            $locks[] = $found[1].' '.$found[2];
        }
    });

    StorageAlerts::tell($alert, $this->community);

    expect(array_slice($locks, 0, 3))->toBe(['communities for key share', 'users for no key update', 'storage_alerts for key share']);
});
