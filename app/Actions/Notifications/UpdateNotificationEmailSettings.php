<?php

namespace App\Actions\Notifications;

use App\Contracts\Notifications\UpdatesNotificationEmailSettings;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationEmailRhythm;
use App\Models\NotificationEmailChoice;
use App\Models\NotificationEmailSetting;
use App\Models\User;
use App\Support\NotificationMailChoices;
use App\Support\NotificationMailWaits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The settings of the notification email (#1393, ADR 0084). A group that the member turns off here loses the marks of a stop
 * link, so the undo of a stop page cannot turn it on again. A group that is turned on loses its row: the default is on.
 */
final class UpdateNotificationEmailSettings implements UpdatesNotificationEmailSettings
{
    final public function update(User $user, array $input): void
    {
        $groups = array_column(NotificationMailChoices::settingsGroupsOf($user), 'value');
        /** @var array{rhythm?: string, quiet_hours?: array{from?: string, until?: string}, groups?: array<string, bool>} $validated */
        $validated = Validator::make($input, [
            'rhythm' => ['sometimes', 'required', 'string', Rule::enum(KnowiiNotificationEmailRhythm::class)],
            'quiet_hours' => ['sometimes', 'required', 'array:from,until'],
            'quiet_hours.from' => ['sometimes', 'required', 'string', 'date_format:H:i'],
            'quiet_hours.until' => ['sometimes', 'required', 'string', 'date_format:H:i'],
            'groups' => ['sometimes', 'required', 'array:'.implode(',', $groups)],
            'groups.*' => ['required', 'boolean'],
        ])->validate();

        $settings = array_filter([
            'rhythm' => $validated['rhythm'] ?? null,
            'quiet_from' => $validated['quiet_hours']['from'] ?? null,
            'quiet_until' => $validated['quiet_hours']['until'] ?? null,
        ], static fn (?string $value): bool => $value !== null);
        $choices = $validated['groups'] ?? [];

        DB::transaction(static function () use ($user, $settings, $choices): void {
            if ($settings !== []) {
                NotificationEmailSetting::query()->updateOrCreate(['user_id' => $user->id], $settings);
            }
            foreach ($choices as $name => $on) {
                self::choose($user, KnowiiNotificationEmailGroup::from($name), (bool) $on);
            }
            NotificationMailWaits::wake($user);
        });

        Log::info('Notification email settings changed', ['user' => $user->cuid, 'fields' => array_keys($validated)]);
    }

    private static function choose(User $user, KnowiiNotificationEmailGroup $group, bool $on): void
    {
        if ($on) {
            NotificationEmailChoice::query()
                ->where('user_id', $user->id)
                ->where('group', $group->value)
                ->where('state', NotificationEmailChoice::STATE_OFF)
                ->delete();

            return;
        }

        NotificationEmailChoice::query()->updateOrCreate(
            ['user_id' => $user->id, 'group' => $group->value],
            ['state' => NotificationEmailChoice::STATE_OFF, 'stopped_by_link_at' => null, 'state_before' => null],
        );
    }
}
