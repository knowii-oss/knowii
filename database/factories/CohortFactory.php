<?php

namespace Database\Factories;

use App\Enums\KnowiiCohortEntry;
use App\Enums\KnowiiCohortState;
use App\Models\AccessGroup;
use App\Models\Cohort;
use App\Models\CohortHost;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\AccessReason;
use App\Support\CohortNotice;
use Illuminate\Database\Eloquent\Factories\Factory;
use Visus\Cuid2\Cuid2;

/**
 * @extends Factory<Cohort>
 */
class CohortFactory extends Factory
{
    /**
     * A draft without a host, which runs today
     *
     * @return array<string, mixed>
     */
    final public function definition(): array
    {
        return [
            'cuid' => (new Cuid2)->toString(),
            'community_id' => Community::factory(),
            'program_id' => static fn (array $attributes) => Program::factory()->published()->state(['community_id' => $attributes['community_id']]),
            // The slug is generated automatically
            'title' => rtrim($this->faker->sentence(3), '.'),
            'state' => KnowiiCohortState::Draft,
            'entry' => KnowiiCohortEntry::Named,
            'starts_on' => now()->subDays(7)->toDateString(),
            'ends_on' => now()->addDays(30)->toDateString(),
            'entry_until' => null,
            'time_zone' => 'Europe/Brussels',
            'places' => null,
            'opened_at' => null,
        ];
    }

    /**
     * With its access group, as the one writer makes it
     */
    final public function configure(): static
    {
        return $this->afterCreating(static function (Cohort $cohort): void {
            AccessGroup::query()->create(['community_id' => $cohort->community_id, 'name' => 'Cohort '.$cohort->cuid, 'cohort_id' => $cohort->id]);
        });
    }

    final public function of(Program $program): static
    {
        return $this->state(['program_id' => $program->id, 'community_id' => $program->community_id]);
    }

    final public function open(): static
    {
        return $this->state(['state' => KnowiiCohortState::Open, 'opened_at' => now()]);
    }

    final public function closed(): static
    {
        return $this->open()->state(['state' => KnowiiCohortState::Closed]);
    }

    /**
     * Every member of the community knows of it while it is open
     */
    final public function byTheDoor(): static
    {
        return $this->state(['entry' => KnowiiCohortEntry::Door]);
    }

    final public function ended(): static
    {
        return $this->state(['starts_on' => now()->subDays(40)->toDateString(), 'ends_on' => now()->subDays(3)->toDateString()]);
    }

    /**
     * These members lead it, with the access of a host
     */
    final public function hostedBy(User ...$hosts): static
    {
        return $this->afterCreating(static function (Cohort $cohort) use ($hosts): void {
            foreach ($hosts as $host) {
                CohortHost::query()->create(['cohort_id' => $cohort->id, 'community_id' => $cohort->community_id, 'user_id' => $host->id, 'added_at' => now()]);
                AccessGroupMemberships::give($cohort->accessGroup, $host, AccessReason::cohort($cohort->id));
            }
        });
    }

    /**
     * These members said yes to it, with the access of a person who is in it
     */
    final public function havingIn(User ...$people): static
    {
        return $this->afterCreating(static function (Cohort $cohort) use ($people): void {
            foreach ($people as $person) {
                CohortMember::query()->create(['cohort_id' => $cohort->id, 'community_id' => $cohort->community_id, 'user_id' => $person->id, 'notice_at' => now(), 'notice_version' => CohortNotice::VERSION, 'entered_at' => now()]);
                AccessGroupMemberships::give($cohort->accessGroup, $person, AccessReason::cohort($cohort->id));
            }
        });
    }

    /**
     * A place is kept for each of these members
     */
    final public function keepingPlacesFor(User ...$people): static
    {
        return $this->afterCreating(static function (Cohort $cohort) use ($people): void {
            foreach ($people as $person) {
                CohortPlace::query()->create(['cohort_id' => $cohort->id, 'community_id' => $cohort->community_id, 'user_id' => $person->id, 'given_at' => now()]);
            }
        });
    }
}
