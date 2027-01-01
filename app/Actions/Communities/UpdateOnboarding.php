<?php

namespace App\Actions\Communities;

use App\Constants;
use App\Contracts\Communities\UpdatesOnboarding;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceType;
use App\Events\AccessGroups\AccessGroupsChanged;
use App\Exceptions\ConflictException;
use App\Models\AccessGroup;
use App\Models\AccessGroupRule;
use App\Models\Community;
use App\Models\Space;
use App\Models\User;
use App\Support\CohortGroups;
use App\Support\InvitationGrants;
use App\Support\RightOfNow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class UpdateOnboarding implements UpdatesOnboarding
{
    public const string FIELD_ACCESS_GROUPS = 'access_groups';

    public const string FIELD_LANDING_SPACE = 'landing_space';

    /**
     * The setting that the client read before the change. Optional: without it, the request replaces what is stored
     */
    public const string FIELD_EXPECTED = 'expected';

    public const string CHANGED_MEANWHILE = 'Another person changed this setting in the meantime. Nothing was saved';

    public const string PERSONAL_COMMUNITY = 'Nobody joins a personal community';

    public const string FED_BY_RULE = 'A group that an entitlement rule feeds cannot go to every new member';

    public const string NO_SUCH_SPACE = 'No space of the community matches';

    public const string LINK_SPACE = 'A link space cannot be the landing space';

    /**
     * The transaction runs again after a deadlock or a serialization failure, up to this number of times in all, as the
     * joins by an invitation and by an invite link do
     */
    public const int ATTEMPTS = 3;

    private const string EXPECTED_ACCESS_GROUPS = self::FIELD_EXPECTED.'.'.self::FIELD_ACCESS_GROUPS;

    private const string EXPECTED_LANDING_SPACE = self::FIELD_EXPECTED.'.'.self::FIELD_LANDING_SPACE;

    public const string NOT_A_CUID = 'Name it by its cuid';

    /**
     * Replace the setting "New members" of a shared community (PUT, #1398, ADR 0083): the access groups that every new
     * member gets (the mark `for_new_members`) and the landing space. The owner and the admins. A change applies to the
     * joins from now on and never to the members who are already here.
     *
     * With `expected`, the setting that the client read, the change is saved only when the stored setting is still the same:
     * of two people who save at the same moment, the second one reads the setting of the first one (409) and decides again.
     *
     * The order of the refusals: the right (403); the shape of the body (400); a personal API token without `groups:write`
     * whose list of groups differs from the stored one (403); a stored setting that is not the expected one (409); a
     * personal community (400 on `community`); a group that is not of the community, then a group that an entitlement rule
     * feeds (400 on its place, `access_groups.2`); a space that is not of the community or a link space (400 on
     * `landing_space`). The rights come first.
     *
     * The locks, in this order, in one transaction: the community row `FOR UPDATE` (it waits for the lock
     * of each way in, and each way in waits for it), then every access group of the community `FOR UPDATE`, then the
     * chosen space `FOR KEY SHARE`. The checks of the groups and of the space run after the locks.
     * SetAccessGroupRules takes the same lock on the row of a group first in its transaction, so the mark and the rules
     * of a group change under one lock: a rule that commits first is read here, and a rule that comes later clears the
     * mark that this transaction wrote.
     *
     * @throws AuthorizationException
     * @throws ConflictException
     * @throws ValidationException
     */
    final public function update(User $user, Community $community, array $input): Community
    {
        Gate::forUser($user)->authorize('manageOnboarding', $community);

        // The raw list is capped before its items are read: twice the limit of the groups leaves room for duplicates. Each
        // item is a cuid, so the setting compares access groups by their cuid
        /** @var array{access_groups: list<string>, landing_space: string|null, expected?: array{access_groups: list<string>, landing_space: string|null}} $validated */
        $validated = Validator::make($input, [
            self::FIELD_ACCESS_GROUPS => ['present', 'array', 'list', 'max:'.InvitationGrants::MAX_RAW_ACCESS_GROUPS],
            self::FIELD_ACCESS_GROUPS.'.*' => ['bail', 'string', 'regex:'.Constants::CUID_PATTERN],
            self::FIELD_LANDING_SPACE => ['present', 'nullable', 'bail', 'string', 'regex:'.Constants::CUID_PATTERN],
            self::FIELD_EXPECTED => ['sometimes', 'array:'.self::FIELD_ACCESS_GROUPS.','.self::FIELD_LANDING_SPACE],
            self::EXPECTED_ACCESS_GROUPS => ['present_with:'.self::FIELD_EXPECTED, 'array', 'list', 'max:'.InvitationGrants::MAX_RAW_ACCESS_GROUPS],
            self::EXPECTED_ACCESS_GROUPS.'.*' => ['bail', 'string', 'regex:'.Constants::CUID_PATTERN],
            self::EXPECTED_LANDING_SPACE => ['present_with:'.self::FIELD_EXPECTED, 'nullable', 'bail', 'string', 'regex:'.Constants::CUID_PATTERN],
        ], [
            self::FIELD_ACCESS_GROUPS.'.*.regex' => self::NOT_A_CUID,
            self::FIELD_LANDING_SPACE.'.regex' => self::NOT_A_CUID,
            self::EXPECTED_ACCESS_GROUPS.'.*.regex' => self::NOT_A_CUID,
            self::EXPECTED_LANDING_SPACE.'.regex' => self::NOT_A_CUID,
        ])->validate();
        $requested = $validated[self::FIELD_ACCESS_GROUPS];
        $spaceCuid = $validated[self::FIELD_LANDING_SPACE];
        $expected = $validated[self::FIELD_EXPECTED] ?? null;

        [$changed, $space] = DB::transaction(static function () use ($user, $community, $requested, $spaceCuid, $expected): array {
            // The row and the right of now
            $locked = RightOfNow::lock($user, 'manageOnboarding', $community, isAlone: true);
            $groups = AccessGroup::query()->ofPeople()->where('community_id', $community->id)->orderBy('id')->lockForUpdate()->get();
            $byCuid = $groups->keyBy('cuid');

            // The stored marks and the request, both as cuids
            /** @var list<string> $stored */
            $stored = $groups->filter(static fn (AccessGroup $group): bool => $group->for_new_members)->pluck('cuid')->values()->all();
            $wanted = array_values(array_unique($requested, SORT_STRING));
            $marksChanged = ! self::sameCuids($wanted, $stored);

            if ($marksChanged && ! InvitationGrants::tokenAllows($user, InvitationGrants::GROUPS_ABILITY)) {
                throw new AuthorizationException(InvitationGrants::CANNOT_GIVE_ACCESS_GROUPS);
            }
            // The rights come first, then the comparison of the state
            if ($expected !== null && ! self::isStored($expected, $stored, $locked)) {
                throw new ConflictException(self::CHANGED_MEANWHILE);
            }
            if ($community->visibility === KnowiiCommunityVisibility::Personal) {
                throw ValidationException::withMessages(['community' => self::PERSONAL_COMMUNITY]);
            }

            foreach ($requested as $index => $cuid) {
                if (! $byCuid->has($cuid)) {
                    CohortGroups::refuseIn($community, [$cuid]);
                    throw ValidationException::withMessages([self::FIELD_ACCESS_GROUPS.'.'.$index => InvitationGrants::NO_SUCH_ACCESS_GROUP]);
                }
            }
            // Every cuid is a group of the community now: the writes use their ids
            $ids = [];
            foreach ($wanted as $cuid) {
                $group = $byCuid->get($cuid);
                if ($group instanceof AccessGroup) {
                    $ids[] = $group->id;
                }
            }
            // The rules are read whether the feature of ADR 0047 is on or not
            $fed = $ids === [] ? [] : AccessGroupRule::query()->whereIn('access_group_id', $ids)->distinct()->pluck('access_group_id')->all();
            foreach ($requested as $index => $cuid) {
                if (in_array($byCuid->get($cuid)?->id, $fed, true)) {
                    throw ValidationException::withMessages([self::FIELD_ACCESS_GROUPS.'.'.$index => self::FED_BY_RULE]);
                }
            }

            $space = null;
            if ($spaceCuid !== null) {
                $space = Space::query()->where('community_id', $community->id)->where('cuid', $spaceCuid)->lock('for key share')->first();
                if ($space === null) {
                    throw ValidationException::withMessages([self::FIELD_LANDING_SPACE => self::NO_SUCH_SPACE]);
                }
                if ($space->type === KnowiiSpaceType::Link) {
                    throw ValidationException::withMessages([self::FIELD_LANDING_SPACE => self::LINK_SPACE]);
                }
            }

            if ($marksChanged) {
                AccessGroup::query()->where('community_id', $community->id)->whereIn('id', $ids)->where('for_new_members', false)->update(['for_new_members' => true]);
                AccessGroup::query()->where('community_id', $community->id)->whereNotIn('id', $ids)->where('for_new_members', true)->update(['for_new_members' => false]);
            }

            // The value read under the lock decides whether the column changes
            $community->setRawAttributes([...$community->getAttributes(), 'landing_space_id' => $locked->landing_space_id], true);
            $community->landing_space_id = $space?->id;
            $landingChanged = $community->isDirty('landing_space_id');
            $community->save();

            return [$marksChanged || $landingChanged, $space];
        }, self::ATTEMPTS);

        Log::info('Setting of new members updated', [
            'community' => $community->cuid,
            'access_groups' => count(array_unique($requested)),
            'landing_space' => $space?->cuid,
        ]);
        // The open settings pages load the setting again, also when only the landing space changed
        if ($changed) {
            AccessGroupsChanged::dispatch($community->cuid);
        }

        return $community;
    }

    /**
     * Whether the setting that the client read is the stored one, read under the lock of the community
     *
     * @param  array{access_groups: list<string>, landing_space: string|null}  $expected
     * @param  list<string>  $storedGroups
     */
    private static function isStored(array $expected, array $storedGroups, Community $locked): bool
    {
        $landingSpace = $locked->landing_space_id === null ? null : Space::query()->whereKey($locked->landing_space_id)->value('cuid');

        return $expected[self::FIELD_LANDING_SPACE] === $landingSpace
            && self::sameCuids(array_values(array_unique($expected[self::FIELD_ACCESS_GROUPS], SORT_STRING)), $storedGroups);
    }

    /**
     * Whether two lists of cuids hold the same cuids, in any order, compared as strings
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function sameCuids(array $a, array $b): bool
    {
        sort($a, SORT_STRING);
        sort($b, SORT_STRING);

        return $a === $b;
    }
}
