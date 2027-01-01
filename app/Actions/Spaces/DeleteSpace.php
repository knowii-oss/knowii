<?php

namespace App\Actions\Spaces;

use App\Contracts\Spaces\DeletesSpaces;
use App\Events\Spaces\SpaceTreeChanged;
use App\Jobs\PruneUnviewableNotifications;
use App\Models\Event;
use App\Models\Space;
use App\Models\User;
use App\Support\ContentFiles;
use App\Support\RightOfNow;
use App\Support\Rooms\RoomSessions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class DeleteSpace implements DeletesSpaces
{
    private const int ATTEMPTS = 3;

    /**
     * Delete a space and everything in it (the content tables cascade on the space).
     */
    final public function delete(User $user, Space $space): void
    {
        Log::info('Processing request to delete a space', ['space' => $space->cuid]);

        $community = $space->community;

        Gate::forUser($user)->authorize('manageSpaces', $community);
        // A group space stays out of reach of the managers who cannot read it (#1325, ADR 0025)
        Gate::forUser($user)->authorize('view', $space);

        DB::transaction(static function () use ($user, $space): void {
            // The order of rules.md: the community, then the space. The deletion of the community ends first, or waits. The delete
            // can write the row of the community too (its first space), and this is the lock of a write
            RightOfNow::lock($user, 'manageSpaces', $space->community);
            RightOfNow::lockSpace($user, $space, 'view');
            // Another delete at the same moment ends first: this one then finds nothing (404)
            Space::query()->whereKey($space->id)->lockForUpdate()->firstOrFail(['id']);
            // Under the lock and before the rows go: the list holds every file (#1265)
            $files = ContentFiles::ofSpace($space);
            RoomSessions::endWith(Event::query()->where('space_id', $space->id));
            // A try that a deadlock ended can have come to the delete already: the model says "gone", and the row is there
            $space->exists = true;
            $space->delete();
            $files->go();
        }, self::ATTEMPTS);
        // A reported item can go with the space: only the owner and the admins may decide on its case now (#1480)
        PruneUnviewableNotifications::dispatch($community);

        SpaceTreeChanged::dispatch($community->cuid);
    }
}
