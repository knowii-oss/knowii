<?php

namespace App\Actions\Notifications;

use App\Contracts\Notifications\PausesNotificationEmail;
use App\Enums\KnowiiNotificationEmailPause;
use App\Models\NotificationEmailSetting;
use App\Models\User;
use App\Support\NotificationMailChoices;
use App\Support\NotificationMailWaits;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * "Pause all email" (#1393, ADR 0084). The end is a moment: a later change of the time zone does not move it.
 */
final class PauseNotificationEmail implements PausesNotificationEmail
{
    final public function pause(User $user, array $input): void
    {
        /** @var array{duration: string} $validated */
        $validated = Validator::make($input, [
            'duration' => ['required', 'string', Rule::enum(KnowiiNotificationEmailPause::class)],
        ])->validate();

        $until = KnowiiNotificationEmailPause::from($validated['duration'])
            ->until(now()->toImmutable()->setTimezone(NotificationMailChoices::zoneOf($user)));
        NotificationEmailSetting::query()->updateOrCreate(['user_id' => $user->id], ['paused_until' => $until->utc()]);
        NotificationMailWaits::wake($user);

        Log::info('Notification email paused', ['user' => $user->cuid, 'duration' => $validated['duration']]);
    }

    final public function end(User $user): void
    {
        $ended = NotificationEmailSetting::query()->where('user_id', $user->id)->whereNotNull('paused_until')->update(['paused_until' => null]);
        if ($ended > 0) {
            NotificationMailWaits::wake($user);
            Log::info('The pause of the notification email ended', ['user' => $user->cuid]);
        }
    }
}
