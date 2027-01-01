<?php

namespace App\Actions\Programs;

use App\Enums\KnowiiProgramDoor;
use App\Exceptions\BusinessException;
use App\Models\AccessGroup;
use App\Models\Program;
use App\Support\CohortGroups;

/**
 * The door of a program and the link for the people whom it does not let in (#1867, ADR 0085): the one place that writes
 * them. Who can start a program is in ProgramPolicy::start.
 */
final class ProgramDoor
{
    public const string NO_SUCH_GROUP = 'An access group does not exist in this community';

    public const string WAY_IN_WITHOUT_ADDRESS = 'Write the web address of the link';

    public const string WAY_IN_WITHOUT_WORDS = 'Write the words of the link';

    /**
     * The link of a program that holds the new values of a save and is not stored yet. A program for every member has none
     *
     * @throws BusinessException
     */
    public static function setWayIn(Program $program): void
    {
        if ($program->door === KnowiiProgramDoor::Members) {
            $program->fill(['way_in_name' => null, 'way_in_url' => null]);
        }
        [$field, $message] = match (true) {
            $program->way_in_name !== null && $program->way_in_url === null => ['way_in_url', self::WAY_IN_WITHOUT_ADDRESS],
            $program->way_in_name === null && $program->way_in_url !== null => ['way_in_name', self::WAY_IN_WITHOUT_WORDS],
            default => [null, ''],
        };
        if ($field !== null) {
            throw new BusinessException($message, errors: [$field => [$message]]);
        }
    }

    /**
     * Inside the transaction of a save, with the new door on the program. A program for every member has no group.
     *
     * @param  list<string>|null  $groupCuids  The whole list of the groups. Null: they stay
     * @return bool Whether the groups changed
     *
     * @throws BusinessException
     */
    public static function writeGroups(Program $program, ?array $groupCuids): bool
    {
        if ($program->door === KnowiiProgramDoor::Members) {
            $groupCuids = [];
        }
        if ($groupCuids === null) {
            return false;
        }

        $groupCuids = array_values(array_unique($groupCuids));
        // Locked against a delete of one of them until the end of the save
        $ids = $groupCuids === [] ? [] : AccessGroup::query()->ofPeople()->where('community_id', $program->community_id)->whereIn('cuid', $groupCuids)->orderBy('id')->lock('for key share')->pluck('id')->all();
        if (count($ids) !== count($groupCuids)) {
            CohortGroups::refuseIn($program->community, $groupCuids);
            throw new BusinessException(self::NO_SUCH_GROUP, errors: ['access_groups' => [self::NO_SUCH_GROUP]]);
        }
        $changes = $program->accessGroups()->syncWithPivotValues($ids, ['community_id' => $program->community_id]);
        $program->unsetRelation('accessGroups');

        return $changes['attached'] !== [] || $changes['detached'] !== [];
    }
}
