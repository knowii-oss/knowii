<?php

namespace Database\Factories;

use App\Models\Program;
use App\Models\ProgramStage;
use Illuminate\Database\Eloquent\Factories\Factory;
use Visus\Cuid2\Cuid2;

/**
 * @extends Factory<ProgramStage>
 */
class ProgramStageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    final public function definition(): array
    {
        return [
            'cuid' => (new Cuid2)->toString(),
            'program_id' => Program::factory(),
            'community_id' => fn (array $attributes) => Program::query()->whereKey($attributes['program_id'])->value('community_id'),
            'position' => 0,
            'title' => null,
            'text' => null,
            'result' => null,
        ];
    }

    /**
     * Put the stage in the given program (and its community).
     */
    final public function ofProgram(Program $program): static
    {
        return $this->state(fn () => ['program_id' => $program->id, 'community_id' => $program->community_id]);
    }
}
