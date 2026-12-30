<?php

namespace App\Support;

use App\Constants;
use App\Exceptions\BusinessException;
use App\Models\Resource;
use App\Support\Files\FilePlaces;
use App\Support\Files\NewFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use Visus\Cuid2\Cuid2;

/**
 * The images of a resource (#1063, ADR 0016): a cover thumbnail and the icon of the site, re-encoded (no metadata,
 * no active content). Their row names their disk, and each new image has a new name, so an address has one content (#1945).
 * Pages show them from the Knowii origin: no hotlinking, no third-party request from the browsers of the members, no CSP
 * exception.
 */
final class ResourceImages
{
    /**
     * @var list<string>
     */
    private const array COLUMNS = ['cover_image_path', 'cover_image_disk', 'favicon_path', 'favicon_disk'];

    /**
     * Store the downloaded images of a resource. An image that cannot be read is skipped: images are a bonus.
     */
    public static function store(Resource $resource, ?string $coverBytes, ?string $faviconBytes): void
    {
        $cover = $favicon = null;

        try {
            $cover = self::put($resource, 'cover', $coverBytes, Constants::RESOURCE_COVER_MAX_DIMENSION);
            $favicon = self::put($resource, 'favicon', $faviconBytes, Constants::RESOURCE_FAVICON_MAX_DIMENSION);
            $changes = [
                ...($cover === null ? [] : ['cover_image_path' => $cover->path, 'cover_image_disk' => $cover->place]),
                ...($favicon === null ? [] : ['favicon_path' => $favicon->path, 'favicon_disk' => $favicon->place]),
            ];
            if ($changes === []) {
                return;
            }

            $previous = DB::transaction(static function () use ($resource, $changes): ?Resource {
                // Asked after the files are written: when the page is deleted later than this, its deletion takes them
                $stored = Resource::query()->whereKey($resource->id)->lock('for no key update')->first(['id', ...self::COLUMNS]);
                if ($stored !== null) {
                    // The row can be newer than this model: what is stored now goes, and each path is written with its disk
                    $resource->forceFill($stored->only(self::COLUMNS))->syncOriginalAttributes(self::COLUMNS)->update($changes);
                }

                return $stored;
            });
        } catch (Throwable $e) {
            // No row holds these files
            $cover?->giveUp();
            $favicon?->giveUp();

            throw $e;
        }
        if ($previous === null) {
            self::deleteAll($resource);

            return;
        }

        DB::afterCommit(static function () use ($previous, $cover, $favicon): void {
            if ($cover !== null) {
                FilePlaces::deleteFile($previous->cover_image_disk, $previous->cover_image_path);
            }
            if ($favicon !== null) {
                FilePlaces::deleteFile($previous->favicon_disk, $previous->favicon_path);
            }
        });
    }

    /**
     * Delete the image folder of a resource that no community uses any more (#1265).
     */
    public static function deleteAll(Resource $resource): void
    {
        FilePlaces::deleteFolder('resources/'.$resource->cuid, $resource->cover_image_disk, $resource->favicon_disk);
    }

    private static function put(Resource $resource, string $name, ?string $bytes, int $maxDimension): ?NewFile
    {
        if ($bytes === null || $bytes === '') {
            return null;
        }

        $source = tempnam(sys_get_temp_dir(), 'knowii-resource-image-');
        if ($source === false) {
            return null;
        }

        try {
            file_put_contents($source, $bytes);
            $image = ImageProcessor::process($source, $maxDimension);
            $new = FilePlaces::forNewPicture(sprintf('resources/%s/%s-%s.%s', $resource->cuid, $name, (new Cuid2)->toString(), $image['extension']));
            if (! $new->write($image['contents'])) {
                Log::warning('Resource image not written', ['resource' => $resource->cuid, 'image' => $name]);

                return null;
            }

            return $new;
        } catch (BusinessException $e) {
            Log::debug('Resource image skipped', ['resource' => $resource->cuid, 'image' => $name, 'reason' => $e->getMessage()]);

            return null;
        } finally {
            @unlink($source);
        }
    }
}
