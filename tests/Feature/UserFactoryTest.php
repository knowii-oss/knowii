<?php

use App\Constants;
use App\Models\User;
use App\Models\UserProfile;

/*
 * The username of the user factory is unique for certain (#1725): a batch of users is made before any of them is saved,
 * and two users with the same name are common in a run of the suite.
 */

/**
 * @param  list<string>  $usernames
 */
function userFactoryExpectValidUsernames(array $usernames): void
{
    foreach ($usernames as $username) {
        expect($username)->toMatch(Constants::ALLOWED_USER_USERNAME_CHARACTERS_REGEX)
            ->and(strlen($username))->toBeGreaterThanOrEqual(Constants::MIN_LENGTH_USER_USERNAME)
            ->and(strlen($username))->toBeLessThanOrEqual(Constants::MAX_LENGTH_USER_USERNAME);
    }
}

test('two users with the same given name get two different usernames, in one batch and one after the other', function () {
    $batch = User::factory()->count(2)->create(['name' => 'Asia Smitham']);
    $single = User::factory()->create(['name' => 'Asia Smitham']);
    $usernames = [...$batch->pluck('username')->all(), $single->username];

    expect(array_unique($usernames))->toHaveCount(3);
    userFactoryExpectValidUsernames($usernames);
});

test('a few hundred users of one batch have no duplicate username and only valid ones', function () {
    $usernames = User::factory()->count(300)->create()->pluck('username')->all();
    $profiles = UserProfile::factory()->count(50)->create()->pluck('username')->all();

    expect(array_unique($usernames))->toHaveCount(300)
        ->and(array_unique($profiles))->toHaveCount(50);
    userFactoryExpectValidUsernames([...$usernames, ...$profiles]);
});

test('a username given by the test wins, and the profile of the user has the username of the user', function () {
    $user = User::factory()->withUserProfile()->create(['username' => 'given-by-the-test']);

    expect($user->username)->toBe('given-by-the-test')
        ->and($user->profile->username)->toBe('given-by-the-test');
});

test('a name with no letter, accents, signs or a great length still gives a valid username', function (string $name) {
    $usernames = User::factory()->count(2)->create(['name' => $name])->pluck('username')->all();

    expect(array_unique($usernames))->toHaveCount(2);
    userFactoryExpectValidUsernames($usernames);
})->with([
    'no letter' => ['日本 語'],
    'accents and signs' => ["Zoë O'Brien-Lefèvre Jr."],
    'long' => [str_repeat('Bartholomew ', 10)],
    'empty' => [''],
]);
