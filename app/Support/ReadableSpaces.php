<?php

namespace App\Support;

use App\Models\Space;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Which spaces of a set a person can read (#1861). The rule stays in one place, `SpacePolicy::view`: this class asks it for
 * each space, with a fixed number of queries. The access groups, the space groups and the communities of the spaces load
 * once, and the roles of the person are read once.
 */
final class ReadableSpaces
{
    /**
     * The spaces of the set that the person can read, by id. The spaces may be of several communities. Null: a visitor.
     * A relation that is already loaded is not read again: a caller that knows the community of the spaces sets it first.
     *
     * @param  Collection<int, Space>  $spaces
     * @return Collection<int, Space>
     */
    public static function among(?User $reader, Collection $spaces): Collection
    {
        if ($spaces->isEmpty()) {
            return new Collection;
        }

        $spaces->loadMissing(['community', 'accessGroups', 'spaceGroup.accessGroups']);
        $gate = Gate::forUser($reader);
        $readable = static fn (): Collection => $spaces->filter(static fn (Space $space): bool => $gate->allows('view', $space))->keyBy('id');
        if ($reader === null) {
            return $readable();
        }

        $communities = [];
        foreach ($spaces as $space) {
            $communities[$space->community_id] = $space->community;
        }

        return CommunityRoles::withKnownAdminsIn($communities, [$reader->id], $readable);
    }
}
