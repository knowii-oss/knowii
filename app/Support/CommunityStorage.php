<?php

namespace App\Support;

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiLimit;
use App\Enums\KnowiiStorageKind;
use App\Enums\KnowiiStorageState;
use App\Models\Community;
use App\Models\User;

/**
 * What the people who manage a community read about its storage (#1909, ADR 0089): the page and the API give the same.
 *
 * The numbers are the ones of the limit: for a personal community, they are of all the personal communities of its owner.
 *
 * @phpstan-import-type LargestFile from LargestFiles
 */
final readonly class CommunityStorage
{
    /**
     * @param  'community'|'account'  $scope  Whose limit it is
     * @param  int|null  $limitBytes  Null: no limit, and then nothing is left and there is no state
     * @param  int  $communityBytes  What this community takes alone
     * @param  list<array{kind: KnowiiStorageKind, bytes: int, files: int}>  $kinds
     * @param  list<LargestFile>  $largestFiles
     * @param  int  $unusedImagesDays  An image that nothing shows goes in the first night when it is so many days old
     */
    private function __construct(
        public string $scope,
        public int $usedBytes,
        public ?int $limitBytes,
        public ?int $leftBytes,
        public ?KnowiiStorageState $state,
        public int $communityBytes,
        public array $kinds,
        public array $largestFiles,
        public int $unusedImagesDays,
    ) {}

    public static function for(Community $community, User $reader): self
    {
        $isAccount = $community->visibility === KnowiiCommunityVisibility::Personal;
        $bytes = StorageUse::ofKinds($community);
        $files = StorageUse::countOfKinds($community);
        $used = array_sum($bytes);
        $limit = Features::limit($community, KnowiiLimit::Storage);

        return new self(
            scope: $isAccount ? 'account' : 'community',
            usedBytes: $used,
            limitBytes: $limit,
            leftBytes: $limit === null ? null : max(0, $limit - $used),
            state: $limit === null ? null : KnowiiStorageState::of($used, $limit),
            communityBytes: $isAccount ? StorageUse::ofThisOne($community) : $used,
            kinds: array_map(static fn (KnowiiStorageKind $kind): array => ['kind' => $kind, 'bytes' => $bytes[$kind->value], 'files' => $files[$kind->value]], KnowiiStorageKind::cases()),
            largestFiles: LargestFiles::of($community, $reader),
            unusedImagesDays: Retention::unusedUploadsDays(),
        );
    }
}
