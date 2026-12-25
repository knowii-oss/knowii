<?php

use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationEmailRhythm;
use App\Models\NotificationEmailChoice;
use App\Models\NotificationEmailSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/*
 * What a member chose for the notification email (#1393, ADR 0084): the rhythm, the quiet hours and the pause
 * (`notification_email_settings`), and who stopped a group (`notification_email_choices`).
 */

beforeEach(function () {
    $this->ada = User::factory()->create(['email' => 'ada@example.com']);
});

test('an account without a row has the defaults: soon, quiet from 22:00 to 08:00, no pause, and reading them stores nothing (#1393)', function () {
    $settings = NotificationEmailSetting::of($this->ada->id);

    expect($settings->exists)->toBeFalse()
        ->and($settings->rhythm)->toBe(KnowiiNotificationEmailRhythm::Soon)
        ->and($settings->quiet_from)->toBe('22:00')
        ->and($settings->quiet_until)->toBe('08:00')
        ->and($settings->paused_until)->toBeNull()
        ->and(NotificationEmailSetting::query()->count())->toBe(0);
});

test('the defaults of the columns are the defaults of the model (#1393)', function () {
    DB::table('notification_email_settings')->insert(['cuid' => 'emailsettingsfortestsaaa', 'user_id' => $this->ada->id]);

    $settings = NotificationEmailSetting::of($this->ada->id);

    expect($settings->exists)->toBeTrue()
        ->and($settings->only(['rhythm', 'quiet_from', 'quiet_until', 'paused_until']))->toBe(NotificationEmailSetting::of(0)->only(['rhythm', 'quiet_from', 'quiet_until', 'paused_until']));
});

test('the settings are read as they were written, the quiet hours without the seconds (#1393)', function () {
    $until = CarbonImmutable::parse('2027-01-08T10:00:00Z');
    NotificationEmailSetting::factory()->rhythm(KnowiiNotificationEmailRhythm::TwiceADay)->quiet('21:30', '07:15')->pausedUntil($until)->create(['user_id' => $this->ada->id]);

    $settings = NotificationEmailSetting::of($this->ada->id);

    expect($settings->rhythm)->toBe(KnowiiNotificationEmailRhythm::TwiceADay)
        ->and($settings->quiet_from)->toBe('21:30')
        ->and($settings->quiet_until)->toBe('07:15')
        ->and($settings->paused_until?->equalTo($until))->toBeTrue();
});

test('an account has one row (#1393)', function () {
    NotificationEmailSetting::factory()->create(['user_id' => $this->ada->id]);

    expect(fn () => NotificationEmailSetting::factory()->create(['user_id' => $this->ada->id]))->toThrow(UniqueConstraintViolationException::class);
});

test('the database takes each rhythm of the enum and no other one (#1393)', function () {
    foreach (KnowiiNotificationEmailRhythm::cases() as $rhythm) {
        NotificationEmailSetting::factory()->rhythm($rhythm)->create();
    }
    expect(NotificationEmailSetting::query()->count())->toBe(3)
        ->and(fn () => DB::table('notification_email_settings')->insert(['cuid' => 'emailsettingsfortestsaab', 'user_id' => $this->ada->id, 'rhythm' => 'hourly']))->toThrow(QueryException::class);
});

test('a group keeps a state before only with the date of a stop of the link (#1393)', function () {
    $choice = NotificationEmailChoice::query()->create(['user_id' => $this->ada->id, 'group' => KnowiiNotificationEmailGroup::Events, 'state' => NotificationEmailChoice::STATE_OFF, 'stopped_by_link_at' => now(), 'state_before' => 'weekly']);
    expect($choice->refresh()->stopped_by_link_at)->not->toBeNull();

    expect(fn () => $choice->forceFill(['stopped_by_link_at' => null])->save())->toThrow(QueryException::class);
});

test('the deletion of the account removes its settings (#1393)', function () {
    NotificationEmailSetting::factory()->create(['user_id' => $this->ada->id]);
    NotificationEmailSetting::factory()->create();

    $this->ada->delete();

    expect(NotificationEmailSetting::query()->count())->toBe(1)
        ->and(NotificationEmailSetting::query()->where('user_id', $this->ada->id)->exists())->toBeFalse();
});
