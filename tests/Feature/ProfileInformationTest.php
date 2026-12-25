<?php

use App\Constants;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

test('profile information can be updated', function () {
    $this->actingAs($user = User::factory()->withUserProfile()->create(['email' => 'test@example.com']));

    $this->put('/user/profile-information', [
        'email' => 'test@example.com',
        'name' => 'Test Name',
    ]);

    expect($user->fresh())
        ->name->toEqual('Test Name')
        ->email->toEqual('test@example.com');
});

test('a new email address in the profile waits for its confirmation (#1706): the account keeps its address', function () {
    $this->actingAs($user = User::factory()->withUserProfile()->create(['email' => 'test@example.com']));

    $this->put('/user/profile-information', [
        'email' => 'new@example.com',
        'current_password' => 'password',
        'name' => 'Test Name',
    ])->assertSessionHasNoErrors();

    expect($user->fresh())
        ->name->toEqual('Test Name')
        ->email->toEqual('test@example.com')
        ->pending_email->toEqual('new@example.com');
});

test('username can be updated via profile information', function () {
    $this->actingAs($user = User::factory()->withUserProfile()->create(['email' => 'test@example.com']));

    $this->put('/user/profile-information', [
        'email' => 'test@example.com',
        'username' => 'foobar36',
        'name' => 'Test Name',
    ]);

    expect($user->fresh())
        ->name->toEqual('Test Name')
        ->email->toEqual('test@example.com')
        ->username->toEqual('foobar36');
});

test('username cannot be set to an invalid value via profile information', function () {
    $this->actingAs($user = User::factory()->withUserProfile()->create());

    $response = $this->put('/user/profile-information', [
        'name' => 'Test Name',
        'email' => 'test@example.com',
        'username' => 'f', // too short
    ]);

    expect($response->exception)->toBeInstanceOf(ValidationException::class);
});

test('the new social link types can be updated via profile information', function () {
    $this->actingAs($user = User::factory()->withUserProfile()->create());

    $links = [
        'social_link_wikipedia' => 'https://en.wikipedia.org/wiki/User:Example',
        'social_link_google_scholar' => 'https://scholar.google.com/citations?user=abc',
        'social_link_orcid' => 'https://orcid.org/0000-0002-1825-0097',
        'social_link_kofi' => 'https://ko-fi.com/example',
    ];

    $this->put('/user/profile-information', [
        'email' => $user->email,
        'name' => 'Test Name',
        ...$links,
    ]);

    expect($user->fresh()->profile->only(array_keys($links)))->toEqual($links);
});

test('a social link is an http or https address, as every other link of the platform', function (string $address) {
    $this->actingAs($user = User::factory()->withUserProfile()->create());
    $user->profile->forceFill(['social_link_website' => 'https://example.com/before'])->save();
    $profile = ['email' => $user->email, 'name' => 'Test Name', 'social_link_website' => $address];

    // The form reads the error at the field, and a client of the API gets the same words
    $this->put('/user/profile-information', $profile)
        ->assertSessionHasErrorsIn('updateProfileInformation', ['social_link_website' => 'Use an address that starts with http:// or https://']);
    $this->putJson('/user/profile-information', $profile)
        ->assertJsonPath('errors.social_link_website', ['Use an address that starts with http:// or https://']);

    // Nothing of a refused form is saved
    expect($user->fresh())
        ->name->not->toEqual('Test Name')
        ->profile->social_link_website->toEqual('https://example.com/before');
})->with([
    'another scheme' => 'javascript:alert(1)',
    'a file transfer address' => 'ftp://example.com/me',
    'a mail address' => 'mailto:me@example.com',
    'no scheme' => 'example.com/me',
]);

test('every social link takes the rule of a web address, and an empty one is removed', function (string $property) {
    $this->actingAs($user = User::factory()->withUserProfile()->create());
    $save = fn (string $address) => $this->put('/user/profile-information', ['email' => $user->email, 'name' => 'Test Name', $property => $address]);

    $save('mailto:me@example.com')->assertSessionHasErrorsIn('updateProfileInformation', [$property]);
    $save('http://example.com/me')->assertSessionHasNoErrors();
    expect($user->fresh()->profile->getAttribute($property))->toBe('http://example.com/me');

    $save('')->assertSessionHasNoErrors();
    expect($user->fresh()->profile->getAttribute($property))->toBeNull();
})->with(Constants::SOCIAL_MEDIA_LINK_PROPERTIES);

test('every social link property exists on the user profile and in its API resource', function () {
    $user = User::factory()->withUserProfile()->create();
    $serialized = $user->profile->toResource()->toArray(request());

    foreach (Constants::SOCIAL_MEDIA_LINK_PROPERTIES as $property) {
        expect(Schema::hasColumn('user_profiles', $property))->toBeTrue("Missing column {$property}")
            ->and($serialized)->toHaveKey($property);
    }
});

test('the headline exists on the user profile and in its API resource (#1688)', function () {
    $user = User::factory()->withUserProfile()->create();

    expect(Schema::hasColumn('user_profiles', 'headline'))->toBeTrue()
        ->and(Schema::getColumnType('user_profiles', 'headline'))->toBe('varchar')
        ->and($user->profile->toResource()->toArray(request()))->toHaveKey('headline', '')
        ->and($user->profile->toResource()->toArray(request())['field_visibility'])->toHaveKey('headline', true);
});
