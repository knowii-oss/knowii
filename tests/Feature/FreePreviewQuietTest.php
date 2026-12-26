<?php

use App\Contracts\Pages\SetsFreePreviews;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * A free lesson gives no notification, no live channel and no visit of its space (#1881, ADR 0086, design 12, rule 12).
 */

beforeEach(function () {
    freePreviewSetUp($this);
});

test('the mark writes no notification, and the visit of a free lesson is not a visit of its space', function () {
    app(SetsFreePreviews::class)->set($this->c['owner'], $this->closed, true);
    previewAsk($this->c['member'], 'GET', previewUrl($this->closed))->assertOk();
    previewAsk($this->c['member'], 'GET', previewPath($this->closed))->assertOk();
    previewAsk($this->c['member'], 'PUT', previewPath($this->closed, '/done'))->assertOk();

    expect(DB::table('notifications')->count())->toBe(0)
        ->and(DB::table('space_visits')->where('user_id', $this->c['member']->id)->count())->toBe(0);

    // The control: a person who reads the space writes one
    previewAsk($this->insider, 'GET', previewUrl($this->closed))->assertOk();
    expect(DB::table('space_visits')->where('user_id', $this->insider->id)->count())->toBe(1);
});

test('the live channel of the space stays closed for a reader of a free lesson', function () {
    $channel = 'private-community.'.$this->community->cuid.'.space.'.$this->course->cuid;
    $ask = static fn (User $user): TestResponse => withCheckingBroadcaster(static function () use ($user, $channel): TestResponse {
        newBrowser();

        return test()->actingAs(User::query()->findOrFail($user->id))->postJson('/broadcasting/auth', ['channel_name' => $channel, 'socket_id' => '1234.5678']);
    });

    $ask($this->c['member'])->assertForbidden();
    $ask($this->insider)->assertOk();
});
