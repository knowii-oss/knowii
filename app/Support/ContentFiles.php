<?php

namespace App\Support;

use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\CourseMaterial;
use App\Models\Page;
use App\Models\Resource;
use App\Models\Space;
use App\Models\Upload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes the files that deleted content leaves behind (#1265).
 *
 * The database cascades (community → uploads, spaces → community resources), but the disk does not: the files stay, and
 * once their rows are gone, nothing points to them any more (not even `uploads:prune`, #1201). A cleanup is planned
 * before the delete (it reads the rows) and runs after it. The list is read in the transaction of the delete, after the lock
 * of the row that goes: a new file waits for that row, so the list holds every file.
 */
final class ContentFiles
{
    /**
     * @param  list<array{disk: string, path: string, sizes: list<int>|null}>  $uploads
     * @param  list<int>  $resourceIds
     * @param  list<string>  $communityResourceCuids
     * @param  list<array{disk: string, path: string}>  $materials  the files of course materials (#1336)
     */
    private function __construct(
        private readonly array $uploads,
        private readonly array $resourceIds,
        private readonly array $communityResourceCuids,
        private readonly array $materials = [],
    ) {}

    /**
     * The uploads of the community and the resources it shares.
     */
    public static function ofCommunity(Community $community): self
    {
        return new self(
            self::uploads(Upload::query()->where('community_id', $community->id)),
            self::resourceIds(CommunityResource::query()->where('community_id', $community->id)),
            self::communityResourceCuids(CommunityResource::query()->where('community_id', $community->id)),
            self::materials(CourseMaterial::query()->where('community_id', $community->id)),
        );
    }

    /**
     * The resources shared in a resources space. Uploads stay: posts elsewhere can quote them, and `uploads:prune`
     * deletes the unused ones.
     */
    public static function ofSpace(Space $space): self
    {
        return new self(
            [],
            self::resourceIds(CommunityResource::query()->where('space_id', $space->id)),
            self::communityResourceCuids(CommunityResource::query()->where('space_id', $space->id)),
            self::materials(CourseMaterial::query()->where('space_id', $space->id)),
        );
    }

    /**
     * One resource of a resources space (#324): its captured content, and the shared page when no other community
     * uses it.
     */
    public static function ofCommunityResource(CommunityResource $resource): self
    {
        return new self([], [(int) $resource->resource_id], [$resource->cuid]);
    }

    /**
     * The material files of a lesson or of a section of a course (#1336): the rows go with the page by cascade.
     */
    public static function ofPage(Page $page): self
    {
        return new self([], [], [], self::materials(CourseMaterial::query()->where('page_id', $page->id)));
    }

    /**
     * The file of one course material (#1336).
     */
    public static function ofCourseMaterial(CourseMaterial $material): self
    {
        return new self([], [], [], self::materials(CourseMaterial::query()->whereKey($material->id)));
    }

    /**
     * Call it after the delete: it runs once the transaction commits (the account deletion wraps the community
     * deletion in one), or at once without a transaction. A rollback keeps the files.
     */
    public function deleteAfterCommit(): void
    {
        DB::afterCommit(fn () => $this->delete());
    }

    private function delete(): void
    {
        foreach ($this->uploads as $upload) {
            // The original and its smaller versions (#1207)
            UploadFiles::delete($upload['disk'], $upload['path'], $upload['sizes']);
        }

        foreach ($this->materials as $material) {
            Storage::disk($material['disk'])->delete($material['path']);
            // Each material has its own folder
            Storage::disk($material['disk'])->deleteDirectory(dirname($material['path']));
        }

        // The captured content of the community resources (ADR 0018): the database deletes their rows by cascade
        CommunityResourceFiles::delete($this->communityResourceCuids);

        // A resource is shared by communities: it goes with its images only when no community uses it any more
        $unused = Resource::query()
            ->whereIn('id', $this->resourceIds)
            ->whereNotIn('id', CommunityResource::query()->select('resource_id'))
            ->pluck('id');
        $deleted = 0;
        foreach ($unused as $id) {
            $resource = DB::transaction(static function () use ($id): ?Resource {
                // Asked again under the lock: a community that shares the page at this moment ends first, and keeps it, or waits
                $resource = Resource::query()->whereKey($id)->lockForUpdate()->first(['id', 'cuid']);
                if ($resource === null || CommunityResource::query()->where('resource_id', $id)->exists()) {
                    return null;
                }
                $resource->delete();

                return $resource;
            });
            if ($resource !== null) {
                // After its row: a capture that still runs then sees that the page is gone (ResourceImages::store)
                ResourceImages::deleteAll($resource);
                $deleted++;
            }
        }

        Log::info('Content files deleted', ['uploads' => count($this->uploads), 'resources' => $deleted]);
    }

    /**
     * @param  Builder<Upload>  $query
     * @return list<array{disk: string, path: string, sizes: list<int>|null}>
     */
    private static function uploads($query): array
    {
        $files = [];
        foreach ($query->get(['disk', 'path', 'sizes']) as $upload) {
            $files[] = ['disk' => $upload->disk, 'path' => $upload->path, 'sizes' => $upload->sizes];
        }

        return $files;
    }

    /**
     * The files of the materials (links have none).
     *
     * @param  Builder<CourseMaterial>  $query
     * @return list<array{disk: string, path: string}>
     */
    private static function materials($query): array
    {
        $files = [];
        foreach ($query->whereNotNull('path')->get(['disk', 'path']) as $material) {
            if (is_string($material->disk) && is_string($material->path)) {
                $files[] = ['disk' => $material->disk, 'path' => $material->path];
            }
        }

        return $files;
    }

    /**
     * @param  Builder<CommunityResource>  $query
     * @return list<int>
     */
    private static function resourceIds($query): array
    {
        $ids = [];
        foreach ($query->pluck('resource_id') as $id) {
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * @param  Builder<CommunityResource>  $query
     * @return list<string>
     */
    private static function communityResourceCuids($query): array
    {
        $cuids = [];
        foreach ($query->pluck('cuid') as $cuid) {
            if (is_string($cuid)) {
                $cuids[] = $cuid;
            }
        }

        return $cuids;
    }
}
