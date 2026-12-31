<?php

namespace App\Support;

use App\Enums\KnowiiCommunityMemberRole;
use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The people who run an event now: the ones who may manage its replay (EventPolicy::manageReplay). The live update of a replay that waits
 * goes to them (#1936), and the message about a film (#1940).
 */
final class EventTeam
{
    /**
     * The policy decides on each of the people who can have the right: the owner, the admins and the host. What it reads of them
     * is loaded for all of them at once: the number of queries does not grow with the admins
     *
     * @return Collection<int, User>
     */
    public static function of(Event $event): Collection
    {
        $community = $event->community;
        $people = $community->users()->wherePivot('role', KnowiiCommunityMemberRole::Admin->value)->get()->push($community->owner);
        if ($event->host !== null) {
            $people->push($event->host);
        }
        $people = $people->unique('id')->values();
        $people->loadMissing(['communities', 'accessGroups']);
        $ids = array_values($people->map(static fn (User $user): int => $user->id)->all());

        return CommunityRoles::withKnownAdmins($community, $ids, static fn (): Collection => $people->filter(static fn (User $user): bool => Gate::forUser($user)->allows('manageReplay', $event))->values());
    }
}
