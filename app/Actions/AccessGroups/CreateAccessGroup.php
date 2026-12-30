<?php

namespace App\Actions\AccessGroups;

use App\Constants;
use App\Contracts\AccessGroups\CreatesAccessGroups;
use App\Events\AccessGroups\AccessGroupsChanged;
use App\Exceptions\BusinessException;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\User;
use App\Support\PersonalCommunities;
use App\Support\PlainText;
use App\Support\RightOfNow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class CreateAccessGroup implements CreatesAccessGroups
{
    /**
     * Create an access group (#1241, ADR 0025): the owner and the admins.
     */
    final public function create(User $user, Community $community, array $input): AccessGroup
    {
        Gate::forUser($user)->authorize('manageAccessGroups', $community);
        PersonalCommunities::refuse($community, PersonalCommunities::NO_ACCESS_GROUPS);

        PlainText::clean($input, ['name'], ['description']);
        /** @var array{name: string, description?: string|null} $validated */
        $validated = Validator::make($input, AccessGroupInputRules::editable($community, true))->validate();

        $group = DB::transaction(static function () use ($user, $community, $validated): AccessGroup {
            // Two creates at once cannot pass the limit
            RightOfNow::lock($user, 'manageAccessGroups', $community);
            if ($community->accessGroups()->count() >= Constants::MAX_ACCESS_GROUPS_PER_COMMUNITY) {
                throw new BusinessException('A community can have at most '.Constants::MAX_ACCESS_GROUPS_PER_COMMUNITY.' access groups');
            }

            return $community->accessGroups()->create([
                'name' => $validated['name'],
                'description' => AccessGroupInputRules::blankToNull($validated['description'] ?? null),
            ]);
        });

        Log::info('Access group created', ['community' => $community->cuid, 'group' => $group->cuid]);
        AccessGroupsChanged::dispatch($community->cuid);

        return $group;
    }
}
