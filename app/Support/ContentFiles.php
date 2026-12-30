<?php

namespace App\Support;

use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\CourseMaterial;
use App\Models\Event;
use App\Models\Page;
use App\Models\Replay;
use App\Models\Resource;
use App\Models\Space;
use App\Models\Upload;
use App\Support\Files\FilePlaces;
use App\Support\Films\MediaDisk;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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
     * @param  list<array{cuid: string, places: list<?string>}>  $articles  the community resources, with the places of their images
     * @param  list<array{disk: string, path: string}>  $materials  the files of course materials (#1336)
     * @param  list<array{disk: string, path: string}>  $films  the stored films of the replays (#1937)
     * @param  ?string  $filmFolder  the folder of the films of a community that goes
     * @param  list<string>  $filmPlaces  each place that can have this folder
     */
    private function __construct(
        private readonly array $uploads,
        private readonly array $resourceIds,
        private readonly array $articles,
        private readonly array $materials = [],
        private readonly array $films = [],
        private readonly ?string $filmFolder = null,
        private readonly array $filmPlaces = [],
    ) {}

    /**
     * The uploads of the community, the resources it shares, and the films of its replays with their folder.
     */
    public static function ofCommunity(Community $community): self
    {
        $films = self::films(Replay::query()->where('community_id', $community->id));
        // The place of its new films, the one of today, and each one that a film names. Not the model of the caller: the row knows
        $place = Community::query()->whereKey($community->id)->value('films_place');

        return new self(
            self::uploads(Upload::query()->where('community_id', $community->id)),
            self::resourceIds(CommunityResource::query()->where('community_id', $community->id)),
            self::articles(CommunityResource::query()->where('community_id', $community->id)),
            self::materials(CourseMaterial::query()->where('community_id', $community->id)),
            $films,
            self::filmFolder($community),
            array_values(array_unique([MediaDisk::DISK, ...(is_string($place) ? [$place] : []), ...array_column($films, 'disk')])),
        );
    }

    /**
     * The folder of the films of one community. Null for an identifier that is not a plain name: a folder goes with all that is in it,
     * so its path never leads to another one
     */
    private static function filmFolder(Community $community): ?string
    {
        return preg_match('/\A[a-z0-9]+\z/i', $community->cuid) === 1 ? MediaDisk::FILMS.'/'.$community->cuid : null;
    }

    /**
     * The resources shared in a resources space, the files of a course and the films of an events space. Uploads stay: posts elsewhere can quote them, and `uploads:prune`
     * deletes the unused ones.
     */
    public static function ofSpace(Space $space): self
    {
        return new self(
            [],
            self::resourceIds(CommunityResource::query()->where('space_id', $space->id)),
            self::articles(CommunityResource::query()->where('space_id', $space->id)),
            self::materials(CourseMaterial::query()->where('space_id', $space->id)),
            self::films(Replay::query()->whereRelation('event', 'space_id', $space->id)),
        );
    }

    /**
     * The film of the replay of an event (#1937): when the replay goes alone, and when the event takes it along.
     */
    public static function ofEvent(Event $event): self
    {
        return new self([], [], [], [], self::films(Replay::query()->where('event_id', $event->id)));
    }

    /**
     * One resource of a resources space (#324): its captured content, and the shared page when no other community
     * uses it.
     */
    public static function ofCommunityResource(CommunityResource $resource): self
    {
        return new self([], [(int) $resource->resource_id], self::articles(CommunityResource::query()->whereKey($resource->id)));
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
            // Each material has its own folder
            FilePlaces::deleteFolderOn($material['disk'], dirname($material['path']));
        }

        foreach ($this->films as $film) {
            // The replay is gone for everybody, so a film that stays is for the operator: `storage:compare` names it each night too
            FilePlaces::deleteFile($film['disk'], $film['path']);
        }
        if ($this->filmFolder !== null) {
            foreach ($this->filmPlaces as $place) {
                FilePlaces::deleteFolderOn($place, $this->filmFolder);
            }
        }

        // The captured content of the community resources (ADR 0018): the database deletes their rows by cascade
        CommunityResourceFiles::delete($this->articles);

        // A resource is shared by communities: it goes with its images only when no community uses it any more
        $unused = Resource::query()
            ->whereIn('id', $this->resourceIds)
            ->whereNotIn('id', CommunityResource::query()->select('resource_id'))
            ->pluck('id');
        $deleted = 0;
        foreach ($unused as $id) {
            $resource = DB::transaction(static function () use ($id): ?Resource {
                // Asked again under the lock: a community that shares the page at this moment ends first, and keeps it, or waits
                $resource = Resource::query()->whereKey($id)->lockForUpdate()->first(['id', 'cuid', 'cover_image_disk', 'favicon_disk']);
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

        Log::info('Content files deleted', ['uploads' => count($this->uploads), 'resources' => $deleted, 'films' => count($this->films)]);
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
     * The stored films (a link and "there is no replay" have none).
     *
     * @param  Builder<Replay>  $query
     * @return list<array{disk: string, path: string}>
     */
    private static function films($query): array
    {
        $files = [];
        foreach ($query->whereNotNull('path')->get(['disk', 'path']) as $film) {
            if ($film->disk !== null && $film->path !== null) {
                $files[] = ['disk' => $film->disk, 'path' => $film->path];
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
     * @return list<array{cuid: string, places: list<?string>}>
     */
    private static function articles($query): array
    {
        $articles = $new = [];
        foreach ($query->get(['cuid', 'community_id', 'captured_images_disk']) as $resource) {
            // They are of one community: its place is asked once
            $new[$resource->community_id] ??= CommunityResourceFiles::places(null, $resource->community_id);
            $articles[] = ['cuid' => $resource->cuid, 'places' => [$resource->captured_images_disk, ...$new[$resource->community_id]]];
        }

        return $articles;
    }
}
