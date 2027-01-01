<?php

use App\Constants;
use App\Support\AccessReasonFor;

/*
 * One class writes who is in an access group and why (#1452, ADR 0088): AccessGroupMemberships keeps `access_group_members`
 * and `access_group_grants` together. Every other file of this list reads them. A new file goes in the list only when it
 * reads; a write goes in the one writer.
 */

/**
 * The files of the application whose code matches, relative to the root
 *
 * @return list<string>
 */
function accessGroupFiles(string $pattern): array
{
    $root = dirname(__DIR__, 2);
    $files = [];
    foreach (['app', 'routes', 'bootstrap'] as $place) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$place, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            // Without the comments: a text can name a table
            $code = implode('', array_map(
                static fn (PhpToken $token): string => in_array($token->id, [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token->text,
                PhpToken::tokenize((string) file_get_contents($file->getPathname())),
            ));
            if (preg_match($pattern, $code) === 1) {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
    }
    sort($files);

    return $files;
}

test('only these files read who is in a group and why', function () {
    expect(accessGroupFiles('/\b(AccessGroupMember|AccessGroupGrant|access_group_members|access_group_grants)\b/'))->toBe([
        'app/Actions/AccessGroups/ChangeAccessEnd.php',
        'app/Actions/AccessGroups/EndAccessReason.php',
        'app/Actions/Communities/ExportCommunity.php',
        'app/Actions/Entitlements/SyncEntitlementRules.php',
        'app/Actions/Retention/PruneExpiredData.php',
        'app/Actions/Users/ExportUser.php',
        'app/Contracts/AccessGroups/ChangesAccessEnds.php',
        'app/Contracts/AccessGroups/EndsAccessReasons.php',
        'app/Http/Controllers/API/AccessGrantApiController.php',
        'app/Http/Controllers/API/AccessGroupApiController.php',
        'app/Mail/AccessEndsSoon.php',
        'app/Models/AccessGroup.php',
        'app/Models/AccessGroupGrant.php',
        'app/Models/AccessGroupMember.php',
        'app/Models/Community.php',
        'app/Models/Notification.php',
        'app/Support/AccessEnd.php',
        'app/Support/AccessEndMailWords.php',
        'app/Support/AccessEndMails.php',
        'app/Support/AccessGroupMemberships.php',
        'app/Support/AccessNotices.php',
        'app/Support/AccessReasonFor.php',
        'app/Support/AccessReminders.php',
        'app/Support/SpaceReaders.php',
        'app/Traits/HasCommunities.php',
    ]);
});

test('only one class writes who is in a group and why', function () {
    $write = '(create|insert|insertOrIgnore|upsert|update|updateOrCreate|firstOrCreate|delete|forceDelete|save|truncate|increment|decrement)';
    $table = '(AccessGroupMember::|AccessGroupGrant::|[\'"]access_group_(members|grants)[\'"])';
    $relation = '(accessGroups|members|grants|accessGroupGrants)\(\)';

    expect(accessGroupFiles("/{$table}[^;]*->{$write}\\(/"))->toBe(['app/Support/AccessGroupMemberships.php'])
        ->and(accessGroupFiles('/insert\s+into\s+access_group_(members|grants)|update\s+access_group_(members|grants)|delete\s+from\s+access_group_(members|grants)/i'))->toBe([])
        // The groups of a person and the people of a group are relations: they are never written through
        ->and(accessGroupFiles("/(\\\$this|\\\$group|\\\$accessGroup|\\\$user|\\\$member|\\\$person)->{$relation}[^;]*->(attach|detach|sync|syncWithoutDetaching|toggle|{$write})\\(/"))->toBe([]);
});

test('a file that reads the groups by their model leaves the ones of the cohorts out, or is in this list (#2062)', function () {
    // These read groups by their ids, lock them, or are about the groups of the cohorts. A list of groups for a person is never here
    expect(accessGroupFiles('/AccessGroup::query\(\)(?!->ofPeople\(\))/'))->toBe([
        'app/Actions/AccessGroups/SetAccessGroupRules.php',
        'app/Actions/Cohorts/CreateCohort.php',
        'app/Actions/Communities/UpdateOnboarding.php',
        'app/Actions/InviteLinks/InviteLinkInputRules.php',
        'app/Models/Community.php',
        'app/Support/AccessDates.php',
        'app/Support/AccessGroupMemberships.php',
        'app/Support/AccessReasonFor.php',
        'app/Support/CohortGroups.php',
        'app/Support/InvitationGrants.php',
    ])->and(accessGroupFiles('/AccessGroup::(where|find|all|first)\w*\(|[\'"]access_groups[\'"]\)->/'))->toBe([]);
});

test('the client and the server hold the same limits of the reasons', function (string $name, int $value) {
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/libs/common/src/lib/constants.ts');

    expect(preg_match('/^export const '.$name.' = (\d+);$/m', $source, $match))->toBe(1)
        ->and((int) $match[1])->toBe($value);
})->with([
    ['MAX_ENDED_ACCESS_REASONS', AccessReasonFor::MAX_ENDED],
    ['MAX_ACCESS_DAYS', Constants::MAX_ACCESS_DAYS],
    ['MAX_ACCESS_YEARS', Constants::MAX_ACCESS_YEARS],
]);
