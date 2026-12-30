<?php

namespace Database\Factories;

use App\Enums\KnowiiRecordingEnd;
use App\Enums\KnowiiRecordingState;
use App\Models\Recording;
use App\Models\RoomSession;
use Illuminate\Database\Eloquent\Factories\Factory;
use Visus\Cuid2\Cuid2;

/**
 * @extends Factory<Recording>
 */
class RecordingFactory extends Factory
{
    /**
     * A recording that runs, in a new session
     *
     * @return array<string, mixed>
     */
    final public function definition(): array
    {
        $of = static fn (string $field) => static fn (array $attributes) => RoomSession::query()->whereKey($attributes['room_session_id'])->value($field);

        return [
            'cuid' => (new Cuid2)->toString(),
            'room_session_id' => RoomSession::factory(),
            'community_id' => $of('community_id'),
            'event_id' => $of('event_id'),
            'room_name' => $of('room_name'),
            'state' => KnowiiRecordingState::Running,
            'started_by_id' => $of('opened_by_id'),
            'first_list' => 1,
            'started_at' => now(),
        ];
    }

    final public function ended(KnowiiRecordingState $state = KnowiiRecordingState::Stopped, KnowiiRecordingEnd $reason = KnowiiRecordingEnd::Asked): static
    {
        return $this->state(fn (): array => ['state' => $state, 'ended_at' => now(), 'stop_reason' => $reason]);
    }
}
