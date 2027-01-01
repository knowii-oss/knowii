<?php

use App\Actions\Resources\CaptureResourcePage;
use App\ApiRoutes;
use App\Contracts\Comments\CreatesComments;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\Films\FilmMaker;
use App\Contracts\Rooms\MediaServer;
use App\Contracts\Rooms\Recorder;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiCourseMaterialKind;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiSearchKind;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Spaces\SpaceTreeChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Mail\FinishSignUp;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\AccessGroupMember;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Conversation;
use App\Models\CourseMaterial;
use App\Models\Event as EventModel;
use App\Models\ModerationCase;
use App\Models\Notification as NotificationLine;
use App\Models\OwnershipOffer;
use App\Models\Page;
use App\Models\Post;
use App\Models\Quiz;
use App\Models\QuizResult;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\RoomGroup;
use App\Models\RoomRound;
use App\Models\RoomSession;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Models\UserIdentity;
use App\Support\AccessGroupMemberships;
use App\Support\AccessNotices;
use App\Support\AccessReason;
use App\Support\ByteSizes;
use App\Support\Files\FilePlaces;
use App\Support\Films\MediaDisk;
use App\Support\NotificationMailWaits;
use App\Support\Plans\PlansFile;
use App\Support\Rooms\RecordingList;
use App\Support\Rooms\RecordingNotice;
use App\Support\Rooms\RecordingParts;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomSessions;
use App\Support\Sessions\SharedSessions;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\MailFake;
use Illuminate\Testing\TestResponse;
use Tests\Fakes\FakeFilmMaker;
use Tests\Fakes\FakeMediaServer;
use Tests\Fakes\FakeRecorder;
use Tests\TestCase;
use Visus\Cuid2\Cuid2;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "uses()" function to bind a different classes or traits.
|
*/

uses(TestCase::class, RefreshDatabase::class)->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * A capturer (ADR 0018) whose HTTP calls are faked, in order: the page (GET), then the icon of the site. The HTML
 * must not reference a cover image, else add its answer.
 *
 * @param  list<Response>  $more  Answers after the page (default: the icon is missing)
 */
function fakeCapturer(string $html, string $contentType = 'text/html; charset=utf-8', int $status = 200, array $more = []): CaptureResourcePage
{
    $capturer = new CaptureResourcePage;
    $capturer->setHttpHandlerStack(HandlerStack::create(new MockHandler([
        new Response($status, ['Content-Type' => $contentType], $html),
        ...($more === [] ? [new Response(404, [], '')] : $more),
    ])));

    return $capturer;
}

/**
 * A community with one user per role, and a user outside of it.
 *
 * @return array{community: Community, owner: User, admin: User, moderator: User, member: User, outsider: User}
 */
function communityWithMembers(KnowiiCommunityVisibility $visibility = KnowiiCommunityVisibility::Private): array
{
    $owner = User::factory()->withUserProfile()->create();
    $community = Community::factory()->create(['owner_id' => $owner->id, 'visibility' => $visibility]);

    $users = ['community' => $community, 'owner' => $owner];

    foreach (['admin' => KnowiiCommunityMemberRole::Admin, 'moderator' => KnowiiCommunityMemberRole::Moderator, 'member' => KnowiiCommunityMemberRole::Member] as $key => $role) {
        $user = User::factory()->withUserProfile()->create();
        $community->users()->attach($user, ['role' => $role]);
        $users[$key] = $user;
    }

    $users['outsider'] = User::factory()->withUserProfile()->create();

    /** @var array{community: Community, owner: User, admin: User, moderator: User, member: User, outsider: User} $users */
    return $users;
}

/**
 * Puts a person in an access group with a reason, as the application does (#1452): by hand when no other one is named. The
 * person must be a member of the community. A test that only reads can attach the member instead
 */
function inGroup(AccessGroup $group, User $member, ?AccessReason $reason = null): void
{
    expect(AccessGroupMemberships::give($group, $member, $reason ?? AccessReason::manual($group->community->owner_id)))->not->toBeNull();
}

/**
 * An access with an end, whose reminder is a line that waits for its email (#1452)
 */
function endingAccess(AccessGroup $group, User $member, CarbonImmutable $end): void
{
    AccessGroupMemberships::give($group, $member, AccessReason::invitation(null)->until($end));
    $grant = AccessGroupGrant::query()->where('access_group_id', $group->id)->where('user_id', $member->id)->sole();
    AccessGroupMemberships::claimReminder($grant);
    AccessNotices::endsSoon([$grant->id]);
}

/**
 * The kinds of the open reasons of a person for a group, in the order of the alphabet. Checks the rule of the two tables too:
 * the person is in the group exactly while one reason is active
 *
 * @return list<string>
 */
function reasonsFor(AccessGroup $group, User $member): array
{
    $grants = AccessGroupGrant::query()->where('access_group_id', $group->id)->where('user_id', $member->id);
    expect(AccessGroupMember::query()->where('access_group_id', $group->id)->where('user_id', $member->id)->count())->toBe($grants->clone()->active()->exists() ? 1 : 0);

    return array_values($grants->whereNull('ended_at')->get()->map(static fn (AccessGroupGrant $grant): string => $grant->kind->value)->sort()->all());
}

/**
 * A reply to a post of the member, in a public community, that waits for the email about replies and mentions (#1393): the
 * line, and the row of the account that waits. The date of the reply is 11 minutes ago
 *
 * @param  array<string, mixed>  $space
 * @param  array<string, mixed>  $post
 * @param  array<string, mixed>  $comment
 */
function waitingReply(User $reader, ?User $author = null, array $space = [], array $post = [], array $comment = []): Comment
{
    $community = Community::factory()->create(['visibility' => KnowiiCommunityVisibility::Public]);
    $community->users()->attach($reader, ['role' => KnowiiCommunityMemberRole::Member]);
    $page = Post::factory()->inSpace(Space::factory()->create(['community_id' => $community->id, ...$space]))->create(['author_id' => $reader->id, ...$post]);
    $reply = Comment::factory()->onPost($page)->create(['body' => 'I use one inbox', 'created_at' => now()->subMinutes(11), ...($author === null ? [] : ['author_id' => $author->id]), ...$comment]);
    NotificationLine::factory()->forComment($reply, $reader)->create(['kind' => KnowiiNotificationKind::PostComment, 'unseen_since' => $reply->created_at]);
    NotificationMailWaits::add($reader->id);

    return $reply;
}

/**
 * A direct message to the member that waits for the notification email (#1393): the message, not read, and the row of the
 * account that waits. The date of the message is 11 minutes ago. Without a community and without a conversation, it makes a
 * public community with both and their one-to-one conversation; `$others` makes a group
 *
 * @param  array<string, mixed>  $message
 * @param  list<User>  $others
 */
function waitingMessage(User $reader, User $author, array $message = [], Community|Conversation|null $in = null, array $others = []): ChatMessage
{
    if (! $in instanceof Conversation) {
        $community = $in ?? Community::factory()->create(['visibility' => KnowiiCommunityVisibility::Public]);
        $community->users()->syncWithoutDetaching(array_fill_keys(array_map(static fn (User $user): int => $user->id, [$reader, $author, ...$others]), ['role' => KnowiiCommunityMemberRole::Member]));
        $in = Conversation::query()->create(['community_id' => $community->id, 'created_by' => $author->id, 'direct_key' => $others === [] ? Conversation::directKey($reader, $author) : null]);
        $in->participants()->attach(array_map(static fn (User $user): int => $user->id, [$reader, $author, ...$others]));
    }
    $sent = ChatMessage::factory()->create([
        'space_id' => null, 'conversation_id' => $in->id, 'community_id' => $in->community_id, 'author_id' => $author->id,
        'body' => 'Are you free on Monday?', 'created_at' => now()->subMinutes(11), ...$message,
    ]);
    $in->update(['last_message_at' => $sent->created_at]);
    NotificationMailWaits::add($reader->id);

    return $sent;
}

/**
 * Runs the callback without the transaction of the test: the framework starts a transaction again after a deadlock only
 * when it is the outer one. The rows are really stored, so they are deleted at the end.
 */
function withoutTestTransaction(Closure $callback): void
{
    $counts = static fn (): array => [User::query()->count(), DB::table('communities')->count(), DB::table('resources')->count(), ModerationCase::query()->count(), DB::table('invitation_mails')->count() + DB::table('mail_deliveries')->count()];
    DB::rollBack();
    $before = $counts();
    try {
        $callback();
    } finally {
        DB::table('communities')->delete();
        DB::table('resources')->delete();
        DB::table('users')->delete();
        // An email of the callback counts in the month
        DB::table('mail_usage_months')->delete();
        // The records of the email of an invitation stay when the invitation goes
        DB::table('invitation_mails')->delete();
        DB::table('mail_deliveries')->delete();
        // The lines of deleted files outlive their owner for an hour
        DB::table('loose_files')->delete();
        $after = $counts();
        DB::beginTransaction();
    }
    expect($before)->toBe([0, 0, 0, 0, 0])->and($after)->toBe($before);
}

/**
 * The owner asks this member to become the owner of the community (#1910). Gives the yes of the member, to run later: each person and the
 * community are read again then
 *
 * @param  array<string, mixed>  $more  More of the question
 * @return Closure(): Community
 */
function transferAsked(User $owner, Community $community, User $member, array $more = []): Closure
{
    app(TransfersCommunityOwnership::class)->ask(User::query()->findOrFail($owner->id), Community::query()->findOrFail($community->id), ['member' => $member->cuid, 'password' => 'password', ...$more]);
    $question = questionOf($community);

    return static fn (): Community => app(TransfersCommunityOwnership::class)->accept(User::query()->findOrFail($member->id), Community::query()->findOrFail($community->id), $question);
}

/**
 * What an answer to the question of this community sends. Without a question, the name of one that is over
 *
 * @return array{offer: string}
 */
function questionOf(Community $community): array
{
    return ['offer' => (string) (OwnershipOffer::query()->where('community_id', $community->id)->value('cuid') ?? 'over')];
}

/**
 * The owner gives the community to this member, who says yes at once. The models of the test tell the new state
 *
 * @param  array<string, mixed>  $more  More of the question
 */
function givesCommunity(User $owner, Community $community, User $member, array $more = []): void
{
    transferAsked($owner, $community, $member, $more)();
    $community->refresh();
    $owner->unsetRelations();
    $member->unsetRelations();
}

/**
 * Two changes at the same moment, each on a real connection to the database. The first one holds its transaction open. The
 * second one stops at the row that the first one holds, after 300 ms. Then the second one runs again, and the first one ends
 * exactly when the second one asks for that row: so all that it read before is from the time before the first one ended.
 *
 * @param  Closure(): mixed  $first
 * @param  Closure(): mixed  $second
 * @param  string  $waitsAt  The start or a part of the statement that waits, as a regular expression
 */
function changesAtTheSameMoment(Closure $first, Closure $second, string $waitsAt): mixed
{
    $default = (string) config('database.default');
    config(['database.connections.second_change' => config('database.connections.'.$default)]);
    $other = DB::connection('second_change');
    $isStopped = false;
    $isOver = false;
    DB::connection($default)->beginTransaction();
    try {
        $first();
        DB::setDefaultConnection('second_change');
        $other->statement("SET lock_timeout = '300ms'");
        try {
            $second();
        } catch (QueryException $e) {
            $isStopped = $e->getCode() === '55P03';
        }
        // A change that never asks for the row fails here, with the name of its test
        $other->statement("SET lock_timeout = '5s'");
        $other->beforeExecuting(static function (string $query) use ($default, $waitsAt, &$isOver): void {
            if (! $isOver && preg_match($waitsAt, $query) === 1) {
                $isOver = true;
                DB::connection($default)->commit();
            }
        });
        $result = $second();
        expect($isStopped)->toBeTrue('the second change waits')->and($isOver)->toBeTrue('the second change asks for the row');

        return $result;
    } finally {
        DB::setDefaultConnection($default);
        while (DB::connection($default)->transactionLevel() > 0) {
            DB::connection($default)->rollBack();
        }
        DB::purge('second_change');
    }
}

/**
 * The database ends the next statement of this form with a deadlock, once
 *
 * @return ArrayObject<int, string>
 */
function deadlockOnce(string $start): ArrayObject
{
    $ended = new ArrayObject;
    DB::beforeExecuting(static function (string $query, array $bindings, Connection $connection) use ($start, $ended): void {
        if (count($ended) === 0 && str_starts_with($query, $start)) {
            $ended->append($query);
            throw new QueryException($connection->getName() ?? 'pgsql', $query, $bindings, new PDOException('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected'));
        }
    });

    return $ended;
}

/*
|--------------------------------------------------------------------------
| The fake sign-in provider of the entitlements (#1386, ADR 0047)
|--------------------------------------------------------------------------
|
| HTTP fakes for the discovery document, the keys, the token endpoint (client credentials) and the read of one subject, and
| change calls that the test signs with an Ed25519 key made at run time. No real provider is ever called.
*/

const ENT_ISSUER = 'https://auth.example.test';
const ENT_CLIENT_ID = 'knowii-test-client';
const ENT_CLIENT_SECRET = 'a-secret-that-is-not-real';
const ENT_ACCESS_TOKEN = 'ENT-ACCESS-TOKEN-';
const ENT_EVENT_TYPE = 'entitlements-event+jwt';
const ENT_WEBHOOK = '/webhooks/oidc/entitlements';

function entB64(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/**
 * The configuration of an instance that reads entitlements, for the communities of the given slugs
 *
 * @param  list<string>  $slugs
 * @param  array<string, string|null>  $override
 */
function entConfigure(array $slugs = [], array $override = []): void
{
    config([
        'app.url' => 'https://knowii.test',
        'services.oidc' => [
            'issuer' => ENT_ISSUER,
            'client_id' => ENT_CLIENT_ID,
            'client_secret' => ENT_CLIENT_SECRET,
            'scopes' => 'openid profile email',
            'label' => 'Example account',
            'entitlements_url' => ENT_ISSUER.'/v1/subjects/{subject}/entitlements',
            'entitlements_scope' => 'entitlements:read:subjects',
            'entitlements_resource' => ENT_ISSUER.'/v1',
            'entitlements_sign_in_scope' => 'entitlements:read',
            'entitlement_communities' => implode(',', $slugs),
            ...$override,
        ],
    ]);
}

/**
 * @return array{secret: string, public: string, jwk: array<string, string>}
 */
function entEdKey(string $kid): array
{
    $pair = sodium_crypto_sign_keypair();
    $public = sodium_crypto_sign_publickey($pair);

    return [
        'secret' => base64_encode(sodium_crypto_sign_secretkey($pair)),
        'public' => $public,
        'jwk' => ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => $kid, 'use' => 'sig', 'alg' => 'EdDSA', 'x' => entB64($public)],
    ];
}

/**
 * The provider: its key, what the test wants it to answer, and what it was asked. `answers` maps a subject to
 * `['status' => 200, 'entitlements' => [...]]`, a status (404, 500...), `'timeout'` or `'garbage'`.
 */
function entFakeProvider(): stdClass
{
    $provider = new stdClass;
    $provider->ed = entEdKey('ed-1');
    $provider->jwks = [$provider->ed['jwk']];
    $provider->tokenStatus = 200;
    $provider->discoveryStatus = 200;
    $provider->tokenExpiresIn = 600;
    $provider->tokenRequests = [];
    $provider->reads = [];
    $provider->answers = [];

    Http::preventStrayRequests();
    Http::fake([
        'auth.example.test/.well-known/openid-configuration' => fn () => $provider->discoveryStatus !== 200 ? Http::response(['error' => 'x'], $provider->discoveryStatus) : Http::response([
            'issuer' => ENT_ISSUER,
            'authorization_endpoint' => ENT_ISSUER.'/authorize',
            'token_endpoint' => ENT_ISSUER.'/token',
            'jwks_uri' => ENT_ISSUER.'/jwks',
            'response_types_supported' => ['code'],
            'code_challenge_methods_supported' => ['S256'],
            'id_token_signing_alg_values_supported' => ['EdDSA'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
        ]),
        'auth.example.test/jwks' => fn () => Http::response(['keys' => $provider->jwks]),
        'auth.example.test/token' => function (ClientRequest $request) use ($provider) {
            $provider->tokenRequests[] = $request;
            if ($provider->tokenStatus !== 200) {
                return Http::response(['error' => 'invalid_client'], $provider->tokenStatus);
            }

            return Http::response(['access_token' => ENT_ACCESS_TOKEN.count($provider->tokenRequests), 'token_type' => 'Bearer', 'expires_in' => $provider->tokenExpiresIn]);
        },
        'auth.example.test/v1/subjects/*' => function (ClientRequest $request) use ($provider) {
            $subject = rawurldecode(explode('/', trim((string) parse_url($request->url(), PHP_URL_PATH), '/'))[2] ?? '');
            $provider->reads[] = ['subject' => $subject, 'authorization' => $request->header('Authorization')[0] ?? ''];
            $answer = $provider->answers[$subject] ?? 404;
            // A closure answers by the number of reads so far (the first read, the second one)
            if ($answer instanceof Closure) {
                $answer = $answer(count($provider->reads));
            }

            if ($answer === 'timeout') {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }
            if ($answer === 'garbage') {
                return Http::response('<html>not json</html>', 200);
            }
            if (is_int($answer)) {
                return Http::response(['error' => 'x'], $answer);
            }

            return Http::response(['sub' => $answer['sub'] ?? $subject, 'entitlements' => $answer['entitlements'], 'grants' => [['source' => 'secret-source']], 'checked_at' => '2026-11-16T10:00:00Z'], $answer['status'] ?? 200);
        },
    ]);

    return $provider;
}

/**
 * The provider says that the subject holds these keys
 *
 * @param  list<string>  $keys
 */
function entGrant(stdClass $provider, string $subject, array $keys): void
{
    $provider->answers[$subject] = ['status' => 200, 'entitlements' => $keys];
}

/**
 * A connected account of the provider of the instance, for a member
 */
function entIdentity(User $user, string $subject = 'sub-ada'): UserIdentity
{
    return UserIdentity::factory()->create(['user_id' => $user->id, 'issuer' => ENT_ISSUER, 'subject' => $subject]);
}

/**
 * The claims of a good change call
 *
 * @param  array<string, mixed>  $override
 * @param  list<string>  $without
 * @return array<string, mixed>
 */
function entEventClaims(array $override = [], array $without = []): array
{
    $claims = [
        'iss' => ENT_ISSUER,
        'aud' => ENT_CLIENT_ID,
        'sub' => 'sub-ada',
        'jti' => 'jti-'.bin2hex(random_bytes(6)),
        'iat' => now()->getTimestamp() - 5,
        'exp' => now()->getTimestamp() + 295,
        'event' => 'entitlements.changed',
        ...$override,
    ];

    return array_diff_key($claims, array_flip($without));
}

/**
 * A change call signed by the provider (its key and `typ`, unless the test changes them)
 *
 * @param  array<string, mixed>  $claims
 */
function entEventToken(stdClass $provider, array $claims, string $type = ENT_EVENT_TYPE, ?string $secret = null, ?string $kid = 'ed-1'): string
{
    return JWT::encode($claims, $secret ?? $provider->ed['secret'], 'EdDSA', $kid, ['typ' => $type]);
}

/**
 * A token with a header and a signature of the test's choice (the library refuses to make some of them)
 *
 * @param  array<string, mixed>  $header
 * @param  array<string, mixed>  $claims
 */
function entForge(array $header, array $claims, string $signature = ''): string
{
    return entB64((string) json_encode($header)).'.'.entB64((string) json_encode($claims)).'.'.entB64($signature);
}

/**
 * The legal texts of the fixtures (tests/Fixtures/legal) without the given files, by file name: what a test gives to
 * useLegalFolder() for an instance that has every text but these (#1653)
 *
 * @return array<string, string>
 */
function legalTextsWithout(string ...$without): array
{
    $files = [];
    foreach (glob(dirname(__DIR__).'/tests/Fixtures/legal/*') ?: [] as $path) {
        if (! in_array(basename($path), $without, true)) {
            $files[basename($path)] = (string) file_get_contents($path);
        }
    }

    return $files;
}

/**
 * Every mail class of the application (ADR 0069), the abstract ones too: each class of a file of `app/`, in any folder,
 * that is a Mailable, or a notification with a toMail() method. A new mail class is found wherever it lives. The tests of
 * the search give another folder and its namespace.
 *
 * @return list<class-string>
 */
function applicationMailClasses(?string $root = null, string $namespace = 'App\\'): array
{
    $root = rtrim($root ?? dirname(__DIR__).'/app', '/').'/';
    $classes = [];
    foreach (applicationPhpFiles($root) as $path) {
        $class = $namespace.str_replace('/', '\\', substr($path, strlen($root), -4));
        if (! class_exists($class)) {
            continue;
        }
        if (is_subclass_of($class, Mailable::class) || (is_subclass_of($class, Notification::class) && method_exists($class, 'toMail'))) {
            $classes[] = $class;
        }
    }
    sort($classes);

    return $classes;
}

/**
 * The files of `app/` (or of another folder) that send a mail with no mail class, so with no queue, no encryption and no
 * hidden error text (ADR 0069): Mail::raw(), Mail::html(), Mail::plain() and Mail::send() with a view and a closure, also
 * through a named mailer, and a mailable of an anonymous class. A mail of a class goes through Mail::to(...).
 *
 * @return list<string> The paths, from the folder
 */
function applicationMailSendsWithoutAClass(?string $root = null): array
{
    $root = rtrim($root ?? dirname(__DIR__).'/app', '/').'/';
    $sends = [];
    foreach (applicationPhpFiles($root) as $path) {
        $code = (string) file_get_contents($path);
        if (preg_match('/\bMail::(?:mailer\([^)]*\)\s*->\s*)?(?:raw|html|plain|send)\s*\(|new\s+class\b[^{]*\bextends\s+\\\\?(?:Illuminate\\\\Mail\\\\)?Mailable\b/', $code) === 1) {
            $sends[] = substr($path, strlen($root));
        }
    }
    sort($sends);

    return $sends;
}

/**
 * Every PHP file of a folder and of its folders
 *
 * @return list<string>
 */
function applicationPhpFiles(string $root): array
{
    $paths = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
            $paths[] = $file->getPathname();
        }
    }

    return $paths;
}

/**
 * An instance with its two required values (#1653, ADR 0055) and a session cookie of one host (ADR 0068). A test that
 * switches to production calls it first: in production the placeholders of the test environment count as not set, the
 * development name of the session cookie is refused, and every request answers 503. The cookie is secure, as in
 * production: Symfony refuses a cookie with the prefix "__Host-" without the flag "secure".
 */
function configuredInstance(): void
{
    config([
        'legal.operator' => 'Example Ltd (Ireland)',
        'legal.contact_email' => 'hello@example.com',
        'session.cookie' => '__Host-knowii_session',
        'session.domain' => null,
        'session.secure' => true,
    ]);
}

/**
 * Everything that the application logs from now on: the messages and the contexts, as one text each
 */
function entCaptureLogs(): ArrayObject
{
    $logged = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($logged) {
        $logged[] = $event->message.' '.json_encode($event->context, JSON_UNESCAPED_SLASHES);
    });

    return $logged;
}

/**
 * The token of the last mail "Finish your sign-up" to the address (ADR 0065): from the fake of the mailer when the test
 * fakes it, else from the link of the last such mail of the array mailer. Null: no such mail
 */
function signUpLinkToken(string $email): ?string
{
    $mailer = Mail::getFacadeRoot();
    if ($mailer instanceof MailFake) {
        $mail = Mail::queued(FinishSignUp::class, static fn (FinishSignUp $mail): bool => $mail->hasTo($email))->last()
            ?? Mail::sent(FinishSignUp::class, static fn (FinishSignUp $mail): bool => $mail->hasTo($email))->last();

        return $mail instanceof FinishSignUp ? $mail->token : null;
    }

    $transport = Mail::mailer('array')->getSymfonyTransport();
    if (! $transport instanceof ArrayTransport) {
        return null;
    }
    foreach ($transport->messages()->reverse() as $message) {
        $original = $message->getOriginalMessage();
        $to = method_exists($original, 'getTo') ? array_map(static fn ($address) => $address->getAddress(), $original->getTo()) : [];
        $body = method_exists($original, 'getTextBody') ? (string) $original->getTextBody() : '';
        if (in_array($email, $to, true) && preg_match('#/register/link/([A-Za-z0-9]{64})#', $body, $match) === 1) {
            return $match[1];
        }
    }

    return null;
}

/**
 * The whole sign-up, as a person does it (ADR 0065): the form (the name and the address), the work of the queue, then the
 * page of the link of the mail (the name, the password, the terms, the zone). The fields of both are in one list; the
 * ones of the page get the defaults of a valid page. Returns the answer of the page of the link
 *
 * @param  array<string, mixed>  $fields
 */
function signUpThroughLink(array $fields): TestResponse
{
    $fields = ['terms' => true, ...$fields];
    if (! array_key_exists('password_confirmation', $fields) && array_key_exists('password', $fields)) {
        $fields['password_confirmation'] = $fields['password'];
    }

    $form = array_intersect_key($fields, array_flip(['name', 'email', 'turnstile_token', 'website']));
    test()->post('/register', $form)->assertSessionHasNoErrors();
    if (config('queue.default') !== 'sync') {
        Artisan::call('queue:work', ['connection' => config('queue.default'), '--stop-when-empty' => true, '--memory' => 0, '--queue' => 'default', '--sleep' => 0, '--tries' => 1]);
    }

    $email = is_string($fields['email'] ?? null) ? mb_strtolower($fields['email']) : '';
    $token = signUpLinkToken($email);
    expect($token)->not->toBeNull();

    $page = array_intersect_key($fields, array_flip(['name', 'password', 'password_confirmation', 'terms', 'time_zone']));

    return test()->post('/register/link/'.$token, $page);
}

/*
|--------------------------------------------------------------------------
| Browsers
|--------------------------------------------------------------------------
|
| A test with two browsers of one account uses real cookies: each browser sends only the cookies that a sign-in gave it.
*/

/**
 * Another browser: it sends no cookie and no header, and the memory of the test holds no session and no signed-in account.
 * The sessions that the store holds stay
 */
function newBrowser(): void
{
    session()->flush();
    // A request of the API makes the guard of Sanctum the default one: a new request starts with the default of the
    // application
    app('auth')->shouldUse('web');
    app('auth')->forgetGuards();
    test()->flushHeaders();
    // The cookies of the test client stay from one request to the next: this browser holds none
    $case = test()->target;
    Closure::bind(function (): void {
        $this->defaultCookies = [];
    }, $case, $case::class)();
}

/**
 * A person signs in with the form of the sign-in page, in a new browser: the cookies that the browser keeps. The cookie of
 * the session, and with "Remember me" the remember cookie
 *
 * @return array{session: array<string, string>, remember: array<string, string>}
 */
function signInWithForm(User $user, string $password = 'password', bool $remember = false): array
{
    newBrowser();
    $response = test()->post('/login', ['email' => $user->email, 'password' => $password, ...($remember ? ['remember' => 'on'] : [])]);
    $response->assertRedirect();
    test()->assertAuthenticatedAs($user);

    $rememberName = auth()->guard('web')->getRecallerName();
    $rememberValue = $response->getCookie($rememberName)?->getValue();

    return [
        'session' => sessionCookieOf($response),
        'remember' => is_string($rememberValue) && $rememberValue !== '' ? [$rememberName => $rememberValue] : [],
    ];
}

/**
 * The cookie of the session that an answer gives to its browser: the browser sends it with its next requests. It has one of two names, the
 * one of a visitor or the one of a sign-in
 *
 * @return array<string, string>
 */
function sessionCookieOf(TestResponse $response): array
{
    $cookies = [];
    foreach ([config()->string('session.cookie'), SharedSessions::accountCookie()] as $name) {
        $cookies[$name] = (string) $response->getCookie($name)?->getValue();
    }
    expect(array_filter($cookies))->toHaveCount(1);

    return array_filter($cookies);
}

/**
 * A browser that holds only these cookies, for the requests that come next. The test client encrypts them as the application
 * does, and a request for JSON sends them too, as a browser does for its own site
 *
 * @param  array<string, string>  $cookies
 */
function browserWith(array $cookies): TestCase
{
    newBrowser();

    return test()->withCookies($cookies)->withCredentials();
}

/**
 * The session driver of the test, for every request that comes next
 */
function useSessionDriver(string $driver): void
{
    config(['session.driver' => $driver]);
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    app('auth')->forgetGuards();
}

/**
 * A request to the authorization of a live channel (`POST /broadcasting/auth`), with a broadcaster that checks the channels:
 * the one of the tests answers yes to everything. The broadcaster of the tests comes back after it, so the events of the
 * other requests go nowhere
 *
 * @param  Closure(): TestResponse  $request
 */
function withCheckingBroadcaster(Closure $request): TestResponse
{
    $default = config('broadcasting.default');
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb' => [
            'driver' => 'reverb',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'app_id' => 'test-app',
            'options' => ['host' => 'localhost', 'port' => 443, 'scheme' => 'https', 'useTLS' => true],
        ],
    ]);
    app(BroadcastManager::class)->forgetDrivers();
    // The channels go to the broadcaster of now
    require base_path('routes/channels.php');

    try {
        return $request();
    } finally {
        config(['broadcasting.default' => $default]);
        app(BroadcastManager::class)->forgetDrivers();
    }
}

/**
 * An uploaded PNG file of one color with these dimensions: a small file (the rows of one bit compress well), a real
 * image that the server can decode
 */
function oneColorPng(int $width, int $height, string $name = 'image.png'): UploadedFile
{
    // Grayscale, one bit per pixel: each row is the filter byte 0 and its bits, all 0
    $rows = str_repeat("\0".str_repeat("\0", intdiv($width + 7, 8)), $height);
    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    $png = "\x89PNG\r\n\x1a\n"
        .$chunk('IHDR', pack('NN', $width, $height)."\x01\x00\x00\x00\x00")
        .$chunk('IDAT', (string) gzcompress($rows, 9))
        .$chunk('IEND', '');
    $path = (string) tempnam(sys_get_temp_dir(), 'knowii-png-');
    file_put_contents($path, $png);

    return new UploadedFile($path, $name, 'image/png', null, true);
}

/*
|--------------------------------------------------------------------------
| A space that a reader cannot read answers as one that does not exist
|--------------------------------------------------------------------------
|
| The helpers of the tests tests/Feature/HiddenSpaces*Test.php (ADR 0044 point 4, ADR 0011). The rules are
| written at the top of HiddenSpacesAnswerAsMissingTest.php; the matrix of the readers and the kinds of routes
| is split by reader, so that no file decides the end of a parallel run.
|
*/

/**
 * The community of the test with a space of each type that only the access group "Staff" reads, an item of each kind in
 * them, and a member of the group (`insider`): the control. Each file of the tests calls it in its `beforeEach`
 */
function hiddenSpacesSetUp(TestCase $test): void
{
    Event::fake([SpaceTreeChanged::class]);
    $test->c = communityWithMembers();
    $community = $test->c['community'];
    $spaceGroup = SpaceGroup::factory()->create(['community_id' => $community->id]);
    $staff = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Staff']);

    // A member of the access group reads every space below: the control
    $test->insider = User::factory()->withUserProfile()->create();
    $community->users()->attach($test->insider, ['role' => 'member']);
    $staff->members()->attach($test->insider);

    $hidden = static function (KnowiiSpaceType $type, string $name) use ($spaceGroup, $staff): Space {
        $space = Space::factory()->inGroup($spaceGroup)->create(['type' => $type, 'visibility' => KnowiiSpaceVisibility::Groups, 'name' => $name]);
        $space->accessGroups()->attach($staff);

        return $space;
    };
    $test->spaces = [
        'discussion' => $hidden(KnowiiSpaceType::Discussion, 'Staff room'),
        'pages' => $hidden(KnowiiSpaceType::Pages, 'Handbook'),
        'course' => $hidden(KnowiiSpaceType::Course, 'Training'),
        'resources' => $hidden(KnowiiSpaceType::Resources, 'Library'),
        'events' => $hidden(KnowiiSpaceType::Events, 'Calendar'),
    ];

    $test->post = Post::factory()->inSpace($test->spaces['discussion'])->create(['title' => 'Salary review']);
    $test->marker = Post::factory()->inSpace($test->spaces['discussion'])->create(['title' => 'Old plan', 'deleted_at' => now()]);
    $test->comment = Comment::factory()->onPost($test->post)->create(['author_id' => $test->insider->id]);
    $test->page = Page::factory()->inSpace($test->spaces['pages'])->create(['title' => 'Pay scales']);
    $test->lesson = Page::factory()->inSpace($test->spaces['course'])->create(['title' => 'First lesson', 'position' => 0]);
    $test->quizLesson = Page::factory()->inSpace($test->spaces['course'])->create(['title' => 'Second lesson', 'position' => 1]);
    Quiz::query()->create(['cuid' => (new Cuid2)->toString(), 'community_id' => $community->id, 'page_id' => $test->quizLesson->id, 'pass_mark' => 100]);
    Storage::fake('local');
    Storage::disk('local')->put('materials/pay-grid.pdf', '%PDF-1.4');
    $test->material = CourseMaterial::query()->create([
        'community_id' => $community->id,
        'space_id' => $test->spaces['course']->id,
        'page_id' => null,
        'title' => 'Pay grid',
        'kind' => KnowiiCourseMaterialKind::File,
        'disk' => 'local',
        'path' => 'materials/pay-grid.pdf',
        'file_name' => 'pay-grid.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 8,
        'position' => 0,
    ]);
    $test->resource = CommunityResource::factory()->create(['space_id' => $test->spaces['resources']->id, 'community_id' => $community->id]);
    $test->resourceComment = Comment::factory()->create([
        'post_id' => null,
        'community_resource_id' => $test->resource->id,
        'community_id' => $community->id,
        'author_id' => $test->insider->id,
    ]);
    $test->event = EventModel::factory()->inSpace($test->spaces['events'])->hostedBy($test->c['owner'])->create(['title' => 'Board meeting']);
    $test->eventComment = Comment::factory()->onEvent($test->event)->create(['author_id' => $test->insider->id]);
    $test->lessonComment = Comment::factory()->onPage($test->lesson)->create(['author_id' => $test->insider->id]);
}

/**
 * A cuid or a slug that names nothing
 */
function hiddenMissingCuid(): string
{
    return (new Cuid2)->toString();
}

const HIDDEN_MISSING_SLUG = 'nothing-has-this-name';

/**
 * The address of an API route of the community of the test
 *
 * @param  array<string, string>  $params
 */
function hiddenApi(string $route, array $params): string
{
    return ApiRoutes::path($route, [ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid, ...$params]);
}

/**
 * The address of a page of a space of the community of the test
 */
function hiddenWeb(string $space, string $rest = ''): string
{
    return '/community/'.test()->c['community']->slug.'/space/'.$space.$rest;
}

/**
 * The kinds of routes under a space: the method, whether it is a page (web) or the API, and the address for each case.
 * The cases: `hidden` (an item that exists, in a space that the reader cannot read), `missing item` (no such item in that
 * space), `missing space` (no such space) and `other` (an item that exists and differs in one fact: no quiz, a marker,
 * another type of space). A case that does not apply to the kind is missing from its list.
 *
 * @return array<string, array{method: string, web: bool, urls: array<string, string>}>
 */
function hiddenKinds(): array
{
    $t = test();
    $s = $t->spaces;
    $missing = hiddenMissingCuid();
    $nowhere = hiddenMissingCuid();
    $space = static fn (string $kind, array $more = []): array => [ApiRoutes::PARAM_SPACE => $s[$kind]->cuid, ...$more];
    $noSpace = static fn (array $more = []): array => [ApiRoutes::PARAM_SPACE => $nowhere, ...$more];
    $api = static fn (string $method, string $route, array $hidden, ?array $missingItem, array $missingSpace, ?array $other = null): array => [
        'method' => $method,
        'web' => false,
        'urls' => array_filter([
            'hidden' => hiddenApi($route, $hidden),
            'missing item' => $missingItem === null ? null : hiddenApi($route, $missingItem),
            'missing space' => hiddenApi($route, $missingSpace),
            'other' => $other === null ? null : hiddenApi($route, $other),
        ]),
    ];
    $web = static fn (string $kind, string $hidden, ?string $missingItem, string $missingSpace, ?string $other = null): array => [
        'method' => 'GET',
        'web' => true,
        'urls' => array_filter([
            'hidden' => hiddenWeb($s[$kind]->slug, $hidden),
            'missing item' => $missingItem === null ? null : hiddenWeb($s[$kind]->slug, $missingItem),
            'missing space' => hiddenWeb(HIDDEN_MISSING_SLUG, $missingSpace),
            'other' => $other,
        ]),
    ];
    $post = [ApiRoutes::PARAM_POST => $t->post->cuid];
    $page = [ApiRoutes::PARAM_PAGE => $t->page->cuid];
    $quiz = [ApiRoutes::PARAM_PAGE => $t->quizLesson->cuid];
    $noQuiz = [ApiRoutes::PARAM_PAGE => $t->lesson->cuid];
    $material = [ApiRoutes::PARAM_MATERIAL => $t->material->cuid];
    $resource = [ApiRoutes::PARAM_RESOURCE => $t->resource->cuid];
    $event = [ApiRoutes::PARAM_EVENT => $t->event->cuid];

    return [
        // The API: the space itself
        'api: read the space' => $api('GET', ApiRoutes::COMMUNITY_SPACE, $space('discussion'), null, $noSpace()),
        'api: change the space' => $api('PATCH', ApiRoutes::COMMUNITY_SPACE, $space('discussion'), null, $noSpace()),
        'api: visit the space' => $api('PUT', ApiRoutes::COMMUNITY_SPACE_VISIT, $space('discussion'), null, $noSpace()),
        // Posts and their comments
        'api: list the posts' => $api('GET', ApiRoutes::COMMUNITY_SPACE_POSTS, $space('discussion'), null, $noSpace()),
        'api: read a post' => $api('GET', ApiRoutes::COMMUNITY_SPACE_POST, $space('discussion', $post), $space('discussion', [ApiRoutes::PARAM_POST => $missing]), $noSpace([ApiRoutes::PARAM_POST => $missing])),
        'api: change a post' => $api('PATCH', ApiRoutes::COMMUNITY_SPACE_POST, $space('discussion', $post), $space('discussion', [ApiRoutes::PARAM_POST => $missing]), $noSpace([ApiRoutes::PARAM_POST => $missing])),
        'api: follow a post' => $api('PUT', ApiRoutes::COMMUNITY_SPACE_POST_FOLLOW, $space('discussion', $post), $space('discussion', [ApiRoutes::PARAM_POST => $missing]), $noSpace([ApiRoutes::PARAM_POST => $missing]), $space('discussion', [ApiRoutes::PARAM_POST => $t->marker->cuid])),
        'api: list the comments of a post' => $api('GET', ApiRoutes::COMMUNITY_SPACE_POST_COMMENTS, $space('discussion', $post), $space('discussion', [ApiRoutes::PARAM_POST => $missing]), $noSpace([ApiRoutes::PARAM_POST => $missing])),
        'api: change a comment of a post' => $api('PATCH', ApiRoutes::COMMUNITY_SPACE_POST_COMMENT, $space('discussion', [...$post, ApiRoutes::PARAM_COMMENT => $t->comment->cuid]), $space('discussion', [...$post, ApiRoutes::PARAM_COMMENT => $missing]), $noSpace([ApiRoutes::PARAM_POST => $missing, ApiRoutes::PARAM_COMMENT => $missing])),
        // Pages, lessons, quizzes and materials
        'api: read a page' => $api('GET', ApiRoutes::COMMUNITY_SPACE_PAGE, $space('pages', $page), $space('pages', [ApiRoutes::PARAM_PAGE => $missing]), $noSpace([ApiRoutes::PARAM_PAGE => $missing])),
        'api: add a page' => $api('POST', ApiRoutes::COMMUNITY_SPACE_PAGES, $space('pages'), null, $noSpace(), $space('discussion')),
        'api: read a quiz' => $api('GET', ApiRoutes::COMMUNITY_SPACE_PAGE_QUIZ, $space('course', $quiz), $space('course', [ApiRoutes::PARAM_PAGE => $missing]), $noSpace([ApiRoutes::PARAM_PAGE => $missing]), $space('course', $noQuiz)),
        'api: delete a quiz' => $api('DELETE', ApiRoutes::COMMUNITY_SPACE_PAGE_QUIZ, $space('course', $quiz), $space('course', [ApiRoutes::PARAM_PAGE => $missing]), $noSpace([ApiRoutes::PARAM_PAGE => $missing]), $space('course', $noQuiz)),
        'api: answer a quiz' => $api('POST', ApiRoutes::COMMUNITY_SPACE_PAGE_QUIZ_ATTEMPTS, $space('course', $quiz), $space('course', [ApiRoutes::PARAM_PAGE => $missing]), $noSpace([ApiRoutes::PARAM_PAGE => $missing]), $space('course', $noQuiz)),
        'api: list the materials' => $api('GET', ApiRoutes::COMMUNITY_SPACE_MATERIALS, $space('course'), null, $noSpace()),
        'api: download a material' => $api('GET', ApiRoutes::COMMUNITY_SPACE_MATERIAL_DOWNLOAD, $space('course', $material), $space('course', [ApiRoutes::PARAM_MATERIAL => $missing]), $noSpace([ApiRoutes::PARAM_MATERIAL => $missing])),
        'api: change a material' => $api('PATCH', ApiRoutes::COMMUNITY_SPACE_MATERIAL, $space('course', $material), $space('course', [ApiRoutes::PARAM_MATERIAL => $missing]), $noSpace([ApiRoutes::PARAM_MATERIAL => $missing])),
        // The comments of a lesson (#1440)
        'api: list the comments of a lesson' => $api('GET', ApiRoutes::COMMUNITY_SPACE_PAGE_COMMENTS, $space('course', $noQuiz), $space('course', [ApiRoutes::PARAM_PAGE => $missing]), $noSpace([ApiRoutes::PARAM_PAGE => $missing]), $space('course', $quiz)),
        'api: comment a lesson' => $api('POST', ApiRoutes::COMMUNITY_SPACE_PAGE_COMMENTS, $space('course', $noQuiz), $space('course', [ApiRoutes::PARAM_PAGE => $missing]), $noSpace([ApiRoutes::PARAM_PAGE => $missing]), $space('course', $quiz)),
        'api: delete a comment of a lesson' => $api('DELETE', ApiRoutes::COMMUNITY_SPACE_PAGE_COMMENT, $space('course', [...$noQuiz, ApiRoutes::PARAM_COMMENT => $t->lessonComment->cuid]), $space('course', [...$noQuiz, ApiRoutes::PARAM_COMMENT => $missing]), $noSpace([ApiRoutes::PARAM_PAGE => $missing, ApiRoutes::PARAM_COMMENT => $missing])),
        'api: turn the comments of a lesson off' => $api('PUT', ApiRoutes::COMMUNITY_SPACE_PAGE_COMMENTS_CLOSED, $space('course', $noQuiz), $space('course', [ApiRoutes::PARAM_PAGE => $missing]), $noSpace([ApiRoutes::PARAM_PAGE => $missing])),
        // Resources
        'api: read a resource' => $api('GET', ApiRoutes::COMMUNITY_SPACE_RESOURCE, $space('resources', $resource), $space('resources', [ApiRoutes::PARAM_RESOURCE => $missing]), $noSpace([ApiRoutes::PARAM_RESOURCE => $missing])),
        'api: list the comments of a resource' => $api('GET', ApiRoutes::COMMUNITY_SPACE_RESOURCE_COMMENTS, $space('resources', $resource), $space('resources', [ApiRoutes::PARAM_RESOURCE => $missing]), $noSpace([ApiRoutes::PARAM_RESOURCE => $missing])),
        'api: delete a comment of a resource' => $api('DELETE', ApiRoutes::COMMUNITY_SPACE_RESOURCE_COMMENT, $space('resources', [...$resource, ApiRoutes::PARAM_RESOURCE_COMMENT => $t->resourceComment->cuid]), $space('resources', [...$resource, ApiRoutes::PARAM_RESOURCE_COMMENT => $missing]), $noSpace([ApiRoutes::PARAM_RESOURCE => $missing, ApiRoutes::PARAM_RESOURCE_COMMENT => $missing])),
        // Events
        'api: read an event' => $api('GET', ApiRoutes::COMMUNITY_SPACE_EVENT, $space('events', $event), $space('events', [ApiRoutes::PARAM_EVENT => $missing]), $noSpace([ApiRoutes::PARAM_EVENT => $missing])),
        'api: list the comments of an event' => $api('GET', ApiRoutes::COMMUNITY_SPACE_EVENT_COMMENTS, $space('events', $event), $space('events', [ApiRoutes::PARAM_EVENT => $missing]), $noSpace([ApiRoutes::PARAM_EVENT => $missing])),
        'api: answer an event' => $api('PUT', ApiRoutes::COMMUNITY_SPACE_EVENT_ANSWER, $space('events', $event), $space('events', [ApiRoutes::PARAM_EVENT => $missing]), $noSpace([ApiRoutes::PARAM_EVENT => $missing])),
        'api: delete a comment of an event' => $api('DELETE', ApiRoutes::COMMUNITY_SPACE_EVENT_COMMENT, $space('events', [...$event, ApiRoutes::PARAM_COMMENT => $t->eventComment->cuid]), $space('events', [...$event, ApiRoutes::PARAM_COMMENT => $missing]), $noSpace([ApiRoutes::PARAM_EVENT => $missing, ApiRoutes::PARAM_COMMENT => $missing])),

        // The pages
        'web: the space' => $web('discussion', '', null, ''),
        'web: a post' => $web('discussion', '/post/'.$t->post->slug, '/post/'.HIDDEN_MISSING_SLUG, '/post/'.$t->post->slug),
        'web: a page' => $web('pages', '/page/'.$t->page->slug, '/page/'.HIDDEN_MISSING_SLUG, '/page/'.$t->page->slug, hiddenWeb($s['discussion']->slug, '/page/'.$t->page->slug)),
        'web: a lesson' => $web('course', '/page/'.$t->lesson->slug, '/page/'.HIDDEN_MISSING_SLUG, '/page/'.$t->lesson->slug),
        'web: a resource' => $web('resources', '/resource/'.$t->resource->slug, '/resource/'.HIDDEN_MISSING_SLUG, '/resource/'.$t->resource->slug, hiddenWeb($s['pages']->slug, '/resource/'.$t->resource->slug)),
        'web: an event' => $web('events', '/event/'.$t->event->slug, '/event/'.HIDDEN_MISSING_SLUG, '/event/'.$t->event->slug, hiddenWeb($s['resources']->slug, '/event/'.$t->event->slug)),
        'web: the form of a new event' => $web('events', '/events/new', null, '/events/new', hiddenWeb($s['discussion']->slug, '/events/new')),
        'web: the form of an event' => $web('events', '/event/'.$t->event->slug.'/edit', '/event/'.HIDDEN_MISSING_SLUG.'/edit', '/event/'.$t->event->slug.'/edit'),
        // The lock screen editor (#1421, ADR 0082): a page of every type of space
        'web: the form of the lock screen' => $web('discussion', '/lock-screen', null, '/lock-screen', hiddenWeb($s['course']->slug, '/lock-screen')),
    ];
}

const HIDDEN_KIND_NAMES = [
    'api: read the space', 'api: change the space', 'api: visit the space', 'api: list the posts', 'api: read a post',
    'api: change a post', 'api: follow a post', 'api: list the comments of a post', 'api: change a comment of a post',
    'api: read a page', 'api: add a page', 'api: read a quiz', 'api: delete a quiz', 'api: answer a quiz',
    'api: list the materials', 'api: download a material', 'api: change a material',
    'api: list the comments of a lesson', 'api: comment a lesson', 'api: delete a comment of a lesson',
    'api: turn the comments of a lesson off', 'api: read a resource',
    'api: list the comments of a resource', 'api: delete a comment of a resource', 'api: read an event',
    'api: list the comments of an event', 'api: answer an event', 'api: delete a comment of an event', 'web: the space',
    'web: a post', 'web: a page', 'web: a lesson', 'web: a resource', 'web: an event', 'web: the form of a new event',
    'web: the form of an event', 'web: the form of the lock screen',
];

/**
 * The readers of the matrix: who sends the request, and whether it asks for JSON
 *
 * @return array<string, array{user: string|null, json: bool}>
 */
function hiddenReaders(): array
{
    return [
        'a visitor' => ['user' => null, 'json' => false],
        'a visitor who asks for JSON' => ['user' => null, 'json' => true],
        'a person who is not a member' => ['user' => 'outsider', 'json' => false],
        'a person who is not a member who asks for JSON' => ['user' => 'outsider', 'json' => true],
        'a member outside the groups' => ['user' => 'member', 'json' => false],
        'a member outside the groups who asks for JSON' => ['user' => 'member', 'json' => true],
    ];
}

/**
 * The readers of each file of the matrix: together they are every reader of hiddenReaders(), each in one file (a test of
 * HiddenSpacesAnswerAsMissingTest checks it)
 */
const HIDDEN_READER_GROUPS = [
    'visitors' => ['a visitor', 'a visitor who asks for JSON'],
    'non members' => ['a person who is not a member', 'a person who is not a member who asks for JSON'],
    'members outside the groups' => ['a member outside the groups', 'a member outside the groups who asks for JSON'],
];

/**
 * One request of a reader, in a new browser. A request of the API always sends a JSON body; without JSON it accepts
 * anything (`*\/*`), as curl does
 */
function hiddenAsk(?User $user, string $method, string $url, bool $json, bool $web): TestResponse
{
    newBrowser();
    if ($user !== null) {
        test()->actingAs(User::query()->findOrFail($user->id));
    }

    if (! $web) {
        return test()->call($method, $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => $json ? 'application/json' : '*/*'], '{}');
    }

    return $json ? test()->json($method, $url) : test()->call($method, $url);
}

/**
 * What an answer tells: the status, the address of a redirect, and the body (the JSON, or the Inertia page without the
 * address of the request). The plain error page of the test environment is compared by its status
 *
 * @return array{status: int, location: string|null, body: mixed}
 */
function hiddenAnswer(TestResponse $response): array
{
    $content = (string) $response->getContent();
    $body = json_decode($content, true);
    if (! is_array($body)) {
        try {
            $body = $response->inertiaPage();
            unset($body['url'], $body['props']['ziggy']['location']);
        } catch (Throwable) {
            $body = null;
        }
    }

    return ['status' => $response->getStatusCode(), 'location' => $response->headers->get('Location'), 'body' => $body];
}

/**
 * One cell of the matrix: a reader who cannot read a space asks for every case of one kind of route, and gets the answer
 * of a space or an item that does not exist (rule 1), or as a member the same refusal for every case (rule 2)
 */
function hiddenReaderGetsTheAnswerOfMissing(string $reader, string $kind): void
{
    $who = hiddenReaders()[$reader];
    $route = hiddenKinds()[$kind];
    $user = $who['user'] === null ? null : test()->c[$who['user']];

    $answers = [];
    foreach ($route['urls'] as $case => $url) {
        $answers[$case] = hiddenAnswer(hiddenAsk($user, $route['method'], $url, $who['json'], $route['web']));
    }

    if ($who['user'] === 'member') {
        // Rule 2: the member may learn that the space exists, and nothing of what is in it
        expect($answers['hidden']['status'])->toBe(403, "{$kind}: the refusal of the space");
        foreach (array_diff_key($answers, ['missing space' => true]) as $case => $answer) {
            expect($answer['status'])->toBe(403, "{$kind}, {$case}: the same refusal as for the item that exists");
        }

        return;
    }

    // Rule 1: a visitor and a person who is not a member never learn that the space or the item exists
    expect($answers['hidden']['status'])->not->toBe(200, "{$kind}: the reader does not read it");
    foreach ($answers as $case => $answer) {
        expect($answer)->toBe($answers['hidden'], "{$kind}, {$case}: the same answer as for the item that exists");
    }
}

/*
|--------------------------------------------------------------------------
| The free previews (#1881, ADR 0086)
|--------------------------------------------------------------------------
*/

/**
 * A course and a pages space for the access group "Staff", each with things that a member without access reads (free) and
 * others whose words nobody else may learn: each of these holds the word PREVIEW_SECRET. `insider` is in the group, `member`
 * is not. The course: a section, a free lesson with a file and a link, a closed lesson with a file and a quiz, a second free
 * lesson, a closed one. The course is shown locked, the pages space is hidden
 */
const PREVIEW_SECRET = 'walrus';

function freePreviewSetUp(TestCase $test): void
{
    $test->c = communityWithMembers();
    $test->community = $community = $test->c['community'];
    $test->group = SpaceGroup::factory()->create(['community_id' => $community->id, 'name' => 'Write']);
    $test->staff = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Staff']);
    $test->insider = User::factory()->withUserProfile()->create();
    $community->users()->attach($test->insider, ['role' => 'member']);
    $test->staff->members()->attach($test->insider);

    $closed = ['visibility' => KnowiiSpaceVisibility::Groups, 'description' => 'About the '.PREVIEW_SECRET];
    $test->course = Space::factory()->inGroup($test->group)->create([...$closed, 'type' => KnowiiSpaceType::Course, 'name' => 'Writing course', 'show_locked' => true, 'position' => 0]);
    $test->desk = Space::factory()->inGroup($test->group)->create([...$closed, 'type' => KnowiiSpaceType::Pages, 'name' => 'Editors desk', 'position' => 1]);
    $test->course->accessGroups()->attach($test->staff);
    $test->desk->accessGroups()->attach($test->staff);

    $secret = static fn (string $what): array => ['title' => $what.' '.PREVIEW_SECRET, 'body' => 'Text of the '.PREVIEW_SECRET];
    $in = static fn (Space $space, int $position, array $more): Page => Page::factory()->inSpace($space)->create(['position' => $position, 'author_id' => $test->c['owner']->id, ...$more]);
    $test->section = $in($test->course, 0, ['kind' => KnowiiPageKind::Section, 'title' => 'Section '.PREVIEW_SECRET, 'body' => '', 'body_html' => '']);
    $test->lesson = $in($test->course, 1, ['title' => 'What a text is for', 'body' => 'One **reader**.', 'video_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'free_preview' => true]);
    $test->closed = $in($test->course, 2, $secret('The outline'));
    $test->second = $in($test->course, 3, ['title' => 'Cut one third', 'body' => 'Read it aloud.', 'free_preview' => true]);
    $test->last = $in($test->course, 4, $secret('The title'));
    $test->page = $in($test->desk, 0, ['title' => 'How we edit a text', 'body' => 'One question.', 'free_preview' => true]);
    $test->closedPage = $in($test->desk, 1, $secret('Words'));
    Quiz::query()->create(['community_id' => $community->id, 'page_id' => $test->closed->id, 'pass_mark' => 100]);

    Storage::fake('local');
    $material = static function (?Page $page, string $title, array $more = []) use ($test, $community): CourseMaterial {
        $path = 'materials/'.(new Cuid2)->toString().'.pdf';
        Storage::disk('local')->put($path, 'the file of '.$title);

        return CourseMaterial::query()->create([
            'community_id' => $community->id, 'space_id' => $test->course->id, 'page_id' => $page?->id, 'title' => $title, 'position' => 0,
            'kind' => KnowiiCourseMaterialKind::File, 'disk' => 'local', 'path' => $path, 'file_name' => strtolower(str_replace(' ', '-', $title)).'.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 8, ...$more,
        ]);
    };
    $test->file = $material($test->lesson, 'Three lines');
    $test->link = $material($test->lesson, 'A letter', ['position' => 1, 'kind' => KnowiiCourseMaterialKind::Link, 'url' => 'https://example.com/letter', 'disk' => null, 'path' => null, 'file_name' => null, 'mime_type' => null, 'size_bytes' => null]);
    $test->otherFiles = [
        'another lesson' => $material($test->closed, 'Other '.PREVIEW_SECRET),
        'another free lesson' => $material($test->second, 'Second list'),
        'the section' => $material($test->section, 'Section '.PREVIEW_SECRET),
        'the course' => $material(null, 'Course '.PREVIEW_SECRET),
    ];
}

/**
 * A request of one person in a new browser: the API for an address of the API, else a visit of a page as a link of the
 * application asks for it
 *
 * @param  array<string, mixed>  $input
 * @param  array<string, string>  $headers
 */
function previewAsk(?User $user, string $method, string $url, array $input = [], array $headers = []): TestResponse
{
    newBrowser();
    if ($user !== null) {
        test()->actingAs(User::query()->findOrFail($user->id));
    }
    if (str_starts_with(ltrim($url, '/'), ApiRoutes::BASE_PATH)) {
        return test()->json($method, $url, $input, $headers);
    }

    return test()->call($method, $url, server: array_combine(
        array_map(static fn (string $name): string => 'HTTP_'.strtoupper(str_replace('-', '_', $name)), $names = array_keys($all = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), ...$headers])),
        array_map(static fn (string $name): string => $all[$name], $names),
    ));
}

/**
 * The address of the page of a lesson
 *
 * @param  array<string, string>  $query
 */
function previewUrl(Page $page, array $query = []): string
{
    return route('pages.show', ['communitySlug' => $page->space->community->slug, 'spaceSlug' => $page->space->slug, 'pageSlug' => $page->slug, ...$query]);
}

/**
 * The address of a free preview in the API, and of what is under it
 */
function previewPath(Page $page, string $rest = ''): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_FREE_PREVIEW, [ApiRoutes::PARAM_COMMUNITY => $page->community->cuid, ApiRoutes::PARAM_PREVIEW_PAGE => $page->cuid]).$rest;
}

/**
 * The address of the mark of a page
 */
function previewMarkPath(Page $page): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_PAGE_FREE_PREVIEW, [ApiRoutes::PARAM_COMMUNITY => $page->community->cuid, ApiRoutes::PARAM_SPACE => $page->space->cuid, ApiRoutes::PARAM_PAGE => $page->cuid]);
}

/**
 * An instance with plans (#1910), from small to large: acorn (no feature, and no private community), birch (programs), oak (programs,
 * live rooms, private communities) and forest (everything). Without a call of this, a test has an instance without plans
 *
 * @param  list<array{community: string, reason: string, until: string|null}>  $exempt
 */
function plansConfigured(array $exempt = []): void
{
    config()->set('plans', [...PlansFile::settings(base_path('tests/Fixtures/plans/plans.json'), '', null), 'exempt' => $exempt]);
}

/**
 * An instance with live rooms, and a media server in memory (#1931)
 */
function roomsConfigured(): FakeMediaServer
{
    config()->set('rooms', ['url' => 'wss://rooms.example.com', 'api_url' => 'http://livekit:7880', 'api_key' => 'knowii', 'api_secret' => str_repeat('a1B2', 16), 'max_people' => 12, 'max_cameras' => 12, 'max_minutes' => 240, 'max_sessions' => 1, 'max_booked' => 30]);
    $server = new FakeMediaServer;
    app()->instance(MediaServer::class, $server);

    return $server;
}

/**
 * An instance that records its live rooms (#1939), with a recorder in memory in the rooms of the media server, and a film maker in memory. The
 * storage of the files is a false one
 */
function recorderConfigured(FakeMediaServer $media): FakeRecorder
{
    config()->set('recorder', ['url' => 'http://recorder:8090', 'secret' => str_repeat('c3D4', 16), 'min_free_gb' => 5]);
    config()->set('films', ['url' => 'http://films:8091', 'secret' => str_repeat('e5F6', 16)]);
    Storage::fake('media-work');
    Storage::fake('media-films');
    app()->instance(FilmMaker::class, new FakeFilmMaker);
    $recorder = new FakeRecorder($media);
    app()->instance(Recorder::class, $recorder);

    return $recorder;
}

/**
 * An open room with these people in it, on an instance with a recorder: `$this->recorder`, in memory
 */
function recordingSetUp(TestCase $test, string ...$people): RoomSession
{
    roomsSetUp($test);
    $test->recorder = recorderConfigured($test->media);
    // The name of the place of each person, and the number of their last answer
    $test->places = new ArrayObject;
    $test->numbers = new ArrayObject;
    $session = roomOpen();
    foreach ($people as $person) {
        recordingEnter($person);
    }

    return $session;
}

/**
 * This person goes in, with an answer about the recording or without one. The answer is the name of the place
 */
function recordingEnter(string $reader, ?bool $isYes = null, bool $isAgain = false): string
{
    $place = roomCall('POST', '/place', $reader, [
        ...($isYes === null ? [] : ['recorded' => $isYes, 'notice_version' => RecordingNotice::version()]),
        ...($isAgain ? ['again' => true, 'device' => 'one'] : ['device' => 'one']),
    ])->assertCreated();
    expect(test()->media->join($place->json('data.token')))->toBe(101);
    test()->places[$reader] = $place->json('data.id');
    test()->numbers[$reader] = 0;

    return $place->json('data.id');
}

/**
 * This person answers at the door of another device, and does not go in
 */
function recordingDoor(string $reader, bool $isYes, string $device = 'two'): TestResponse
{
    return roomCall('POST', '/place', $reader, ['device' => $device, 'recorded' => $isYes, 'notice_version' => RecordingNotice::version()])->assertCreated();
}

/**
 * This person says yes or no in the room
 *
 * @param  array<string, mixed>  $more
 */
function recordingAnswer(string $reader, bool $isYes, array $more = []): TestResponse
{
    return roomCall('PUT', '/answer', $reader, [
        'recorded' => $isYes,
        'place' => test()->places[$reader],
        'number' => test()->numbers[$reader] = test()->numbers[$reader] + 1,
        ...($isYes ? ['notice_version' => RecordingNotice::version()] : []),
        ...$more,
    ]);
}

/**
 * The host starts to record, and the countdown passes
 */
function recordingRuns(string $by = 'host'): Recording
{
    roomCall('POST', '/recording', $by)->assertCreated()->assertJsonPath('data.recording.state', 'starting');
    test()->travel(Recordings::COUNTDOWN_SECONDS)->seconds();
    Recordings::advance(Recording::query()->active()->sole());

    return Recording::query()->active()->sole();
}

/**
 * Whom the recorder may store now, by the names of `$this->c`
 *
 * @return list<string>
 */
function recordedPeople(): array
{
    $names = array_map(static fn (string $cuid): string => (string) array_find_key(test()->c, static fn ($account): bool => $account->cuid === $cuid), test()->recorder->allowed(Recording::query()->latest('id')->firstOrFail()->cuid));
    sort($names);

    return $names;
}

/**
 * The files of a recording, as the recorder writes them: one for each person and list, with its number in the name
 *
 * @param  list<array{0: string, 1: int, 2?: int}>  $files  The name in `$this->c`, the number of the list that allowed the track, and the bytes
 */
function recordingFiles(Recording $recording, array $files): void
{
    $disk = Storage::disk(RecordingList::DISK);
    $folder = RecordingList::FOLDER.'/'.$recording->cuid.'/';
    $lines = [['type' => 'start', 'version' => 1, 'recording' => $recording->cuid, 'started_at' => '2026-11-10T09:00:00.250Z']];
    foreach ($files as $at => $file) {
        [$person, $list, $bytes] = [...$file, 100];
        $track = 't'.($at + 1);
        $lines[] = ['type' => 'track', 'track' => $track, 'person' => test()->c[$person]->cuid, 'kind' => 'microphone', 'list' => $list, 'at' => 100];
        $lines[] = ['type' => 'file', 'file' => "{$track}-1.mkv", 'track' => $track, 'codec' => 'opus', 'from' => 100];
        $lines[] = ['type' => 'off', 'track' => $track, 'at' => 300];
        $lines[] = ['type' => 'on', 'track' => $track, 'at' => 400];
        $lines[] = ['type' => 'file_end', 'file' => "{$track}-1.mkv", 'from' => 100, 'to' => 9000, 'bytes' => $bytes];
        $disk->put("{$folder}{$track}-1.mkv", str_repeat('x', $bytes));
    }
    $lines[] = ['type' => 'speaking', 'at' => 500, 'people' => array_values(array_unique(array_map(static fn (array $file): string => test()->c[$file[0]]->cuid, $files)))];
    $lines[] = ['type' => 'stored', 'at' => 8000, 'files' => array_map(static fn (int $at): array => ['file' => 't'.($at + 1).'-1.mkv', 'to' => 8000, 'bytes' => 90], array_keys($files))];
    $lines[] = ['type' => 'stop', 'at' => 10_000, 'why' => 'asked'];
    $disk->put($folder.RecordingList::NAME, implode('', array_map(static fn (array $line): string => json_encode($line, JSON_THROW_ON_ERROR)."\n", $lines)));
}

/**
 * A recorded session of an event that is over, with checked files of these people: ten seconds, and each of them said yes
 */
function recordedSession(EventModel $event, string ...$people): Recording
{
    $recording = Recording::factory()->ended()->create(['room_session_id' => RoomSession::factory()->of($event)->ended()->create()->id]);
    foreach ($people as $person) {
        RecordingPerson::query()->forceCreate(['community_id' => $recording->community_id, 'recording_id' => $recording->id, 'user_id' => test()->c[$person]->id, 'agreed_at' => now(), 'notice_version' => 'v1', 'first_list' => 1, 'last_list' => 3]);
    }
    recordingFiles($recording, array_map(static fn (string $person): array => [$person, 1], $people));
    RecordingParts::check($recording);

    return $recording->refresh();
}

/**
 * The disk of the server has so much room, whatever this machine has
 */
function serverHas(int $gigabytes): void
{
    test()->partialMock(MediaDisk::class, static fn ($disk) => $disk->shouldReceive('freeBytes')->andReturn($gigabytes * ByteSizes::GB));
}

/**
 * An event with a recorded session, on an instance with a film maker in memory: `$this->films`
 */
function filmsSetUp(TestCase $test, string ...$people): Recording
{
    roomsSetUp($test);
    $test->recorder = recorderConfigured($test->media);
    $test->films = app(FilmMaker::class);
    serverHas(90);

    return recordedSession($test->event, ...$people);
}

/**
 * What everybody in the room reads about the recording: its state, or null
 */
function recordingMark(): ?string
{
    return json_decode(test()->media->rooms()[0]->mark)?->recording->state;
}

/**
 * A community with an event in a live room, that starts in half an hour (#1931): `$this->c` with the roles of communityWithMembers(),
 * `host` (whose role is member) and `other` (a member), `$this->space`, `$this->event` and `$this->media`, the media server in memory
 */
function roomsSetUp(TestCase $test): void
{
    $test->travelTo(CarbonImmutable::parse('2026-11-10T09:00:00Z'));
    $test->media = roomsConfigured();
    $test->c = communityWithMembers();
    foreach (['host', 'other'] as $member) {
        $test->c[$member] = User::factory()->withUserProfile()->create();
        $test->c['community']->users()->attach($test->c[$member], ['role' => KnowiiCommunityMemberRole::Member]);
    }
    $test->group = SpaceGroup::factory()->create(['community_id' => $test->c['community']->id]);
    $test->space = Space::factory()->inGroup($test->group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Members]);
    $test->event = EventModel::factory()->inSpace($test->space)->hostedBy($test->c['host'])->withRoom()->create(['starts_at' => now()->addMinutes(30), 'ends_at' => now()->addMinutes(90)]);
}

/**
 * A call of the live room of the event: `''`, `/sessions`, `/end`, `/place` or `/people/{cuid}`
 *
 * @param  array<string, bool|int|string>  $input
 */
function roomCall(string $method, string $path, User|string|null $reader, array $input = [], ?EventModel $event = null): TestResponse
{
    app('auth')->forgetGuards();
    if ($reader !== null) {
        test()->actingAs(User::query()->findOrFail($reader instanceof User ? $reader->id : test()->c[$reader]->id), 'web');
    }
    $event ??= test()->event;

    return test()->json($method, '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM, [
        ApiRoutes::PARAM_COMMUNITY => $event->community->cuid, ApiRoutes::PARAM_SPACE => $event->space->cuid, ApiRoutes::PARAM_EVENT => $event->cuid,
    ]).$path, $input);
}

/**
 * The host opens the room
 */
function roomOpen(?EventModel $event = null): RoomSession
{
    $event ??= test()->event;
    roomCall('POST', '/sessions', $event->host, event: $event)->assertCreated();

    return RoomSession::query()->open()->where('event_id', $event->id)->sole();
}

/**
 * This person takes a place and goes in the room. The answer is the place, for a second try with it
 */
function roomEnter(User|string $reader, ?EventModel $event = null): string
{
    $place = roomCall('POST', '/place', $reader, event: $event)->assertCreated()->json('data.token');
    expect(test()->media->join($place))->toBe(101);

    return $place;
}

/**
 * A round of small groups that is open for ten minutes: these people of `$this->c` in each group
 *
 * @param  list<string>  ...$groups
 */
function roomGroups(RoomSession $session, array ...$groups): RoomRound
{
    $round = RoomRound::query()->create(['community_id' => $session->community_id, 'room_session_id' => $session->id, 'closes_at' => now()->addMinutes(10)]);
    foreach ($groups as $at => $people) {
        $group = $round->groups()->create(['community_id' => $session->community_id, 'position' => $at + 1, 'room_name' => RoomSessions::newName()]);
        test()->media->makeRoom($group->room_name, 100);
        foreach ($people as $person) {
            $group->people()->attach(test()->c[$person], ['cuid' => (string) new Cuid2, 'community_id' => $session->community_id, 'room_round_id' => $round->id]);
        }
    }

    return $round;
}

/**
 * This person, on one device, takes a place in the session (null) or in this group, and goes in. The answer is the place
 *
 * @param  array<string, bool|string>  $more
 */
function roomGoTo(string $person, ?int $group, array $more = []): string
{
    $id = $group === null ? null : RoomGroup::query()->where('position', $group)->latest('id')->firstOrFail()->cuid;
    $place = roomCall('POST', '/place', $person, ['device' => $person, 'group' => $id, ...$more])->assertCreated()->assertJsonPath('data.group.number', $group)->json('data.token');
    expect(test()->media->join($place))->toBe(101);

    return $place;
}

/** @return list<int> The rooms of the open session in which this person is: 0 is its own one, 1 is the first small group */
function roomsWith(string $person): array
{
    $rooms = [...RoomSession::query()->open()->pluck('room_name')->mapWithKeys(static fn (string $name): array => [$name => 0]), ...RoomGroup::query()->pluck('position', 'room_name')];

    return array_values(array_filter($rooms, static fn (int $at, string $room): bool => in_array(test()->c[$person]->cuid, array_column(test()->media->peopleIn($room) ?? [], 'identity'), true), ARRAY_FILTER_USE_BOTH));
}

/**
 * Who is in the open room of the event, by the names of `$this->c`
 *
 * @return list<string>
 */
function roomPeople(?EventModel $event = null): array
{
    $session = RoomSession::query()->open()->where('event_id', ($event ?? test()->event)->id)->first();
    if ($session === null) {
        return [];
    }
    $names = [];
    foreach (test()->media->people($session->room_name) as $person) {
        $names[] = (string) array_find_key(test()->c, static fn (User|Community $account): bool => $account->cuid === $person->identity);
    }
    sort($names);

    return $names;
}

/*
|--------------------------------------------------------------------------
| The comments of a lesson (#1440, ADR 0097)
|--------------------------------------------------------------------------
*/

/**
 * Words of a comment that a person who may not read it never gets, in any answer
 */
const LESSON_COMMENT_SECRET = 'pelican';

/**
 * A course for the members with a lesson, a lesson with a graded quiz and a section, a pages space with its comments on, and a
 * public course. The author of the lessons is the admin
 */
function lessonCommentsSetUp(TestCase $test): void
{
    $test->c = communityWithMembers();
    $test->group = SpaceGroup::factory()->create(['community_id' => $test->c['community']->id]);
    $space = static fn (KnowiiSpaceType $type, KnowiiSpaceVisibility $visibility, string $name, array $more = []): Space => Space::factory()->inGroup($test->group)->create(['type' => $type, 'visibility' => $visibility, 'name' => $name, 'posting_policy' => KnowiiSpacePostingPolicy::Moderators, ...$more]);
    $test->spaces = [
        'course' => $space(KnowiiSpaceType::Course, KnowiiSpaceVisibility::Members, 'Writing course'),
        'pages' => $space(KnowiiSpaceType::Pages, KnowiiSpaceVisibility::Members, 'Handbook', ['comments_enabled' => true]),
        'public' => $space(KnowiiSpaceType::Course, KnowiiSpaceVisibility::Public, 'Open course'),
    ];
    $in = static fn (string $space, string $title, array $more = []): Page => Page::factory()->inSpace($test->spaces[$space])->create(['title' => $title, 'author_id' => $test->c['admin']->id, ...$more]);
    $test->lesson = $in('course', 'Write a title');
    $test->quizLesson = $in('course', 'Link your notes', ['position' => 1]);
    $test->section = $in('course', 'Week two', ['position' => 2, 'kind' => KnowiiPageKind::Section, 'body' => '', 'body_html' => '']);
    $test->page = $in('pages', 'The house rules');
    $test->publicLesson = $in('public', 'What a note is');
    $test->publicQuizLesson = $in('public', 'Two notes', ['position' => 1]);
    lessonQuiz($test->quizLesson);
    lessonQuiz($test->publicQuizLesson);
}

function lessonQuiz(Page $page, int $passMark = 80): Quiz
{
    return Quiz::query()->create(['community_id' => $page->community_id, 'page_id' => $page->id, 'pass_mark' => $passMark]);
}

/**
 * A first attempt that did not pass: it opens the comments all the same
 */
function lessonQuizAnswered(Page $page, User $user): QuizResult
{
    return QuizResult::query()->create(['community_id' => $page->community_id, 'user_id' => $user->id, 'quiz_id' => Quiz::query()->where('page_id', $page->id)->firstOrFail()->id, 'best_score' => 0, 'last_score' => 0, 'last_answers' => [], 'attempts' => 1]);
}

/**
 * The address of the comments of a lesson, of one comment, or of what is under it
 */
function lessonCommentsPath(Page $page, ?Comment $comment = null, string $rest = ''): string
{
    return ApiRoutes::path($comment === null ? ApiRoutes::COMMUNITY_SPACE_PAGE_COMMENTS : ApiRoutes::COMMUNITY_SPACE_PAGE_COMMENT, array_filter([
        ApiRoutes::PARAM_COMMUNITY => $page->community->cuid,
        ApiRoutes::PARAM_SPACE => $page->space->cuid,
        ApiRoutes::PARAM_PAGE => $page->cuid,
        ApiRoutes::PARAM_COMMENT => $comment?->cuid,
    ])).$rest;
}

/**
 * A comment through the action, by an account as the database holds it now
 */
function lessonComment(User $author, Page $page, string $body = 'A question', ?Comment $parent = null): Comment
{
    return app(CreatesComments::class)->create(User::query()->findOrFail($author->id), Page::query()->findOrFail($page->id), ['body' => $body, 'parent_cuid' => $parent?->cuid]);
}

/*
|--------------------------------------------------------------------------
| The search of a community (#123, ADR 0099)
|--------------------------------------------------------------------------
*/

/**
 * One question to the API, by an account as the database holds it now. No answer waits for its step of 100 ms in a test that fakes Sleep
 *
 * @param  array<string, mixed>  $more  Other parameters of the address
 */
function searchAsk(?User $reader, KnowiiSearchKind $kind, string $question, array $more = [], ?Community $in = null): TestResponse
{
    $route = match ($kind) {
        KnowiiSearchKind::Post => ApiRoutes::COMMUNITY_SEARCH_POSTS,
        KnowiiSearchKind::Page => ApiRoutes::COMMUNITY_SEARCH_PAGES,
        KnowiiSearchKind::Comment => ApiRoutes::COMMUNITY_SEARCH_COMMENTS,
    };

    return previewAsk($reader, 'GET', ApiRoutes::path($route, [ApiRoutes::PARAM_COMMUNITY => ($in ?? test()->c['community'])->cuid]).'?'.http_build_query(['query' => $question, ...$more]));
}

/**
 * The cuids of every result of a question, page by page, with the check that the number of the answer is the one of the list
 *
 * @return list<string>
 */
function searchFindsAll(User $reader, KnowiiSearchKind $kind, string $question, ?Community $in = null): array
{
    $found = [];
    $offset = 0;
    do {
        $answer = searchAsk($reader, $kind, $question, ['limit' => 50, 'offset' => $offset], $in)->assertOk();
        array_push($found, ...array_column($answer->json('data'), 'cuid'));
        $offset = $answer->json('metadata.pagination.nextOffset');
    } while ($offset !== null);
    expect($answer->json('metadata.pagination.totalCount'))->toBe(count($found));

    return $found;
}

/**
 * The words of an extract or of a title, with [ ] around the ones that match
 *
 * @param  list<array{text: string, match: bool}>  $parts
 */
function searchWords(array $parts): string
{
    return implode('', array_map(static fn (array $part): string => $part['match'] ? '['.$part['text'].']' : $part['text'], $parts));
}

/**
 * What a place says when a delete takes one path there (#1943). Null: it is gone for sure
 */
function placeTake(string $place, string $path): ?string
{
    return FilePlaces::take($place, [$path])[$path];
}
