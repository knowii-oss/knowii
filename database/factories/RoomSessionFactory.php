<?php

namespace Database\Factories;

use App\Enums\KnowiiRoomEndReason;
use App\Models\Event;
use App\Models\RoomSession;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Visus\Cuid2\Cuid2;

/**
 * @extends Factory<RoomSession>
 */
class RoomSessionFactory extends Factory
{
    /**
     * An open session of a new event with a room, that nobody joined yet
     *
     * @return array<string, mixed>
     */
    final public function definition(): array
    {
        return [
            'cuid' => (new Cuid2)->toString(),
            'event_id' => Event::factory()->withRoom(),
            'community_id' => static fn (array $attributes) => Event::query()->whereKey($attributes['event_id'])->value('community_id'),
            'room_name' => Str::lower(Str::random(32)),
            'opened_by_id' => static fn (array $attributes) => Event::query()->whereKey($attributes['event_id'])->value('host_id'),
            'opened_at' => now(),
            'empty_since' => now(),
            'without_host_since' => now(),
        ];
    }

    final public function of(Event $event): static
    {
        return $this->state(fn (): array => ['event_id' => $event->id, 'community_id' => $event->community_id]);
    }

    final public function ended(KnowiiRoomEndReason $reason = KnowiiRoomEndReason::Host): static
    {
        return $this->state(fn (): array => ['ended_at' => now(), 'end_reason' => $reason]);
    }
}
