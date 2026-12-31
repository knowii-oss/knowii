<?php

namespace App\Actions\Resources;

use App\Actions\Reports\ModerationDecisions;
use App\Actions\Reports\TeamRemovals;
use App\Contracts\Resources\DeletesCommunityResources;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiReportItemKind;
use App\Events\CommunityResources\CommunityResourceDeleted;
use App\Models\CommunityResource;
use App\Models\ModerationCase;
use App\Models\User;
use App\Support\ContentFiles;
use App\Support\RemovalReason;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * The curator, or a moderator of the space who ranks above the curator, deletes a resource (#324, #1394); a resource
 * without a curator also goes with the members who manage the spaces. The database deletes its comments, reactions and
 * captures by cascade; the files go after the commit: the captured article images (with the model), and the shared page with its cover
 * and icon when no other community uses it (#1265).
 *
 * The delete of the resource of another person names the rule and makes a decided case, or decides the open report on it
 * (#1394, TeamRemovals): the curator reads a statement.
 */
class DeleteCommunityResource implements DeletesCommunityResources
{
    final public function delete(User $user, CommunityResource $resource, array $input = []): void
    {
        Gate::forUser($user)->authorize('delete', $resource);
        // The person who added it reads why (#1394). A resource without a curator has nobody to tell
        $curatorId = $resource->curator?->user_id;
        $reason = RemovalReason::forContent($input, $curatorId !== null && $curatorId !== $user->id);
        if ($reason === null) {
            self::apply($user, $resource);

            return;
        }

        TeamRemovals::remove(
            $user, $resource->community, KnowiiReportItemKind::Resource, $resource, $reason, KnowiiModerationContentAction::Removed, false,
            static fn (CommunityResource $locked) => self::apply($user, $locked),
        );
    }

    final public function removeByDecision(User $user, CommunityResource $resource, ModerationCase $case): void
    {
        ModerationDecisions::assertRemoves($user, $case, $resource);

        self::apply($user, $resource);
    }

    private static function apply(User $user, CommunityResource $resource): void
    {
        // Read before the rows go: the event names the space, the cleanup reads the shared page
        $resource->loadMissing(['community', 'space']);
        $event = new CommunityResourceDeleted($resource);

        DB::transaction(static function () use ($resource): void {
            // Another delete at the same moment ends first: this one then finds nothing (404)
            CommunityResource::query()->whereKey($resource->id)->lockForUpdate()->firstOrFail();
            // A try that a deadlock ended can have come to the delete already: the model says "gone", and the row is there
            $resource->exists = true;
            $resource->delete();
            ContentFiles::ofCommunityResource($resource)->go();
        }, TeamRemovals::ATTEMPTS);
        event($event);

        Log::info('Resource deleted', ['resource' => $resource->cuid, 'by' => $user->cuid]);
    }
}
