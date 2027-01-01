<?php

namespace App\Support\Rooms;

use App\Models\Event;
use App\Models\ReplayRequest;
use Carbon\CarbonInterface;

/**
 * What one person reads about themselves in the recordings and the replay of one event (OwnRecordings)
 */
final readonly class OwnRecording
{
    /**
     * @param  CarbonInterface|null  $agreedAt  The last yes. Null: they said none
     * @param  CarbonInterface|null  $takenOutAt  Null: a yes of them counts, or there is none
     * @param  bool  $isInReplay  The replay of now shows them. False also when they went out of one that cannot be made again
     * @param  bool  $isInNewer  Only a newer one shows them, which nobody published
     * @param  bool  $isStaying  The replay is made again without somebody else, and they are in the new one too
     * @param  bool  $isLeftOut  The replay has nothing that they sent, and they were there as far as our server knows
     * @param  'published'|'other'|'not_published'|'deleted'|'none'  $replay  What the members have. `other`: a link or a film that the people who run the event added, and nobody
     *                                                                        knows who is in it. `not_published`: also one that is made again, or that failed. `deleted`: there was one
     * @param  bool|null  $canBeMadeAgain  Whether their replay can be made again without them. Null: they are in none
     * @param  bool  $isAlone  Nobody else is in their replay: after "Take me out" there is none
     * @param  bool  $isKeptByTeam  They went out, and the people who run the event still have the film that shows them: it cannot be made again
     * @param  bool  $canManageReplay  They run the event themselves, so they can take the replay back and delete it (EventPolicy::manageReplay)
     * @param  CarbonInterface|null  $goesAt  When that film is deleted, at the latest
     * @param  bool  $areRecordingsGone  The files of each recording that they said yes to are deleted, and not only their own
     * @param  bool  $areFilesDeleted  Nothing of them is in the raw files
     * @param  bool  $canAsk  Whether they can say now that they are in the replay and did not agree (ReplayRequests::mayAsk)
     * @param  ReplayRequest|null  $request  The last time that they said it
     */
    public function __construct(
        public Event $event,
        public ?CarbonInterface $agreedAt,
        public ?CarbonInterface $takenOutAt,
        public bool $isTakenOutByTeam,
        public bool $isInReplay,
        public bool $isInNewer,
        public bool $isStaying,
        public bool $isLeftOut,
        public string $replay,
        public ?bool $canBeMadeAgain,
        public bool $isAlone,
        public bool $isKeptByTeam,
        public bool $canManageReplay,
        public ?CarbonInterface $goesAt,
        public bool $areRecordingsGone,
        public bool $areFilesDeleted,
        public bool $canAsk,
        public ?ReplayRequest $request,
    ) {}
}
