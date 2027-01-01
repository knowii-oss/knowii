<?php

namespace App\Http\Resources;

use App\Support\Rooms\OwnRecording;
use Illuminate\Http\Request;

/**
 * What the current user reads about themselves in the replay of an event (#1941): their yes, and their "I did not agree". Only this person reads it: never put it in an answer for somebody else.
 *
 * WARNING: aligned with userRecordingSchema (user-recording.schema.ts)
 *
 * @mixin OwnRecording
 */
class UserRecordingResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var OwnRecording $own */
        $own = $this->resource;

        return [
            // The cuid of the event: the address of "Take me out"
            'event' => $own->event->cuid,
            'title' => $own->event->title,
            'starts_at' => $own->event->starts_at,
            'community' => ['cuid' => $own->event->community->cuid, 'name' => $own->event->community->name],
            // The last yes. Null: you said none
            'agreed_at' => $own->agreedAt,
            // Null: your yes counts, or there is none
            'taken_out_at' => $own->takenOutAt,
            'taken_out_by_team' => $own->isTakenOutByTeam,
            // published, other (a link or a film that the team added: nobody knows who is in it), not_published, deleted or none
            'replay' => $own->replay,
            'in_the_replay' => $own->isInReplay,
            // Only a newer one shows you, and no member can watch it
            'in_a_newer_replay' => $own->isInNewer,
            // The replay is made again without somebody else, and you are in the new one too
            'stays_in_it' => $own->isStaying,
            // You were there as far as our server knows, and nothing that you sent is in the replay. It keeps no list of who came
            'left_out' => $own->isLeftOut,
            // Whether the replay, or else the newer one, can be made again without you. Null: you are in none
            'can_be_made_again' => $own->canBeMadeAgain,
            // Nobody else is in the replay: after you, there is none
            'is_alone' => $own->isAlone,
            // You went out, and it could not be made again: the people who run the event still have the film that shows you
            'kept_by_team' => $own->isKeptByTeam,
            // You run this event, so you can take its replay back and delete it yourself
            'can_manage_replay' => $own->canManageReplay,
            // That film is deleted then, at the latest. Null: there is none
            'goes_at' => $own->goesAt,
            // Nothing of you is in the raw files of the recordings
            'files_deleted' => $own->areFilesDeleted,
            // You can say that you are in this replay and did not agree
            'can_ask' => $own->canAsk,
            // The last time that you said it. Without an answer the replay goes offline at `due_at`. The answer is taken_out, not_in_it (with the reason) or gone
            'request' => $own->request === null ? null : [
                'sent_at' => $own->request->created_at, 'due_at' => $own->request->due_at, 'answer' => $own->request->answer?->value, 'reason' => $own->request->reason,
            ],
        ];
    }
}
