<?php

namespace Database\Factories;

use App\Enums\KnowiiProgramState;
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
        ];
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
