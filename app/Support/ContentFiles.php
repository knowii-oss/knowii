<?php

namespace App\Support;

use App\Enums\KnowiiCaptureStatus;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\CourseMaterial;
use App\Models\Event;
use App\Models\Page;
use App\Models\Replay;
use App\Models\Space;
use App\Models\Upload;
use App\Support\Files\DeleteTime;
use App\Support\Files\FilePlaces;
use App\Support\Files\LooseFiles;
use App\Support\Films\MediaDisk;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The files of content that goes (#1265, #1943): of a community, a space, an event, a page or one item.
 *
 * The database deletes the rows below it by cascade, and only these rows know where their files are. So a delete makes this list under the
 * lock of the row that goes (a new file waits for that row, so the list holds every file), deletes the row, and calls `go` in the same
 * transaction.
 *
 * WARNING: each table with a file that a cascade empties is here. LooseFilesTest compares them with the cascades
 */
final class ContentFiles
{
    /**
     * @param  array<string, list<string>>  $files  The paths for each place, as LooseFiles takes them
     * @param  list<int>  $resourceIds  The web pages that can have no community any more
     */
    private function __construct(private readonly array $files, private readonly array $resourceIds = []) {}

    /**
     * The folders of its images, of the files of its courses and of its films, at each place that can have them; its captured articles; and
     * the pages that it shares. A folder is one line, however many files it has
     */
    public static function ofCommunity(Community $community): self
    {
        $articles = CommunityResource::query()->where('community_id', $community->id);

        return new self(self::together(self::folders($community), self::articles($articles)), self::resourceIds($articles));
    }

    /**
     * The resources shared in a resources space, the files of a course and the films of an events space. Uploads stay: posts elsewhere can quote them, and `uploads:prune`
     * deletes the unused ones.
     */
    public static function ofSpace(Space $space): self
    {
        $articles = CommunityResource::query()->where('space_id', $space->id);

        return new self(self::together(
            self::articles($articles),
            self::materials(CourseMaterial::query()->where('space_id', $space->id)),
            self::films(Replay::query()->whereRelation('event', 'space_id', $space->id)),
        ), self::resourceIds($articles));
    }

    /**
     * The film of the replay of an event (#1937): when the replay goes alone, and when the event takes it along.
     */
    public static function ofEvent(Event $event): self
    {
        return new self(self::films(Replay::query()->where('event_id', $event->id)));
    }

    /**
     * One resource of a resources space (#324): the shared page, when no other community uses it. The model takes the images of its article
     */
    public static function ofCommunityResource(CommunityResource $resource): self
    {
        return new self([], [(int) $resource->resource_id]);
    }

    /**
     * The material files of a lesson or of a section of a course (#1336): the rows go with the page by cascade.
     */
    public static function ofPage(Page $page): self
    {
        return new self(self::materials(CourseMaterial::query()->where('page_id', $page->id)));
    }

    /**
     * The file of one course material (#1336).
     */
    public static function ofCourseMaterial(CourseMaterial $material): self
    {
        return new self(self::materials(CourseMaterial::query()->whereKey($material->id)));
    }

    /**
     * Call it after the delete, in its transaction: the files go once it commits (the account deletion wraps the community deletion in
     * one), and a rollback keeps them.
     */
    public function go(): void
    {
        LooseFiles::going($this->files);
        if ($this->resourceIds !== []) {
            DB::afterCommit(fn () => rescue(fn () => app(DeleteTime::class)->run(function (int $end): void {
                UnusedPages::delete($this->resourceIds, $end);
            })));
        }
    }

    /**
     * @param  array<string, list<string>>  ...$files
     * @return array<string, list<string>>
     */
    private static function together(array ...$files): array
    {
        $all = [];
        foreach ($files as $some) {
            foreach ($some as $place => $paths) {
                $all[$place] = [...$all[$place] ?? [], ...$paths];
            }
        }

        return $all;
    }

    /**
     * The folders of one community
     *
     * @return array<string, list<string>>
     */
    private static function folders(Community $community): array
    {
        // Not the model of the caller: the row knows its places
        $row = Community::query()->whereKey($community->id)->first(['id', 'images_place', 'course_files_place', 'films_place']);
        $folders = [];
        foreach ([
            ['uploads', FilePlaces::PUBLIC, $row?->images_place, Upload::query()],
            ['course-materials', 'local', $row?->course_files_place, CourseMaterial::query()->whereNotNull('disk')],
            [MediaDisk::FILMS, MediaDisk::DISK, $row?->films_place, Replay::query()->whereNotNull('disk')],
        ] as [$folder, $ofToday, $ofNewFiles, $rows]) {
            // The place of its new files too: a file is written before its row
            $places = [$ofToday, $ofNewFiles, ...$rows->where('community_id', $community->id)->distinct()->pluck('disk')->all()];
            foreach (array_unique(array_filter($places, is_string(...))) as $place) {
                $folders[$place][] = $folder.'/'.$community->cuid.'/';
            }
        }

        return $folders;
    }

    /**
     * The files of the materials, each one with the folder that it has for itself (links have none).
     *
     * @param  Builder<CourseMaterial>  $query
     * @return array<string, list<string>>
     */
    private static function materials($query): array
    {
        $files = [];
        foreach ($query->whereNotNull('path')->get(['disk', 'path']) as $material) {
            $path = (string) $material->path;
            $files[(string) $material->disk][] = preg_match('~\Acourse-materials/[a-z0-9]+/[a-z0-9]+/[^/]+\z~i', $path) === 1 ? dirname($path).'/' : $path;
        }

        return $files;
    }

    /**
     * The stored films (a link and "there is no replay" have none).
     *
     * @param  Builder<Replay>  $query
     * @return array<string, list<string>>
     */
    private static function films($query): array
    {
        $files = [];
        foreach ($query->whereNotNull('path')->get(['disk', 'path']) as $film) {
            $files[(string) $film->disk][] = (string) $film->path;
        }

        return $files;
    }

    /**
     * The captured content of community resources (ADR 0018): the database deletes their rows by cascade, without the event of the model.
     * A link that Knowii never opened has no files, and no line
     *
     * @param  Builder<CommunityResource>  $query
     * @return array<string, list<string>>
     */
    private static function articles($query): array
    {
        $files = $new = [];
        // Under the lock of each row, also of a link: a capture that begins at this moment writes its row before its first image, so it is
        // in the list, or it waits and finds no row (ArticleImages::store). One row at a time: a community can share very many pages
        /** @var object{cuid: string, community_id: int, captured_images_disk: ?string, capture_status: string} $resource */
        foreach ($query->clone()->toBase()->orderBy('id')->lockForUpdate()->select(['cuid', 'community_id', 'captured_images_disk', 'capture_status'])->cursor() as $resource) {
            if ($resource->captured_images_disk === null && $resource->capture_status === KnowiiCaptureStatus::Skipped->value) {
                continue;
            }
            // They are of one community: its place is asked once
            $new[$resource->community_id] ??= CommunityResourceFiles::places(null, $resource->community_id);
            foreach (CommunityResourceFiles::folders($resource->cuid, [$resource->captured_images_disk, ...$new[$resource->community_id]]) as $place => [$folder]) {
                $files[$place][] = $folder;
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
        /** @var list<int> $ids */
        $ids = $query->clone()->toBase()->distinct()->pluck('resource_id')->all();

        return $ids;
    }
}
