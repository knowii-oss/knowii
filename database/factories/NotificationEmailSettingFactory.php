<?php

namespace Database\Factories;

use App\Enums\KnowiiNotificationEmailRhythm;
use App\Models\NotificationEmailSetting;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NotificationEmailSetting>
 */
class NotificationEmailSettingFactory extends Factory
{
    /**
     * The defaults of an account
     *
     * @return array<string, mixed>
     */
    final public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'rhythm' => KnowiiNotificationEmailRhythm::Soon,
            'quiet_from' => NotificationEmailSetting::DEFAULT_QUIET_FROM,
            'quiet_until' => NotificationEmailSetting::DEFAULT_QUIET_UNTIL,
            'paused_until' => null,
        ];
    }

    final public function rhythm(KnowiiNotificationEmailRhythm $rhythm): static
    {
        return $this->state(fn () => ['rhythm' => $rhythm]);
    }

    final public function quiet(string $from, string $until): static
    {
        return $this->state(fn () => ['quiet_from' => $from, 'quiet_until' => $until]);
    }

    final public function withoutQuietHours(): static
    {
        return $this->quiet('00:00', '00:00');
    }

    final public function pausedUntil(CarbonInterface $until): static
    {
        return $this->state(fn () => ['paused_until' => $until]);
    }
}
