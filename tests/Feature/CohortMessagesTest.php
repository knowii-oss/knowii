<?php

use App\Contracts\Notifications\PrunesNotifications;
use App\Contracts\Users\ExportsUsers;
use App\Enums\KnowiiCohortEnd;
use App\Events\Notifications\NotificationsChanged;
use App\Jobs\TellAboutCohort;
use App\Models\Cohort;
use App\Models\CohortMember;
use App\Models\MailDelivery;
use App\Models\Notification;
use App\Models\NotificationEmailChoice;
use App\Models\NotificationEmailCommunityStop;
use App\Models\NotificationEmailSetting;
use App\Models\Program;
use App\Models\User;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Mime\Email;

/*
 * The messages of a cohort (#2064, ADR 0108, design 13.1): nobody is told of a cohort that is not open, then each named person one time. The
 * people of a cohort read the name of a host who comes later, whatever they chose. A person who was taken out is told too.
 */

beforeEach(function () {
    $this->travelTo('2027-02-10 10:00:00');
    config()->set(['queue.default' => 'sync', 'mail.default' => 'array', 'mail.queue' => 'mail', 'mail.rate_limit_per_second' => 0, 'app.timezone' => 'UTC']);
    Mail::purge('array');
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    foreach (['host' => 'Ben', 'kept' => 'Kai', 'in' => 'Ina', 'dana' => 'Dana'] as $key => $name) {
        $this->c[$key] = User::factory()->withUserProfile()->create(['name' => $name]);
        $this->community->users()->attach($this->c[$key], ['role' => 'member']);
    }
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id, 'title' => 'Note basics']);
    $this->of = fn () => Cohort::factory()->of($this->program)->hostedBy($this->c['host']);
    $this->days = ['title' => 'January 2027', 'starts_on' => '2027-02-15', 'ends_on' => '2027-03-26'];
});

function newsCall(string $who, string $method, string $path, array $body = []): TestResponse
{
    $t = test();
    app('auth')->forgetGuards();

    return $t->actingAs(User::query()->findOrFail($t->c[$who]->id))->json($method, "/api/v1/communities/{$t->community->cuid}/programs/{$t->program->cuid}/cohorts/{$t->cohort->cuid}{$path}", $body);
}

/**
 * What a person reads in their notifications about cohorts, without the characters that hold the direction of a name
 *
 * @return list<string>
 */
function newsOf(string $who): array
{
    app('auth')->forgetGuards();
    $lines = test()->actingAs(User::query()->findOrFail(test()->c[$who]->id))->getJson('/api/v1/notifications')->assertOk()->json('data');

    return array_map(static fn (array $line): string => $line['kind'].': '.preg_replace('/[\x{2068}\x{2069}]/u', '', (string) $line['message']), $lines);
}

/**
 * The emails that went to a person
 *
 * @return list<Email>
 */
function newsMails(string $who): array
{
    $transport = Mail::mailer('array')->getSymfonyTransport();
    assert($transport instanceof ArrayTransport);

    return array_values($transport->messages()->map(static fn ($message) => $message->getOriginalMessage())->whereInstanceOf(Email::class)
        ->filter(static fn (Email $mail): bool => $mail->getTo()[0]->getAddress() === test()->c[$who]->email)->all());
}

/**
 * Everything that waits in the queues, at this moment
 */
function newsWork(string $moment): void
{
    test()->travelTo($moment);
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--memory' => 0, '--queue' => 'notifications,mail,default', '--sleep' => 0, '--tries' => 3]);
}

function keepPlace(string ...$who): TestResponse
{
    return newsCall('host', 'POST', '/places', ['people' => array_map(static fn (string $one): string => test()->c[$one]->cuid, $who)])->assertSuccessful();
}

function enterCohort(string $who): void
{
    newsCall($who, 'POST', '/entry', ['notice_key' => newsCall($who, 'GET', '')->json('data.notice.key')])->assertOk();
}

function nameHosts(string ...$who): void
{
    newsCall('owner', 'PUT', '/hosts', ['hosts' => array_map(static fn (string $one): string => test()->c[$one]->cuid, $who)])->assertOk();
}

// ---------------------------------------------------------------------------------------------------------------------
// A kept place
// ---------------------------------------------------------------------------------------------------------------------

test('nobody is told before the cohort opens, then each named person one time, in the application and by email', function () {
    $this->cohort = ($this->of)()->create($this->days);
    keepPlace('kept', 'member', 'moderator');
    newsCall('kept', 'GET', '')->assertNotFound();
    // Nor does a place that is taken back before, nor the settings
    newsCall('host', 'DELETE', '/places/'.$this->c['moderator']->cuid)->assertSuccessful();
    $this->actingAs($this->c['kept'])->getJson('/api/v1/notifications/email-settings')->assertOk()->assertJsonMissingPath('data.groups.cohorts');
    expect(Notification::query()->count())->toBe(0);

    Queue::fake([TellAboutCohort::class]);
    newsCall('host', 'POST', '/open')->assertOk();
    newsCall('host', 'POST', '/open')->assertOk();
    newsCall('host', 'POST', '/close')->assertOk();
    newsCall('host', 'POST', '/open')->assertOk();
    $jobs = Queue::pushed(TellAboutCohort::class);
    expect($jobs->where('isNews', true))->toHaveCount(1);
    foreach ([...$jobs, ...$jobs] as $job) {
        $job->handle();
    }

    foreach (['kept', 'member'] as $who) {
        expect(newsOf($who))->toBe(['cohort_place: Ben keeps a place for you in January 2027'])->and(newsMails($who))->toHaveCount(1);
    }
    expect(Notification::query()->count())->toBe(2)->and(newsOf('moderator'))->toBe([]);
    $line = $this->actingAs($this->c['kept'])->getJson('/api/v1/notifications')->json('data.0');
    expect($line['level'])->toBe(1)->and($line['reason'])->toBe('has_place')->and($line['actor']['name'])->toBe('Ben')
        ->and($line['target']['program_slug'])->toBe($this->program->slug)->and($line['target']['cohort_slug'])->toBe($this->cohort->slug);
});

test('a name that is added to an open cohort is told at once, and one that is added to a closed cohort when it opens again', function () {
    $this->cohort = ($this->of)()->open()->create($this->days);
    keepPlace('kept');
    expect(newsMails('kept'))->toHaveCount(1);
    newsCall('host', 'POST', '/close')->assertOk();
    keepPlace('member');
    expect(newsOf('member'))->toBe([]);
    newsCall('host', 'POST', '/open')->assertOk();
    expect(newsOf('member'))->toHaveCount(1)->and(newsMails('member'))->toHaveCount(1)->and(newsMails('kept'))->toHaveCount(1);
});

test('a person who answered and gets the place again reads the same line, and one email in 14 days', function (Closure $end) {
    $this->cohort = ($this->of)()->open()->create($this->days);
    $line = 'cohort_place: Ben keeps a place for you in January 2027';
    $ofPlace = fn () => Notification::query()->where('user_id', $this->c['kept']->id)->where('kind', 'cohort_place')->sole();
    $again = function () use ($end): void {
        $end();
        expect(newsOf('kept'))->not->toContain('cohort_place: Ben keeps a place for you in January 2027');
        nameHosts('host');
        newsCall('kept', 'DELETE', '/entry');
        keepPlace('kept');
    };
    keepPlace('kept');
    $first = $ofPlace()->cuid;
    foreach (range(1, 3) as $ignored) {
        $again();
        // The bell does not count it again: the person answered
        expect(newsOf('kept'))->toContain($line)->and($ofPlace()->cuid)->toBe($first)->and($ofPlace()->seen_at)->not->toBeNull()->and(newsMails('kept'))->toHaveCount(1);
    }
    $this->travel(14)->days();
    $again();
    expect($ofPlace()->cuid)->toBe($first)->and(newsMails('kept'))->toHaveCount(1);

    $this->travel(1)->minutes();
    $again();
    expect(newsOf('kept'))->toContain($line)->and($ofPlace()->cuid)->not->toBe($first)->and($ofPlace()->seen_at)->toBeNull()->and(newsMails('kept'))->toHaveCount(2);
})->with([
    'no, thank you' => fn () => newsCall('kept', 'POST', '/place/decline')->assertSuccessful(),
    'the entry' => fn () => enterCohort('kept'),
    'the entry, then a host takes them out' => function (): void {
        enterCohort('kept');
        newsCall('host', 'DELETE', '/people/'.test()->c['kept']->cuid)->assertSuccessful();
    },
    'a host now' => fn () => nameHosts('host', 'kept'),
]);

test('the 14 days are the ones of the email too, when it came later than its line', function () {
    config()->set('queue.default', 'database');
    foreach (['kept', 'in'] as $who) {
        NotificationEmailSetting::factory()->create(['user_id' => $this->c[$who]->id, 'paused_until' => '2027-02-20 10:00:00']);
    }
    $this->cohort = ($this->of)()->havingIn($this->c['in'])->open()->create($this->days);
    $all = function (string $moment): array {
        newsCall('host', 'DELETE', '/places/'.$this->c['kept']->cuid)->assertSuccessful();
        keepPlace('kept');
        nameHosts('host');
        nameHosts('host', 'dana');
        newsWork($moment);

        return [count(newsMails('kept')), count(newsMails('in')), Notification::query()->count()];
    };
    expect($all('2027-02-10 10:01:00'))->toBe([0, 0, 2]);
    newsWork('2027-02-20 10:00:00');
    expect([count(newsMails('kept')), count(newsMails('in'))])->toBe([1, 1]);
    $this->travelTo('2027-02-26 10:00:00');
    expect($all('2027-02-26 10:01:00'))->toBe([1, 1, 2]);
    $this->travelTo('2027-03-06 10:00:01');
    expect($all('2027-03-06 10:02:00'))->toBe([2, 2, 2]);
});

test('a new place tells its person, and nobody else who has one', function () {
    $this->cohort = ($this->of)()->keepingPlacesFor($this->c['kept'], $this->c['moderator'])->open()->create($this->days);
    Queue::fake([TellAboutCohort::class]);
    keepPlace('member');
    expect(Queue::pushed(TellAboutCohort::class))->toHaveCount(1)->and(Notification::query()->pluck('user_id')->all())->toBe([$this->c['member']->id])
        // The job runs after the commit: a change that is undone tells nobody
        ->and(Queue::pushed(TellAboutCohort::class)->sole()->afterCommit)->toBeTrue();
});

test('an email that waited does not go after the last day, and the line says what was', function () {
    config()->set('queue.default', 'database');
    NotificationEmailSetting::factory()->quiet('09:00', '11:30')->create(['user_id' => $this->c['kept']->id]);
    $this->cohort = ($this->of)()->open()->create($this->days);
    keepPlace('kept');
    newsWork('2027-02-10 10:01:00');
    DB::table('cohorts')->update(['starts_on' => '2027-01-01', 'ends_on' => '2027-02-09']);
    newsWork('2027-02-10 11:30:00');
    expect(newsMails('kept'))->toBe([])->and(MailDelivery::query()->count())->toBe(1)->and(newsOf('kept'))->toBe(['cohort_place: Ben kept a place for you in January 2027']);
});

test('the open pages of a person hear that their place is gone', function () {
    $this->cohort = ($this->of)()->open()->create($this->days);
    keepPlace('kept');
    Event::fake([NotificationsChanged::class]);
    newsCall('host', 'DELETE', '/places/'.$this->c['kept']->cuid)->assertSuccessful();
    Event::assertDispatchedTimes(NotificationsChanged::class, 1);
    expect(newsOf('kept'))->toBe([]);
});

test('no email is planned for an address that nobody confirmed, or for a person who stopped these emails', function () {
    $this->c['kept']->forceFill(['email_verified_at' => null])->save();
    NotificationEmailChoice::query()->create(['user_id' => $this->c['member']->id, 'group' => 'cohorts', 'state' => NotificationEmailChoice::STATE_OFF]);
    $this->cohort = ($this->of)()->open()->create($this->days);
    keepPlace('kept', 'member');
    expect(Notification::query()->count())->toBe(2)->and(MailDelivery::query()->count())->toBe(0);
});

test('a person who left is not told of a host who comes then, also not after a new yes', function () {
    $this->cohort = ($this->of)()->havingIn($this->c['in'])->byTheDoor()->open()->create($this->days);
    newsCall('in', 'DELETE', '/entry')->assertSuccessful();
    nameHosts('host', 'dana');
    enterCohort('in');
    expect(newsOf('in'))->toBe([])->and(newsMails('in'))->toBe([]);
});

test('the same place, kept and taken back again and again, is one message, and news again after the days of the bell', function () {
    $this->cohort = ($this->of)()->open()->create($this->days);
    $takeBack = fn () => newsCall('host', 'DELETE', '/places/'.$this->c['kept']->cuid)->assertSuccessful();
    $unseen = fn (): int => $this->actingAs($this->c['kept'])->getJson('/api/v1/notifications/count')->assertOk()->json('data.count');
    keepPlace('kept');
    Event::fake([NotificationsChanged::class]);
    foreach (range(1, 10) as $ignored) {
        $takeBack();
        expect(newsOf('kept'))->toBe([])->and($unseen())->toBe(0);
        keepPlace('kept');
    }
    expect(newsOf('kept'))->toHaveCount(1)->and($unseen())->toBe(1)->and(newsMails('kept'))->toHaveCount(1);
    Event::assertNotDispatched(NotificationsChanged::class, static fn (NotificationsChanged $event): bool => $event->notificationCuid !== null);

    // What the person saw stays seen, and the line names who keeps the place now
    Notification::query()->update(['seen_at' => now()]);
    $takeBack();
    newsCall('owner', 'POST', '/places', ['people' => [$this->c['kept']->cuid]])->assertSuccessful();
    expect(newsOf('kept'))->toBe(["cohort_place: {$this->c['owner']->name} keeps a place for you in January 2027"])->and($unseen())->toBe(0);

    $this->travel(15)->days();
    newsCall('host', 'POST', '/close')->assertOk();
    newsCall('host', 'POST', '/open')->assertOk();
    expect(newsMails('kept'))->toHaveCount(1);
    $takeBack();
    keepPlace('kept');
    expect(newsOf('kept'))->toBe(['cohort_place: Ben keeps a place for you in January 2027'])->and($unseen())->toBe(1)->and(newsMails('kept'))->toHaveCount(2);
});

test('the line of a place can come without a name, and stays', function (bool $isBefore) {
    $this->cohort = ($this->of)()->open()->create($this->days);
    $block = function (): void {
        $this->c['kept']->blockedUsers()->attach($this->c['host']);
        app(PrunesNotifications::class)->forBlock($this->c['kept'], $this->c['host']);
    };
    $isBefore && $block();
    keepPlace('kept');
    $isBefore || $block();
    expect(newsOf('kept'))->toBe(['cohort_place: A host keeps a place for you in January 2027']);
})->with(['blocked before' => true, 'blocked after' => false]);

// ---------------------------------------------------------------------------------------------------------------------
// A host who comes later, and a person who was taken out
// ---------------------------------------------------------------------------------------------------------------------

test('the people who are in it read the name of a host who comes later, and no choice and no block turns the line off', function () {
    $this->cohort = ($this->of)()->havingIn($this->c['in'])->keepingPlacesFor($this->c['kept'])->open()->create($this->days);
    NotificationEmailChoice::query()->create(['user_id' => $this->c['in']->id, 'group' => 'cohorts', 'state' => NotificationEmailChoice::STATE_OFF]);

    nameHosts('host');
    expect(newsOf('in'))->toBe([]);
    // Also an owner who names themself
    nameHosts('host', 'dana', 'owner');
    $owner = $this->c['owner']->name;
    $now = fn (string $name): string => "cohort_host: {$name} is a host of January 2027 now, and sees which steps of its program you did";
    expect(newsOf('in'))->toEqualCanonicalizing([$now('Dana'), $now($owner)])->and(newsMails('in'))->toHaveCount(0)
        ->and(newsOf('kept'))->toBe([])->and(newsOf('host'))->toBe([])->and(newsOf('dana'))->toBe([]);

    app(PrunesNotifications::class)->forBlock($this->c['in'], $this->c['dana']);
    nameHosts('host', 'owner');
    expect(newsOf('in'))->toEqualCanonicalizing(['cohort_host: Dana was a host of January 2027', $now($owner)]);

    // Who enters after it read the name before the yes, and is told of a host who comes later
    enterCohort('kept');
    expect(newsOf('kept'))->toBe([]);
    nameHosts('host', 'owner', 'dana');
    expect(newsOf('in'))->toEqualCanonicalizing([$now('Dana'), $now($owner)])->and(newsOf('kept'))->toBe([$now('Dana')])->and(newsMails('kept'))->toHaveCount(1);

    $this->c['dana']->delete();
    expect(newsOf('kept'))->toBe(['cohort_host: A person who is gone was a host of January 2027']);
});

test('a host who is named, taken away and named again is one line and one email in 14 days, also for a person who left and came back', function () {
    $this->cohort = ($this->of)()->havingIn($this->c['in'])->byTheDoor()->open()->create($this->days);
    $now = 'cohort_host: Dana is a host of January 2027 now, and sees which steps of its program you did';
    nameHosts('host', 'dana');
    $first = Notification::query()->sole()->cuid;
    foreach (range(1, 3) as $ignored) {
        nameHosts('host');
        expect(newsOf('in'))->toBe(['cohort_host: Dana was a host of January 2027']);
        nameHosts('host', 'dana');
        expect(newsOf('in'))->toBe([$now]);
    }
    // Nobody reads what this person did while they are not in it
    newsCall('in', 'DELETE', '/entry')->assertSuccessful();
    expect(newsOf('in'))->toBe([]);
    enterCohort('in');
    nameHosts('host');
    nameHosts('host', 'dana');
    expect(newsOf('in'))->toBe([$now])->and(Notification::query()->sole()->cuid)->toBe($first)->and(newsMails('in'))->toHaveCount(1);

    $this->travel(15)->days();
    nameHosts('host');
    nameHosts('host', 'dana');
    expect(newsOf('in'))->toBe([$now])->and(Notification::query()->sole()->cuid)->not->toBe($first)->and(newsMails('in'))->toHaveCount(2);
});

test('each way to become a host gives the line, also after the community has another owner', function () {
    $this->cohort = ($this->of)()->havingIn($this->c['in'])->open()->create($this->days);
    $was = $this->c['owner'];
    $now = fn (string $who): string => "cohort_host: {$this->c[$who]->name} is a host of January 2027 now, and sees which steps of its program you did";
    nameHosts('host', 'owner');
    expect(newsOf('in'))->toBe([$now('owner')]);

    // The new owner is no host because of it, and the one of before stays one
    givesCommunity($was, $this->community, $this->c['admin']);
    expect($this->cohort->hosts()->pluck('users.id')->all())->toEqualCanonicalizing([$this->c['host']->id, $was->id])->and(newsOf('in'))->toBe([$now('owner')]);
    $this->c = [...$this->c, 'owner' => $this->c['admin'], 'former' => $was];
    nameHosts('host', 'former', 'owner');
    expect(newsOf('in'))->toEqualCanonicalizing([$now('former'), $now('owner')])->and(newsMails('in'))->toHaveCount(2);
});

test('the line says what is true now: after the last day, and after the days in which the hosts see the steps', function () {
    $this->cohort = ($this->of)()->havingIn($this->c['in'])->open()->create([...$this->days, 'ends_on' => '2027-02-15']);
    keepPlace('kept');
    nameHosts('host', 'dana');
    $this->travelTo('2027-02-17 10:00:00');
    expect(newsOf('kept'))->toBe(['cohort_place: Ben kept a place for you in January 2027']);
    // Day 30 after the last one counts, as in the notice
    $this->travelTo('2027-03-17 10:00:00');
    nameHosts('host', 'owner');
    expect(newsOf('in'))->toBe(["cohort_host: {$this->c['owner']->name} is a host of January 2027 now, and sees which steps of its program you did"]);
    $this->travelTo('2027-03-18 10:00:00');
    expect(newsOf('in'))->toBe(["cohort_host: {$this->c['owner']->name} is a host of January 2027 now"]);
});

test('the host who takes out a person who left a moment ago reads that nobody was taken out', function () {
    $this->cohort = ($this->of)()->havingIn($this->c['in'])->open()->create($this->days);
    newsCall('in', 'DELETE', '/entry')->assertSuccessful();
    foreach ([$this->c['in']->cuid, $this->c['member']->cuid, 'nobody'] as $cuid) {
        newsCall('host', 'DELETE', "/people/{$cuid}")->assertConflict()->assertJsonPath('metadata.reason', 'not_in_cohort');
    }
    expect(newsOf('in'))->toBe([])->and(CohortMember::query()->sole()->end_reason)->toBe(KnowiiCohortEnd::Left);
});

test('a person who was taken out is told one time, without an email, and the line leads to the program', function () {
    $this->cohort = ($this->of)()->havingIn($this->c['in'])->open()->create($this->days);
    nameHosts('host', 'dana');
    newsCall('host', 'DELETE', '/people/'.$this->c['in']->cuid)->assertSuccessful();
    newsCall('host', 'DELETE', '/people/'.$this->c['in']->cuid)->assertConflict();
    expect(newsOf('in'))->toBe(['cohort_taken_out: You are not in January 2027 any more. Your program goes on'])->and(newsMails('in'))->toHaveCount(1);
    $target = $this->actingAs($this->c['in'])->getJson('/api/v1/notifications')->json('data.0.target');
    expect($target['program_slug'])->toBe($this->program->slug)->and($target)->not->toHaveKey('cohort_slug');

    // Nobody tells a person who left by themself what they did
    newsCall('host', 'POST', '/places', ['people' => [$this->c['in']->cuid]])->assertSuccessful();
    enterCohort('in');
    newsCall('in', 'DELETE', '/entry')->assertSuccessful();
    expect(newsOf('in'))->toBe([]);
});

// ---------------------------------------------------------------------------------------------------------------------
// The email
// ---------------------------------------------------------------------------------------------------------------------

test('the email says the line, the program and the days, and its group has a switch for the people of a cohort only', function () {
    $this->cohort = ($this->of)()->havingIn($this->c['in'])->open()->create($this->days);
    $switches = fn (string $who): array => array_keys($this->actingAs($this->c[$who])->getJson('/api/v1/notifications/email-settings')->assertOk()->json('data.groups'));
    expect($switches('kept'))->not->toContain('cohorts');
    keepPlace('kept');
    expect($switches('kept'))->toContain('cohorts')->and($switches('in'))->toContain('cohorts')->and($switches('member'))->not->toContain('cohorts');

    [$mail] = newsMails('kept');
    $url = route('programs.cohort', ['communitySlug' => $this->community->slug, 'programSlug' => $this->program->slug, 'cohortSlug' => $this->cohort->slug]);
    expect($mail->getSubject())->toBe('Ben keeps a place for you in January 2027')->and($mail->getHeaders()->has('List-Unsubscribe'))->toBeTrue()
        ->and((string) $mail->getTextBody())->toContain('Open the cohort: '.$url)->and((string) $mail->getHtmlBody())->toContain('href="'.$url.'"');
    foreach ([(string) $mail->getTextBody(), html_entity_decode(strip_tags((string) $mail->getHtmlBody()))] as $body) {
        expect($body)->toContain('the program "Note basics" together, from 15 February 2027 to 26 March 2027')->toContain('Stop emails like this');
    }
});

test('an email that waits goes one time, while its line is true and nobody saw it, and the person wants it', function (Closure $change, int $then, int $later) {
    config()->set('queue.default', 'database');
    NotificationEmailSetting::factory()->quiet('09:00', '11:30')->create(['user_id' => $this->c['kept']->id]);
    $this->cohort = ($this->of)()->open()->create($this->days);
    keepPlace('kept');
    newsWork('2027-02-10 10:01:00');
    expect(newsOf('kept'))->toHaveCount(1)->and(newsMails('kept'))->toBe([]);
    $change();
    newsWork('2027-02-10 11:30:00');
    expect(newsMails('kept'))->toHaveCount($then);

    // The place is kept, the cohort is open, and the instance has cohorts
    config()->set('features.off', []);
    newsCall('host', 'POST', '/open')->assertOk();
    keepPlace('kept');
    newsWork('2027-02-12 12:00:00');
    expect(newsMails('kept'))->toHaveCount($later);
})->with([
    'nothing changes' => [fn () => null, 1, 1],
    'the person saw the line' => [fn () => Notification::query()->update(['seen_at' => now()]), 0, 0],
    'the cohort is closed' => [fn () => newsCall('host', 'POST', '/close')->assertOk(), 0, 1],
    'the place is taken back' => [fn () => newsCall('host', 'DELETE', '/places/'.test()->c['kept']->cuid)->assertSuccessful(), 0, 1],
    'the place is taken back and kept again' => [function (): void {
        newsCall('host', 'DELETE', '/places/'.test()->c['kept']->cuid)->assertSuccessful();
        keepPlace('kept');
    }, 1, 1],
    'the instance has no cohorts' => [fn () => config()->set('features.off', ['cohorts']), 0, 0],
    'the community is stopped' => [fn () => NotificationEmailCommunityStop::query()->create(['user_id' => test()->c['kept']->id, 'community_id' => test()->community->id]), 0, 0],
    'a pause starts' => [fn () => NotificationEmailSetting::query()->where('user_id', test()->c['kept']->id)->update(['paused_until' => '2027-02-12 10:00:00']), 0, 1],
]);

test('an email that waits goes only to a person whom it still concerns', function (Closure $change, int $sent) {
    config()->set('queue.default', 'database');
    foreach (['kept', 'in'] as $who) {
        NotificationEmailSetting::factory()->quiet('09:00', '11:30')->create(['user_id' => $this->c[$who]->id]);
    }
    $this->cohort = ($this->of)()->havingIn($this->c['in'])->open()->create($this->days);
    keepPlace('kept');
    nameHosts('host', 'dana');
    newsWork('2027-02-10 10:01:00');
    $change();
    newsWork('2027-02-10 11:30:00');
    expect(newsMails('kept'))->toHaveCount($sent)->and(newsMails('in'))->toHaveCount($sent)->and(DB::table('failed_jobs')->count())->toBe(0);
})->with([
    'nothing changes' => [fn () => null, 1],
    'the plan has no cohorts any more, and this one goes on' => [function (): void {
        plansConfigured();
        DB::table('communities')->update(['plan_key' => 'birch']);
    }, 1],
    'a no, and a leave' => [function (): void {
        newsCall('kept', 'POST', '/place/decline')->assertSuccessful();
        newsCall('in', 'DELETE', '/entry')->assertSuccessful();
    }, 0],
    'a yes, and a person who is taken out' => [function (): void {
        enterCohort('kept');
        newsCall('host', 'DELETE', '/people/'.test()->c['in']->cuid)->assertSuccessful();
    }, 0],
    'a place that is taken back, and a host who is none any more' => [function (): void {
        newsCall('host', 'DELETE', '/places/'.test()->c['kept']->cuid)->assertSuccessful();
        nameHosts('host');
    }, 0],
    'both left the community' => [fn () => array_map(fn (string $who) => test()->community->removeUser(test()->c[$who]), ['kept', 'in']), 0],
    'both accounts are deleted' => [fn () => array_map(fn (string $who) => test()->c[$who]->delete(), ['kept', 'in']), 0],
    'the cohort is deleted' => [fn () => newsCall('owner', 'DELETE', '')->assertSuccessful(), 0],
]);

test('the export of the person names the cohort of each line', function () {
    $this->cohort = ($this->of)()->open()->create($this->days);
    keepPlace('kept');
    $zip = new ZipArchive;
    $path = app(ExportsUsers::class)->export($this->c['kept']);
    $zip->open($path);
    $data = json_decode((string) $zip->getFromName('activity.json'), true);
    $zip->close();
    unlink($path);
    expect($data['notifications'][0]['cohort'])->toBe($this->cohort->cuid);
});
