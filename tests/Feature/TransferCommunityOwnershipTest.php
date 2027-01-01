<?php

use App\Actions\Communities\TransferCommunityOwnership;
use App\ApiRoutes;
use App\Constants;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Enums\KnowiiApiResponseType;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiNotificationKind;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Exceptions\ConflictException;
use App\Mail\CommunityOwnershipTransferred;
use App\Mail\OwnershipAnswered;
use App\Mail\OwnershipAsked;
use App\Mail\OwnershipQuestionSent;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\MemberTag;
use App\Models\Notification;
use App\Models\OwnershipOffer;
use App\Models\User;
use App\Support\AccountDeletion;
use App\Support\CommunityRoles;
use App\Support\MemberTagAssignments;
use App\Support\NotificationMailGate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Sanctum\Sanctum;
use PragmaRX\Google2FA\Google2FA;

/*
 * A community gets another owner (#1339, #1910, ADR 0035): the owner asks a member, with the password and the code, and the member says
 * yes. The rules of the question itself are in OwnershipOfferTest.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    Event::fake([CommunityMembersChanged::class]);
    Mail::fake();
});

function ownershipPath(Community $community): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_OWNERSHIP_OFFER, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]);
}

/**
 * The body of the question: the factory password of every test user is "password".
 *
 * @return array{member: string, password: string}
 */
function ownershipBody(User $member, string $password = 'password'): array
{
    return ['member' => $member->cuid, 'password' => $password];
}

/**
 * The owner asks this member, who says yes: the answer to the yes. Each of the two with a new browser
 *
 * @param  array<string, mixed>  $more  More of the question
 */
function ownershipGiven(User $owner, Community $community, User $member, array $more = []): TestResponse
{
    newBrowser();
    test()->actingAs(reloadedUser($owner))->postJson(ownershipPath($community), [...ownershipBody($member), ...$more])->assertCreated();
    expect($community->fresh()->owner_id)->toBe($owner->id);
    newBrowser();

    return test()->actingAs(reloadedUser($member))->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_OWNERSHIP_OFFER_ACCEPTANCE, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]), questionOf($community));
}

function reloadedUser(User $user): User
{
    // actingAs() keeps the model in memory, with its cached communities
    return User::query()->findOrFail($user->id);
}

test('the owner gives the community to an admin and becomes an admin (#1339)', function () {
    $community = $this->c['community'];
    $owner = $this->c['owner'];
    $admin = $this->c['admin'];

    ownershipGiven($owner, $community, $admin)
        ->assertOk()
        ->assertJsonPath('type', KnowiiApiResponseType::Success->value)
        ->assertJsonPath('data.cuid', $community->cuid)
        ->assertJsonPath('data.member_count', 4)
        ->assertJsonMissingPath('data.owner_id');

    $community->refresh();
    expect($community->owner_id)->toBe($admin->id);
    // The owner is never a row of the member table
    expect($community->getMemberById($admin->id))->toBeNull();
    expect($community->getMemberById($owner->id)?->role)->toBe(KnowiiCommunityMemberRole::Admin);
    expect(CommunityRoles::roleName(reloadedUser($admin), $community))->toBe('owner');
    expect(CommunityRoles::roleName(reloadedUser($owner), $community))->toBe('admin');
    // Nobody joined or left: the owner, the former owner, the moderator and the member
    expect($community->users()->count())->toBe(3);

    Mail::assertQueued(CommunityOwnershipTransferred::class, fn (CommunityOwnershipTransferred $mail) => $mail->reader->is($admin)
        && $mail->formerOwner->is($owner)
        && $mail->formerOwnerRole === KnowiiCommunityMemberRole::Admin
        && $mail->community->is($community));
    // The owner before reads the answer, and what they are now
    Mail::assertQueued(OwnershipAnswered::class, fn (OwnershipAnswered $mail) => $mail->reader->is($owner) && $mail->member->is($admin) && $mail->role === KnowiiCommunityMemberRole::Admin);
    Mail::assertQueued(OwnershipAsked::class, 1);
    Mail::assertQueued(OwnershipQuestionSent::class, 1);
    Mail::assertQueuedCount(4);
    Event::assertDispatched(CommunityMembersChanged::class, fn (CommunityMembersChanged $event) => $event->communityCuid === $community->cuid);
});

test('after a deadlock the transfer runs again, and changes the owner and both memberships (#1824)', function (string $statement) {
    withoutTestTransaction(function () use ($statement): void {
        $c = communityWithMembers();
        $yes = transferAsked($c['owner'], $c['community'], $c['admin']);
        $ended = deadlockOnce($statement);

        $given = $yes();

        $stored = Community::query()->findOrFail($c['community']->id);
        expect($ended)->toHaveCount(1)
            ->and($stored->owner_id)->toBe($c['admin']->id)
            ->and($given->owner_id)->toBe($c['admin']->id)
            // The question is over, and the new owner has one line about it
            ->and(OwnershipOffer::query()->where('ends_at', '>', now())->exists())->toBeFalse()
            ->and(Notification::query()->sole()->only(['user_id', 'kind']))->toBe(['user_id' => $c['admin']->id, 'kind' => KnowiiNotificationKind::OwnershipReceived])
            ->and($stored->users()->whereKey($c['admin']->id)->exists())->toBeFalse()
            ->and($stored->getMemberById($c['owner']->id)?->role)->toBe(KnowiiCommunityMemberRole::Admin);
        Mail::assertQueued(CommunityOwnershipTransferred::class, 1);
        Event::assertDispatchedTimes(CommunityMembersChanged::class, 1);
    });
})->with([
    'before the change of the owner' => ['delete from "community_members"'],
    // The owner was changed in the attempt that is undone
    'after the change of the owner' => ['insert into "community_members"'],
]);

test('each attempt of the transfer reads the question, the owner and the new owner again under the lock (#1824)', function (int $attempt, string $change) {
    withoutTestTransaction(function () use ($attempt, $change): void {
        $c = communityWithMembers();
        $yes = transferAsked($c['owner'], $c['community'], $c['admin']);
        Mail::fake();
        if ($attempt === 2) {
            deadlockOnce('insert into "community_members"');
        }
        // Another request that ended just before the lock of this attempt
        $locks = 0;
        DB::beforeExecuting(function (string $query) use (&$locks, $attempt, $change, $c): void {
            if (preg_match('/^select .* from "communities" .* for no key update$/', $query) !== 1 || ++$locks !== $attempt) {
                return;
            }
            $membership = DB::table('community_members')->where('community_id', $c['community']->id)->where('user_id', $c['admin']->id);
            match ($change) {
                'another owner' => DB::table('communities')->where('id', $c['community']->id)->update(['owner_id' => $c['outsider']->id]),
                'removed' => $membership->delete(),
                'taken back' => DB::table('ownership_offers')->delete(),
                'ended' => DB::table('ownership_offers')->update(['ends_at' => now()]),
            };
        });

        expect($yes)->toThrow(ConflictException::class, TransferCommunityOwnership::OVER);

        expect($locks)->toBe($attempt)
            ->and($c['community']->fresh()->owner_id)->toBe($c['owner']->id);
        Mail::assertNothingQueued();
    });
})->with([1, 2])->with(['another owner', 'removed', 'taken back', 'ended']);

test('the transfer reads the role of the new owner with the row locked, after the community (#1824)', function () {
    $yes = transferAsked($this->c['owner'], $this->c['community'], $this->c['admin']);
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $yes();

    $community = array_keys(preg_grep('/from "communities" where .* for no key update$/', $statements));
    $membership = array_keys(preg_grep('/from "community_members" where .* for update$/', $statements));
    expect($community)->toHaveCount(1)
        ->and($membership)->toHaveCount(1)
        ->and($membership[0])->toBeGreaterThan($community[0]);
});

test('after the transfer the new owner has the rights of the owner and the former owner those of an admin (#1339)', function () {
    $community = $this->c['community'];
    ownershipGiven($this->c['owner'], $community, $this->c['admin'])->assertOk();
    $communityPath = ApiRoutes::path(ApiRoutes::COMMUNITY, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]);

    $this->app['auth']->forgetGuards();
    $this->actingAs(reloadedUser($this->c['owner']))->patchJson($communityPath, ['description' => 'Still mine?'])->assertForbidden();
    $this->actingAs(reloadedUser($this->c['owner']))->deleteJson($communityPath)->assertForbidden();
    // An admin can leave (#1338); the owner could not
    $this->actingAs(reloadedUser($this->c['owner']))
        ->postJson(ownershipPath($community), ownershipBody($this->c['moderator']))
        ->assertForbidden();

    $this->app['auth']->forgetGuards();
    $this->actingAs(reloadedUser($this->c['admin']))->patchJson($communityPath, ['description' => 'Mine now'])->assertOk();
    // And the new owner can give it back, when the owner before wants it
    ownershipGiven($this->c['admin'], $community, $this->c['owner'])->assertOk();
    expect($community->fresh()->owner_id)->toBe($this->c['owner']->id);
});

test('the new owner keeps their access groups and the name of the community stays (#1339)', function () {
    $community = $this->c['community'];
    $group = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Paid members']);
    $group->members()->attach($this->c['admin']);
    $name = $community->name;
    $slug = $community->slug;

    ownershipGiven($this->c['owner'], $community, $this->c['admin'])->assertOk();

    expect($group->members()->count())->toBe(1);
    expect($community->fresh()->name)->toBe($name);
    expect($community->fresh()->slug)->toBe($slug);
});

test('a moderator and a member can receive the community, and the owner becomes an admin (#1910)', function (string $who, array $more) {
    [$community, $newOwner] = [$this->c['community'], $this->c[$who]];

    // Without plans there is always a place in the team, also for a person who would take less
    ownershipGiven($this->c['owner'], $community, $newOwner, $more)->assertOk()->assertJsonPath('data.member_count', 4);

    $community->refresh();
    expect($community->owner_id)->toBe($newOwner->id)
        ->and($community->getMemberById($newOwner->id))->toBeNull()
        ->and($community->getMemberById($this->c['owner']->id)?->role)->toBe(KnowiiCommunityMemberRole::Admin)
        // Everybody else keeps the role
        ->and($community->getMemberById($this->c['admin']->id)?->role)->toBe(KnowiiCommunityMemberRole::Admin);
    Mail::assertQueued(CommunityOwnershipTransferred::class, fn (CommunityOwnershipTransferred $mail) => $mail->reader->is($newOwner) && $mail->formerOwnerRole === KnowiiCommunityMemberRole::Admin);
})->with(['moderator', 'member'])->with(['the field is not there' => [[]], 'the owner agrees to less' => [['accept_member_role' => true]]]);

test('a person who cannot own the community is not asked (#1339, #1910)', function (string $who, string $words) {
    $community = $this->c['community'];
    $who === 'owner' || $this->c[$who]->forceFill(['email_verified_at' => null])->save();

    $this->actingAs($this->c['owner'])
        ->postJson(ownershipPath($community), ownershipBody($this->c[$who]))
        ->assertStatus(422)
        ->assertJsonPath('type', KnowiiApiResponseType::BusinessIssue->value)
        ->assertJsonPath('message', $words);

    expect($community->fresh()->owner_id)->toBe($this->c['owner']->id);
    Mail::assertNothingQueued();
    Event::assertNotDispatched(CommunityMembersChanged::class);
})->with([
    'the owner' => ['owner', TransferCommunityOwnership::OWNS_IT],
    // Not the reason: it is a fact about the account of this person
    'a member whose address is not confirmed' => ['member', 'This member cannot own a community at the moment. Choose another new owner'],
    'an admin whose address is not confirmed' => ['admin', 'This member cannot own a community at the moment. Choose another new owner'],
]);

test('the field about the role of the former owner is a yes or a no (#1910)', function () {
    $this->actingAs($this->c['owner'])->postJson(ownershipPath($this->c['community']), [...ownershipBody($this->c['admin']), 'accept_member_role' => 'perhaps'])
        ->assertStatus(400)->assertJsonStructure(['errors' => ['accept_member_role']]);
    expect($this->c['community']->fresh()->owner_id)->toBe($this->c['owner']->id);
});

test('a user who is not a member is not asked: 404 (#1339)', function () {
    $community = $this->c['community'];

    $this->actingAs($this->c['owner'])->postJson(ownershipPath($community), ownershipBody($this->c['outsider']))->assertNotFound();
    $this->actingAs($this->c['owner'])->postJson(ownershipPath($community), ['member' => 'unknowncuid', 'password' => 'password'])->assertNotFound();

    expect($community->fresh()->owner_id)->toBe($this->c['owner']->id);
});

test('the transfer needs the password of the owner (#1339)', function () {
    $community = $this->c['community'];

    $this->actingAs($this->c['owner'])
        ->postJson(ownershipPath($community), ownershipBody($this->c['admin'], 'not-the-password'))
        ->assertStatus(400)
        ->assertJsonPath('type', KnowiiApiResponseType::ValidationIssue->value)
        ->assertJsonStructure(['errors' => ['password']]);

    $this->actingAs($this->c['owner'])
        ->postJson(ownershipPath($community), ['member' => $this->c['admin']->cuid])
        ->assertStatus(400)
        ->assertJsonStructure(['errors' => ['password']]);

    $this->actingAs($this->c['owner'])
        ->postJson(ownershipPath($community), ['password' => 'password'])
        ->assertStatus(400)
        ->assertJsonStructure(['errors' => ['member']]);

    expect($community->fresh()->owner_id)->toBe($this->c['owner']->id);
    Mail::assertNothingQueued();
});

/**
 * The owner turns on two-factor authentication, confirmed, with one recovery code: the secret
 */
function ownershipTwoFactor(User $owner): string
{
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $owner->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-one'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return $secret;
}

test('the transfer asks an owner with two-factor authentication for the code', function () {
    $community = $this->c['community'];
    $owner = $this->c['owner'];
    ownershipTwoFactor($owner);

    // Without a code, and with a wrong code: an error on the code, and nothing changes
    $this->actingAs($owner)->postJson(ownershipPath($community), ownershipBody($this->c['admin']))
        ->assertStatus(400)
        ->assertJsonPath('errors.code.0', 'Enter the code of your authenticator app or a recovery code.');
    $this->actingAs($owner)->postJson(ownershipPath($community), [...ownershipBody($this->c['admin']), 'code' => '000000'])
        ->assertStatus(400)
        ->assertJsonPath('errors.code.0', 'This code is not correct. Enter the code that your app shows now, or a recovery code.');

    expect($community->fresh()->owner_id)->toBe($owner->id);
    Mail::assertNothingQueued();
});

test('the question of an owner with two-factor authentication passes with a code or with a recovery code', function (string $kind) {
    $community = $this->c['community'];
    $owner = $this->c['owner'];
    $secret = ownershipTwoFactor($owner);
    $code = $kind === 'code' ? app(Google2FA::class)->getCurrentOtp($secret) : 'recovery-one';

    $this->actingAs($owner)->postJson(ownershipPath($community), [...ownershipBody($this->c['admin']), 'code' => $code])->assertCreated();

    expect(OwnershipOffer::query()->sole()->user_id)->toBe($this->c['admin']->id);
    if ($kind === 'recovery code') {
        expect($owner->fresh()->recoveryCodes())->not->toContain('recovery-one');
    }
})->with(['code', 'recovery code']);

test('the transfer checks the new owner before the code: a refused transfer keeps the recovery code and counts no try', function (string $who, int $status) {
    $community = $this->c['community'];
    $owner = $this->c['owner'];
    ownershipTwoFactor($owner);
    $this->c['member']->forceFill(['email_verified_at' => null])->save();
    $member = $who === 'unknown' ? 'unknowncuid' : $this->c[$who]->cuid;

    $this->actingAs($owner)->postJson(ownershipPath($community), ['member' => $member, 'password' => 'password', 'code' => 'recovery-one'])
        ->assertStatus($status);
    $this->actingAs($owner)->postJson(ownershipPath($community), ['member' => $member, 'password' => 'password', 'code' => '000000'])
        ->assertStatus($status);

    expect($owner->fresh()->recoveryCodes())->toContain('recovery-one')
        ->and($community->fresh()->owner_id)->toBe($owner->id)
        ->and(RateLimiter::attempts('second-factor-tries:minute:'.$owner->cuid))->toBe(0)
        ->and(RateLimiter::attempts('second-factor-tries:hour:'.$owner->cuid))->toBe(0);

    // The recovery code still works for a question to an admin
    $this->actingAs($owner)->postJson(ownershipPath($community), [...ownershipBody($this->c['admin']), 'code' => 'recovery-one'])->assertCreated();
    expect($owner->fresh()->recoveryCodes())->not->toContain('recovery-one');
})->with([
    'the owner' => ['owner', 422],
    'a member whose address is not confirmed' => ['member', 422],
    'not a member' => ['outsider', 404],
    'an unknown member' => ['unknown', 404],
]);

test('the wrong codes of a transfer count with the other places that check a code', function () {
    $community = $this->c['community'];
    $owner = $this->c['owner'];
    $secret = ownershipTwoFactor($owner);

    // Wrong codes of the deletion of the account, then one of the transfer: the minute has no try left
    foreach (range(2, Constants::SECOND_FACTOR_TRIES_PER_MINUTE) as $i) {
        expect(fn () => AccountDeletion::checkSecondFactor($owner->fresh(), '000000'))->toThrow(ValidationException::class);
    }
    $this->actingAs($owner)->postJson(ownershipPath($community), [...ownershipBody($this->c['admin']), 'code' => '000000'])->assertStatus(400);
    $this->actingAs($owner)->postJson(ownershipPath($community), [...ownershipBody($this->c['admin']), 'code' => app(Google2FA::class)->getCurrentOtp($secret)])
        ->assertStatus(400)
        ->assertJsonPath('errors.code.0', 'Too many tries. Wait a minute, then try again.');
    expect($community->fresh()->owner_id)->toBe($owner->id);
});

test('only the owner asks (#1339)', function (string $who) {
    $community = $this->c['community'];
    $other = User::factory()->withUserProfile()->create();
    $community->users()->attach($other, ['role' => KnowiiCommunityMemberRole::Admin]);

    $this->actingAs($this->c[$who])->postJson(ownershipPath($community), ownershipBody($other))->assertForbidden();

    expect($community->fresh()->owner_id)->toBe($this->c['owner']->id);
})->with(['admin', 'moderator', 'member', 'outsider']);

test('a personal community never changes its owner (#1339)', function () {
    $user = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $personal = $user->ownedCommunities()->where('visibility', KnowiiCommunityVisibility::Personal)->firstOrFail();

    $this->actingAs($user)->postJson(ownershipPath($personal), ownershipBody($this->c['admin']))->assertForbidden();

    expect($personal->fresh()->owner_id)->toBe($user->id);
});

test('the transfer needs a session or a token with communities:write, and a verified address (#1339)', function () {
    $community = $this->c['community'];
    $this->postJson(ownershipPath($community), ownershipBody($this->c['admin']))->assertUnauthorized();

    Sanctum::actingAs($this->c['owner'], ['communities:read']);
    $this->postJson(ownershipPath($community), ownershipBody($this->c['admin']))->assertForbidden();
    expect($community->fresh()->owner_id)->toBe($this->c['owner']->id);

    Sanctum::actingAs($this->c['owner'], ['communities:write']);
    $this->postJson(ownershipPath($community), ownershipBody($this->c['admin']))->assertCreated();

    // The yes too
    $yes = ApiRoutes::path(ApiRoutes::COMMUNITY_OWNERSHIP_OFFER_ACCEPTANCE, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]);
    $this->app['auth']->forgetGuards();
    $answer = questionOf($community);
    $this->postJson($yes, $answer)->assertUnauthorized();
    Sanctum::actingAs($this->c['admin'], ['communities:read']);
    $this->postJson($yes, $answer)->assertForbidden();
    $this->c['admin']->forceFill(['email_verified_at' => null])->save();
    Sanctum::actingAs($this->c['admin'], ['communities:write']);
    $this->postJson($yes, $answer)->assertForbidden();
    expect($community->fresh()->owner_id)->toBe($this->c['owner']->id);
    $this->c['admin']->forceFill(['email_verified_at' => now()])->save();
    $this->postJson($yes, $answer)->assertOk();
    expect($community->fresh()->owner_id)->toBe($this->c['admin']->id);
});

test('the transfer limits the wrong passwords: the tries of the password are limited (#1339)', function () {
    $community = $this->c['community'];
    $this->actingAs($this->c['owner']);

    // The wrong passwords count for the credential of the request, with the other places that ask for the current password
    // (App\Support\PasswordTries, tests/Feature/PasswordTriesTest.php). The limit of the route counts per minute: the
    // tries are spread over more than one
    for ($i = 0; $i < Constants::PASSWORD_TRIES; $i++) {
        $this->postJson(ownershipPath($community), ownershipBody($this->c['admin'], 'guess-'.$i))->assertStatus(400);
        $this->travel(21)->seconds();
    }

    // Then also the right password is refused, until the 15 minutes of the tries are over
    $refused = $this->postJson(ownershipPath($community), ownershipBody($this->c['admin']))->assertStatus(429);
    expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(60)
        ->and($community->fresh()->owner_id)->toBe($this->c['owner']->id);

    $this->travel(Constants::PASSWORD_TRIES_MINUTES)->minutes();
    $this->postJson(ownershipPath($community), ownershipBody($this->c['admin']))->assertCreated();
});

test('the transfer has its own limit per minute, also with the right password (#1339)', function () {
    $community = $this->c['community'];
    $this->actingAs($this->c['owner']);

    // The right password and a person who cannot receive the community: each request counts for the route
    for ($i = 0; $i < Constants::OWNERSHIP_TRANSFERS_PER_MINUTE; $i++) {
        $this->postJson(ownershipPath($community), ownershipBody($this->c['owner']))->assertStatus(422);
    }

    $this->postJson(ownershipPath($community), ownershipBody($this->c['admin']))->assertStatus(429);
    expect($community->fresh()->owner_id)->toBe($this->c['owner']->id);
});

test('the action checks the right by itself (#1339, ADR 0006)', function () {
    $action = app(TransfersCommunityOwnership::class);

    expect(fn () => $action->ask($this->c['admin'], $this->c['community'], ownershipBody($this->c['moderator'])))->toThrow(AuthorizationException::class)
        ->and(fn () => $action->accept($this->c['outsider'], $this->c['community'], []))->toThrow(AuthorizationException::class)
        ->and(fn () => $action->end($this->c['outsider'], $this->c['community'], []))->toThrow(AuthorizationException::class);
});

test('the email names the community and the former owner, and says what they are now (#1339, #1910)', function (KnowiiCommunityMemberRole $role, string $words) {
    ['community' => $community, 'owner' => $former, 'admin' => $new] = $this->c;
    $community->users()->detach($new);
    $community->forceFill(['owner_id' => $new->id])->save();
    $community->users()->attach($former, ['role' => $role]);
    $mail = fn (): CommunityOwnershipTransferred => new CommunityOwnershipTransferred($new->fresh(), $community->fresh(), $former, $role);

    $mail()->assertHasSubject("You are now the owner of {$community->name} on Knowii");
    $mail()->assertSeeInOrderInText([
        "You said yes to {$former->name}: you are the owner of the {$community->name} community on Knowii now.",
        'As the owner, you can change the details of the community, choose its admins, give the community to another member and delete it.',
        $former->name.$words,
        'If you do not want to own this community any more, ask another member in the settings. The person must say yes.',
        'Open the settings of the community',
        "You got this email because you said yes to {$former->name}. You cannot turn it off.",
    ]);
    $mail()->assertSeeInHtml(route('communities.settings', ['communitySlug' => $community->slug]), false);
    // The name of a person is shown as they typed it, and makes no link
    $former->forceFill(['name' => 'Ada [now](https://elsewhere.example)']);
    expect($html = $mail()->render())->not->toContain('href="https://elsewhere.example"')
        ->and(html_entity_decode(strip_tags($html)))->toContain('Ada [now](https://elsewhere.example)'.$words);

    // Not what the former owner was, and nothing when the community has another owner by then
    $community->users()->detach($former);
    $mail()->assertDontSeeInText($words);
    expect($mail()->refusal($new))->toBeNull();
    expect($mail()->refusal($new->fresh()->forceFill(['email_verified_at' => null])))->toBe(NotificationMailGate::ADDRESS_NOT_VERIFIED);
    $community->forceFill(['owner_id' => $former->id])->save();
    expect($mail()->refusal($new))->toBe(OwnershipAnswered::OUTDATED);
})->with([
    'an admin' => [KnowiiCommunityMemberRole::Admin, ' is now an admin.'],
    'a member' => [KnowiiCommunityMemberRole::Member, ' is now a member, because the team has no free place.'],
]);

test('a transfer keeps the member tags of the former owner and of the new owner (#1389)', function () {
    $community = $this->c['community'];
    $founder = MemberTag::factory()->forMembers()->create(['community_id' => $community->id, 'name' => 'Founder']);
    $staff = MemberTag::factory()->forManagers()->create(['community_id' => $community->id, 'name' => 'Staff']);
    MemberTagAssignments::add($founder, $this->c['owner']);
    MemberTagAssignments::add($staff, $this->c['owner']);
    MemberTagAssignments::add($staff, $this->c['admin']);

    ownershipGiven($this->c['owner'], $community, $this->c['admin'])->assertOk();

    expect($founder->members()->pluck('users.id')->all())->toBe([$this->c['owner']->id])
        ->and($staff->members()->orderBy('users.id')->pluck('users.id')->all())->toBe(collect([$this->c['owner']->id, $this->c['admin']->id])->sort()->values()->all())
        ->and(MemberTag::findByName($community->fresh(), 'founder')?->id)->toBe($founder->id);
});
