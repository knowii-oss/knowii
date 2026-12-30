<?php

namespace App\Actions\Communities;

use App\Contracts\Communities\UpdatesModeratorPermissions;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModeratorPermission;
use App\Jobs\PruneUnviewableNotifications;
use App\Models\Community;
use App\Models\User;
use App\Support\LiveConnections;
use App\Support\PersonalCommunities;
use App\Support\RightOfNow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class UpdateModeratorPermissions implements UpdatesModeratorPermissions
{
    /**
     * Switch some rights of the moderators of a community (PATCH): owner and admins (#1240, ADR 0017).
     */
    final public function update(User $user, Community $community, array $input): Community
    {
        Gate::forUser($user)->authorize('manageModeratorPermissions', $community);
        PersonalCommunities::refuse($community, PersonalCommunities::NO_MODERATORS);

        $rules = [];
        foreach (KnowiiModeratorPermission::cases() as $permission) {
            $rules[$permission->value] = ['sometimes', 'boolean'];
        }

        /** @var array<string, bool> $validated */
        $validated = Validator::make($input, $rules)->validate();

        // The rights of now: another person can have switched one since this request read them
        [$community, $before, $permissions] = DB::transaction(static function () use ($user, $community, $validated): array {
            $now = RightOfNow::lock($user, 'manageModeratorPermissions', $community);
            $before = $now->moderatorPermissions();
            $permissions = $before;
            foreach ($validated as $key => $value) {
                $permissions[$key] = (bool) $value;
            }
            $now->update(['moderator_permissions' => $permissions]);

            return [$now, $before, $permissions];
        });

        Log::info('Moderator rights updated', ['community' => $community->cuid, 'permissions' => $permissions]);

        // A right that goes off: the live connections of the moderators end (ADR 0075)
        $wentOff = array_filter(array_keys($before), static fn (string $key): bool => $before[$key] && ! ($permissions[$key] ?? false));
        if ($wentOff !== []) {
            /** @var list<string> $moderators */
            $moderators = $community->users()->wherePivot('role', KnowiiCommunityMemberRole::Moderator)->pluck('users.cuid')->all();
            LiveConnections::endFor(...$moderators);
        }
        // Without "delete content", the moderators decide on no report: their lines about new reports go (#1480)
        if (in_array(KnowiiModeratorPermission::DeleteContent->value, $wentOff, true)) {
            PruneUnviewableNotifications::dispatch($community);
        }

        return $community;
    }
}
