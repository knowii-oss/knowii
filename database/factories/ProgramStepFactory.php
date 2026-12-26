<?php

namespace Database\Factories;

use App\Enums\KnowiiProgramStepKind;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use Illuminate\Database\Eloquent\Factories\Factory;
use Visus\Cuid2\Cuid2;

/**
 * @extends Factory<ProgramStep>
 */
class ProgramStepFactory extends Factory
{
    /**
     * A required step to a web address
     *
     * @return array<string, mixed>
     */
    final public function definition(): array
    {
        return [
            'cuid' => (new Cuid2)->toString(),
            'program_stage_id' => ProgramStage::factory(),
            'program_id' => fn (array $attributes) => ProgramStage::query()->whereKey($attributes['program_stage_id'])->value('program_id'),
            'community_id' => fn (array $attributes) => ProgramStage::query()->whereKey($attributes['program_stage_id'])->value('community_id'),
            'position' => 0,
            'kind' => KnowiiProgramStepKind::Link,
            'page_id' => null,
            'url' => 'https://example.com/'.$this->faker->slug(2),
            'title' => 'Watch the introduction',
            'minutes' => null,
            'required' => true,
            'only_if' => null,
        ];
    }

    /**
     * Put the step in the given stage (its program and its community).
     */
    final public function inStage(ProgramStage $stage): static
    {
        return $this->state(fn () => ['program_stage_id' => $stage->id, 'program_id' => $stage->program_id, 'community_id' => $stage->community_id]);
    }

    /**
     * A step to a page or to a lesson, with the title of its target. Null: the target was deleted
     */
    final public function toPage(?Page $page): static
    {
        return $this->to(KnowiiProgramStepKind::Page, $page);
    }

    /**
     * A step of this kind, with the title of its target. Null: the target was deleted
     */
    final public function to(KnowiiProgramStepKind $kind, Page|Space|Event|CommunityResource|null $target): static
    {
        return $this->state(fn () => ['kind' => $kind, (string) $kind->column() => $target?->id, 'url' => null, 'title' => null]);
    }
}
