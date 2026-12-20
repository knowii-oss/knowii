<?php

namespace Database\Factories;

use App\Enums\KnowiiReportReason;
use App\Models\ModerationCase;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Visus\Cuid2\Cuid2;

/**
 * @extends Factory<Report>
 */
class ReportFactory extends Factory
{
    /**
     * A report "Spam" of a new account on a new case. The tests name the case and the reporter: `on()` and `by()`.
     *
     * @return array<string, mixed>
     */
    final public function definition(): array
    {
        return [
            'cuid' => (new Cuid2)->toString(),
            'moderation_case_id' => ModerationCase::factory(),
            'community_id' => fn (array $attributes) => ModerationCase::query()->whereKey($attributes['moderation_case_id'])->value('community_id'),
            'reporter_id' => User::factory(),
            'reason' => KnowiiReportReason::Spam,
            'text' => null,
            'good_faith' => false,
        ];
    }

    final public function on(ModerationCase $case): static
    {
        return $this->state(fn () => ['moderation_case_id' => $case->id, 'community_id' => $case->community_id]);
    }

    final public function by(User $user): static
    {
        return $this->state(fn () => ['reporter_id' => $user->id]);
    }
}
