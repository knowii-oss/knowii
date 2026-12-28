<?php

namespace Database\Factories;

use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiSpaceType;
use App\Models\Event;
use App\Models\Replay;
use App\Models\Space;
use App\Models\User;
use App\Support\Markdown;
use Illuminate\Database\Eloquent\Factories\Factory;
use Visus\Cuid2\Cuid2;

/**
 * @extends Factory<Event>
 */
class EventFactory extends Factory
{
    /**
     * A published event of one hour, a week from now, in Brussels time
     *
     * @return array<string, mixed>
     */
    final public function definition(): array
    {
        $body = $this->faker->paragraphs(2, true);
        $start = now()->addWeek()->startOfHour();

        return [
            'cuid' => (new Cuid2)->toString(),
            'title' => rtrim($this->faker->sentence(4), '.'),
            'body' => $body,
            'body_html' => fn (array $attributes) => Markdown::render(is_string($attributes['body']) ? $attributes['body'] : $body),
            'starts_at' => $start,
            'ends_at' => $start->copy()->addHour(),
            'time_zone' => 'Europe/Brussels',
            'meeting_url' => 'https://meet.example.com/'.$this->faker->lexify('???-????-???'),
            // An event with a live room has no meeting address: withRoom()
            'has_room' => false,
            'place' => null,
            'location_visibility' => KnowiiEventLocationVisibility::Members,
            // No limit of places and no replay (#1515)
            'capacity' => null,
            'replay_expected' => false,
            'state' => KnowiiEventState::Published,
            'sequence' => 0,
            'space_id' => Space::factory()->state(['type' => KnowiiSpaceType::Events]),
            'community_id' => fn (array $attributes) => Space::query()->whereKey($attributes['space_id'])->value('community_id'),
            'host_id' => User::factory(),
            // The host created it, unless a test says who did (createdBy)
            'created_by' => static fn (array $attributes) => $attributes['host_id'],
        ];
    }

    /**
     * The account that created the event, when it is not its host (ADR 0053 point 5)
     */
    final public function createdBy(?User $creator): static
    {
        return $this->state(fn () => ['created_by' => $creator?->id]);
    }

    /**
     * Put the event in the given space (and its community).
     */
    final public function inSpace(Space $space): static
    {
        return $this->state(fn () => ['space_id' => $space->id, 'community_id' => $space->community_id]);
    }

    final public function hostedBy(?User $host): static
    {
        return $this->state(fn () => ['host_id' => $host?->id]);
    }

    final public function draft(): static
    {
        return $this->state(fn () => ['state' => KnowiiEventState::Draft]);
    }

    final public function cancelled(): static
    {
        return $this->state(fn () => ['state' => KnowiiEventState::Cancelled]);
    }

    /**
     * The event takes place in a live room, in place of a meeting address
     */
    final public function withRoom(): static
    {
        return $this->state(fn () => ['has_room' => true, 'meeting_url' => null]);
    }

    /**
     * The event has this link as its replay
     */
    final public function withReplay(string $url, bool $published = true): static
    {
        return $this->afterCreating(static function (Event $event) use ($url, $published): void {
            Replay::factory()->of($event)->create(['url' => $url, 'published_at' => $published ? now() : null]);
        });
    }

    /**
     * An event that ended a week ago
     */
    final public function past(): static
    {
        return $this->state(fn () => ['starts_at' => now()->subWeek()->startOfHour(), 'ends_at' => now()->subWeek()->startOfHour()->addHour()]);
    }
}
