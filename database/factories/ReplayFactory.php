<?php

namespace Database\Factories;

use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Models\Community;
use App\Models\Event;
use App\Models\Replay;
use App\Support\Films\MediaDisk;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Replay>
 */
class ReplayFactory extends Factory
{
    /**
     * A published link of a new event that is over
     *
     * @return array<string, mixed>
     */
    final public function definition(): array
    {
        return [
            'event_id' => Event::factory()->past(),
            'community_id' => fn (array $attributes) => Event::query()->whereKey($attributes['event_id'])->value('community_id'),
            'source' => KnowiiReplaySource::Link,
            'url' => 'https://replays.example.com/'.$this->faker->lexify('????????'),
            'state' => KnowiiReplayState::Ready,
            'published_at' => now(),
        ];
    }

    final public function of(Event $event): static
    {
        return $this->state(fn () => ['event_id' => $event->id, 'community_id' => $event->community_id]);
    }

    /**
     * Only the people who run the event see it
     */
    final public function unpublished(): static
    {
        return $this->state(fn () => ['published_at' => null]);
    }

    /**
     * The team said that there is no replay
     */
    final public function none(): static
    {
        return $this->state(fn () => ['source' => null, 'url' => null, 'state' => KnowiiReplayState::None, 'published_at' => null]);
    }

    /**
     * A film in a location of the server
     */
    final public function film(KnowiiReplaySource $source = KnowiiReplaySource::Recording): static
    {
        return $this->state(fn () => [
            'source' => $source,
            'url' => null,
            'disk' => MediaDisk::DISK,
            'path' => static fn (array $attributes): string => MediaDisk::FILMS.'/'.Community::query()->whereKey($attributes['community_id'])->value('cuid').'/'.Str::random(40).'.mp4',
            'size_bytes' => 1_000_000,
            'duration_ms' => 3_600_000,
        ]);
    }
}
