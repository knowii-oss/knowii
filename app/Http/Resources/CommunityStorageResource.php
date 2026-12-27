<?php

namespace App\Http\Resources;

use App\Support\CommunityStorage;
use Illuminate\Http\Request;

/**
 * The storage of a community, for its owner and its admins (#1909, ADR 0089). The caller checked the right: the numbers are for
 * nobody else.
 *
 * @mixin CommunityStorage
 */
class CommunityStorageResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: The fields MUST remain aligned with communityStorageSchema (community-storage.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var CommunityStorage $storage */
        $storage = $this->resource;

        return [
            'scope' => $storage->scope,
            'used_bytes' => $storage->usedBytes,
            'limit_bytes' => $storage->limitBytes,
            'left_bytes' => $storage->leftBytes,
            'state' => $storage->state,
            'community_bytes' => $storage->communityBytes,
            'kinds' => $storage->kinds,
            'largest_files' => $storage->largestFiles,
            'unused_images_days' => $storage->unusedImagesDays,
        ];
    }
}
