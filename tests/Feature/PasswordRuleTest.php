<?php

use App\ApiRoutes;
use App\Models\User;
use App\Notifications\ResetPasswordLink;
use App\Support\LeakedPasswordCheck;
use App\Support\SettingValue;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

/*
 * A new password has at least 12 characters and is not a known leaked password (ADR 0078). The check of the leaked passwords
 * asks the public service of leaked passwords with the first 5 characters of the SHA-1 hash of the password, when the
 * instance setting PASSWORD_REFUSE_LEAKED is on (the default). The service is always fake here. A change or a reset of the
 * password removes the API tokens of the account.
 */

const PASSWORD_RULE_GOOD = 'Twelve-chars-or-more-2026';

const PASSWORD_RULE_LEAKED = 'correct-horse-battery-staple';

/**
 * The service of leaked passwords knows PASSWORD_RULE_LEAKED, and nothing else
 */
function passwordRuleFakeService(): void
{
    $hash = strtoupper(sha1(PASSWORD_RULE_LEAKED));
    Http::preventStrayRequests();
    Http::fake([
        'api.pwnedpasswords.com/range/*' => fn (ClientRequest $request) => test()->serviceDown ? Http::failedConnection() : Http::response(
            str_ends_with($request->url(), '/'.substr($hash, 0, 5)) ? substr($hash, 5).":3730471\r\n0018A45C4D1DEF81644B54AB7F969B88D65:1" : '0018A45C4D1DEF81644B54AB7F969B88D65:1',
        ),
    ]);
}

/**
 * The three forms that set a new password, for an account of the test
 */
function passwordRuleSend(string $form, User $user, string $password): TestResponse
{
    return match ($form) {
        'change' => test()->actingAs($user)->put('/user/password', ['current_password' => 'password', 'password' => $password, 'password_confirmation' => $password]),
        'reset' => test()->post('/reset-password', ['token' => passwordRuleResetToken($user), 'email' => $user->email, 'password' => $password, 'password_confirmation' => $password]),
        'sign-up' => test()->post('/register/link/'.passwordRuleSignUpToken(), ['name' => 'New Member', 'password' => $password, 'password_confirmation' => $password, 'terms' => true]),
    };
}

/**
 * The token of the reset mail: asked once per test (the broker makes one token a minute), used until a reset passes
 */
function passwordRuleResetToken(User $user): string
{
    if (is_string(test()->resetToken)) {
        return test()->resetToken;
    }
    Notification::fake();
    test()->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors();
    $token = '';
    Notification::assertSentTo($user, ResetPasswordLink::class, function (ResetPasswordLink $notification) use (&$token) {
        $token = $notification->token;

        return true;
    });

    return test()->resetToken = $token;
}

/**
 * The token of the sign-up mail: asked once per test (one mail a minute per address), used until an account is made
 */
function passwordRuleSignUpToken(): string
{
    if (is_string(test()->signUpToken)) {
        return test()->signUpToken;
    }
    test()->post('/register', ['name' => 'New Member', 'email' => 'new-member@example.com'])->assertSessionHasNoErrors();
    if (config('queue.default') !== 'sync') {
        Artisan::call('queue:work', ['connection' => config('queue.default'), '--stop-when-empty' => true, '--memory' => 0, '--queue' => 'default', '--sleep' => 0, '--tries' => 1]);
    }
    $token = signUpLinkToken('new-member@example.com');
    expect($token)->toBeString();

    return test()->signUpToken = (string) $token;
}

function passwordRuleAccepted(string $form, User $user, string $password): bool
{
    return $form === 'sign-up'
        ? User::query()->where('email', 'new-member@example.com')->exists()
        : Hash::check($password, (string) $user->fresh()?->password);
}

beforeEach(function () {
    config(['auth.password_refuse_leaked' => true]);
    $this->resetToken = null;
    $this->signUpToken = null;
    $this->serviceDown = false;
    passwordRuleFakeService();
    $this->member = User::factory()->withUserProfile()->withPersonalCommunity()->create(['email' => 'ada@example.com']);
});

dataset('forms of a new password', [
    'the change of the password' => ['change'],
    'the reset of the password' => ['reset'],
    'the page of the sign-up link' => ['sign-up'],
]);

test('a new password needs at least 12 characters', function (string $form) {
    passwordRuleSend($form, $this->member, 'Eleven-char')->assertSessionHasErrors();
    expect(passwordRuleAccepted($form, $this->member, 'Eleven-char'))->toBeFalse();

    passwordRuleSend($form, $this->member, PASSWORD_RULE_GOOD)->assertSessionHasNoErrors();
    expect(passwordRuleAccepted($form, $this->member, PASSWORD_RULE_GOOD))->toBeTrue();
})->with('forms of a new password');

test('a known leaked password is refused, and only 5 characters of its hash leave the server', function (string $form) {
    passwordRuleSend($form, $this->member, PASSWORD_RULE_LEAKED)->assertSessionHasErrors();
    expect(passwordRuleAccepted($form, $this->member, PASSWORD_RULE_LEAKED))->toBeFalse();

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.pwnedpasswords.com/range/'.substr(strtoupper(sha1(PASSWORD_RULE_LEAKED)), 0, 5)
        && ! str_contains($request->url().json_encode($request->data()), PASSWORD_RULE_LEAKED));
})->with('forms of a new password');

test('with the setting off, no outside call is made and a leaked password of 12 characters is accepted', function (string $form) {
    config(['auth.password_refuse_leaked' => false]);

    passwordRuleSend($form, $this->member, PASSWORD_RULE_LEAKED)->assertSessionHasNoErrors();
    expect(passwordRuleAccepted($form, $this->member, PASSWORD_RULE_LEAKED))->toBeTrue();
    Http::assertNothingSent();
})->with('forms of a new password');

test('when the service does not answer, the password is accepted', function (string $form) {
    $this->serviceDown = true;

    passwordRuleSend($form, $this->member, PASSWORD_RULE_LEAKED)->assertSessionHasNoErrors();
    expect(passwordRuleAccepted($form, $this->member, PASSWORD_RULE_LEAKED))->toBeTrue();
})->with('forms of a new password');

test('a password of 8 characters of before still signs in, on the web and through the API', function () {
    $this->member->forceFill(['password' => Hash::make('password')])->save();

    $this->post('/login', ['email' => 'ada@example.com', 'password' => 'password'])->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($this->member);

    newBrowser();
    $this->postJson(ApiRoutes::path(ApiRoutes::AUTH_LOGIN), ['email' => 'ada@example.com', 'password' => 'password'])->assertOk();
    Http::assertNothingSent();
});

test('the API sign-in hashes the password again when the cost changed', function () {
    $this->member->forceFill(['password' => Hash::make('password')])->save();
    // The cost of the hash goes up after the password was stored
    config(['hashing.bcrypt.rounds' => (int) config('hashing.bcrypt.rounds') + 1]);
    app()->forgetInstance('hash');
    Hash::clearResolvedInstance('hash');
    app('auth')->forgetGuards();
    expect(Hash::needsRehash((string) $this->member->fresh()?->password))->toBeTrue();

    $this->postJson(ApiRoutes::path(ApiRoutes::AUTH_LOGIN), ['email' => 'ada@example.com', 'password' => 'password'])->assertOk();

    $stored = (string) $this->member->fresh()?->password;
    expect(Hash::needsRehash($stored))->toBeFalse()->and(Hash::check('password', $stored))->toBeTrue();
});

test('a change of the password removes the API tokens of the account, and says how many', function () {
    $this->member->createToken('One', ['user:read']);
    $this->member->createToken('Two', ['user:read']);

    passwordRuleSend('change', $this->member, PASSWORD_RULE_GOOD)->assertSessionHasNoErrors()->assertSessionHas('flash.removed_api_tokens', 2);

    expect($this->member->tokens()->count())->toBe(0);
});

test('a reset of the password removes the API tokens of the account', function () {
    $this->member->createToken('One', ['user:read']);

    passwordRuleSend('reset', $this->member, PASSWORD_RULE_GOOD)->assertSessionHasNoErrors();

    expect($this->member->tokens()->count())->toBe(0);
});

test('a token made after a change or a reset of the password works', function (string $form) {
    $old = $this->member->createToken('Old', ['user:read'])->plainTextToken;
    passwordRuleSend($form, $this->member, PASSWORD_RULE_GOOD)->assertSessionHasNoErrors();

    newBrowser();
    $this->withToken($old)->getJson('/api/v1/user')->assertUnauthorized();

    newBrowser();
    $new = ($this->member->fresh() ?? $this->member)->createToken('New', ['user:read'])->plainTextToken;
    $this->withToken($new)->getJson('/api/v1/user')->assertOk();
})->with([
    'the change' => ['change'],
    'the reset' => ['reset'],
]);

test('the setting of the leaked passwords: no value, an empty value or another value keep it on; false, 0, off and no turn it off', function (string|bool|null $value, bool $on) {
    expect(SettingValue::onUnlessOff($value))->toBe($on);
})->with([
    'not set' => [null, true],
    'empty' => ['', true],
    'true' => ['true', true],
    'true as read by env()' => [true, true],
    '1' => ['1', true],
    'false' => ['false', false],
    'false as read by env()' => [false, false],
    '0' => ['0', false],
    'off' => ['off', false],
    'no' => ['no', false],
    'NO with spaces' => [' NO ', false],
    'another value' => ['maybe', true],
]);

test('the configuration reads the setting into a boolean', function () {
    expect(config('auth.password_refuse_leaked'))->toBeBool();
    expect((require base_path('config/auth.php'))['password_refuse_leaked'])->toBeBool();
});

test('the check waits 3 seconds for the service, and logs one line without the password or its hash when it gets no answer', function () {
    expect(app(UncompromisedVerifier::class))->toBeInstanceOf(LeakedPasswordCheck::class)
        ->and(config('auth.password_leaked_timeout'))->toBe(3);

    $logged = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($logged): void {
        $logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
    });
    $this->serviceDown = true;

    passwordRuleSend('change', $this->member, PASSWORD_RULE_LEAKED)->assertSessionHasNoErrors();

    $lines = array_values(array_filter($logged->getArrayCopy(), static fn (string $line): bool => str_contains($line, 'leaked passwords')));
    $hash = strtoupper(sha1(PASSWORD_RULE_LEAKED));
    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toStartWith('warning ')
        ->and($lines[0])->not->toContain(PASSWORD_RULE_LEAKED)
        ->and($lines[0])->not->toContain(substr($hash, 0, 5));
});
