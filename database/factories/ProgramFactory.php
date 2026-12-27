<?php

namespace Database\Factories;

use App\Enums\KnowiiProgramDoor;
use App\Enums\KnowiiProgramState;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\Program;
use Illuminate\Database\Eloquent\Factories\Factory;
use Visus\Cuid2\Cuid2;

/**
 * @extends Factory<Program>
 */
class ProgramFactory extends Factory
{
    /**
     * A draft
     *
     * @return array<string, mixed>
     */
    final public function definition(): array
    {
        return [
            'cuid' => (new Cuid2)->toString(),
            'community_id' => Community::factory(),
            // The slug is generated automatically
            'title' => rtrim($this->faker->sentence(4), '.'),
            'emoji' => null,
            'outcome' => null,
            'description' => null,
            'state' => KnowiiProgramState::Draft,
            'position' => 0,
            'version' => 1,
            'published_at' => null,
            'start_here_for' => null,
            'door' => KnowiiProgramDoor::Members,
            'way_in_name' => null,
            'way_in_url' => null,
        ];
    }

    /**
     * Only the people of these groups can start it. They are groups of the community of the program
     */
    final public function forGroups(AccessGroup ...$groups): static
    {
        return $this->state(['door' => KnowiiProgramDoor::Groups])->afterCreating(static function (Program $program) use ($groups): void {
            foreach ($groups as $group) {
                $program->accessGroups()->attach($group, ['community_id' => $program->community_id]);
            }
        });
    }

    final public function published(): static
    {
        return $this->state(fn () => ['state' => KnowiiProgramState::Published, 'outcome' => 'A small set of notes that you use each day', 'published_at' => now()]);
    }

    final public function archived(): static
    {
        return $this->published()->state(fn () => ['state' => KnowiiProgramState::Archived]);
    }
}
