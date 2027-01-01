<?php

namespace App\Actions\Spaces;

use App\Constants;
use App\Contracts\Spaces\CreatesSpaces;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Events\Spaces\SpaceTreeChanged;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\CommunityUse;
use App\Support\PlainText;
use App\Support\PlanGate;
use App\Support\Positions;
use App\Support\RightOfNow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CreateSpace implements CreatesSpaces
{
    /**
     * Create a space at the end of a space group of the community: the one of the request, else the first one of the
     * navigation. A community without a space group gets one with its first space (#1575).
     */
    final public function create(User $user, Community $community, array $input): Space
    {
        Gate::forUser($user)->authorize('manageSpaces', $community);
        Log::info('Processing request to create a space', ['community' => $community->cuid]);

        PlainText::clean($input, ['name', 'emoji'], ['description']);
        /** @var array{name: string, description?: string|null, emoji?: string|null, type: string, visibility: string, posting_policy?: string, space_group_cuid?: string, access_groups?: list<string>, url?: string, comments_enabled?: bool|int|string} $validated */
        $validated = Validator::make($input, SpaceInputRules::create(), SpaceInputRules::MESSAGES)->validate();
        SpaceInputRules::refusePublicInPersonalCommunity($community, $validated['visibility']);
        SpaceInputRules::refuseCommentsOfOtherTypes(KnowiiSpaceType::from($validated['type']), $validated);

        // Before the plan is asked, for the order of the answers only: a group of nothing is said first. The search under the lock counts
        $namedGroup = isset($validated['space_group_cuid']) ? self::findSpaceGroup($community, $validated['space_group_cuid']) : null;

        $space = DB::transaction(function () use ($user, $community, $namedGroup, $validated) {
            // One new space at a time, before the counts: two people at the last place never both get it
            $gate = PlanGate::lockToCount($community);
            Gate::forUser(RightOfNow::person($user))->authorize('manageSpaces', $gate->community);
            if (CommunityUse::spaces($community) >= Constants::MAX_SPACES_PER_COMMUNITY) {
                throw new BusinessException('A community can have at most '.Constants::MAX_SPACES_PER_COMMUNITY.' spaces');
            }
            $gate->space($user);
            // The group can go while this space waits for the lock. From here on, a delete of the group waits for the space, and
            // is refused then (DeleteSpaceGroup)
            $spaceGroup = $namedGroup === null ? self::firstSpaceGroup($community) : self::findSpaceGroup($community, $namedGroup->cuid, 'for key share');
            $position = Positions::next($spaceGroup->spaces());

            $space = Space::create([
                'community_id' => $community->id,
                'space_group_id' => $spaceGroup->id,
                'name' => trim($validated['name']),
                'description' => self::blankToNull($validated['description'] ?? null),
                'emoji' => self::blankToNull($validated['emoji'] ?? null),
                'type' => $validated['type'],
                'visibility' => $validated['visibility'],
                'posting_policy' => $validated['posting_policy'] ?? KnowiiSpacePostingPolicy::Members->value,
                // Link spaces only (#1294, ADR 0026)
                'url' => isset($validated['url']) ? trim($validated['url']) : null,
                'position' => $position,
                // The comments of a course start on, the ones of a pages space off (#1440, ADR 0097)
                'comments_enabled' => filter_var($validated['comments_enabled'] ?? $validated['type'] === KnowiiSpaceType::Course->value, FILTER_VALIDATE_BOOLEAN),
            ]);
            SpaceAccessGroups::sync($space, $validated['access_groups'] ?? null);

            return $space;
        });

        SpaceTreeChanged::dispatch($community->cuid);

        Log::info('Space created', ['space' => $space->cuid]);

        return $space;
    }

    /**
     * The space group must belong to the same community (never trust a cuid from the client).
     */
    public static function findSpaceGroup(Community $community, string $spaceGroupCuid, ?string $lock = null): SpaceGroup
    {
        $named = $community->spaceGroups()->where('cuid', $spaceGroupCuid);
        $spaceGroup = $lock === null ? $named->first() : $named->lock($lock)->first();

        if ($spaceGroup === null) {
            throw ValidationException::withMessages([
                'space_group_cuid' => 'The space group does not exist in this community',
            ]);
        }

        return $spaceGroup;
    }

    /**
     * WARNING: call it under the lock of the community, so that two first spaces at once make one group
     */
    private static function firstSpaceGroup(Community $community): SpaceGroup
    {
        return $community->spaceGroups()->lock('for key share')->first()
            ?? $community->spaceGroups()->create(['name' => Constants::FIRST_SPACE_GROUP_NAME, 'position' => 0]);
    }

    public static function blankToNull(?string $value): ?string
    {
        return blank($value) ? null : trim((string) $value);
    }
}
