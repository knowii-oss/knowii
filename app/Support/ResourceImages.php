<?php

namespace App\Support;

use App\Constants;
use App\Exceptions\BusinessException;
use App\Models\Resource;
use App\Support\Files\FilePlaces;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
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
        $disk = FilePlaces::diskOfNewImages();
        $coverPath = self::put($resource, $disk, 'cover', $coverBytes, Constants::RESOURCE_COVER_MAX_DIMENSION);
        $faviconPath = self::put($resource, $disk, 'favicon', $faviconBytes, Constants::RESOURCE_FAVICON_MAX_DIMENSION);
        $changes = [
            ...($coverPath === null ? [] : ['cover_image_path' => $coverPath, 'cover_image_disk' => $disk]),
            ...($faviconPath === null ? [] : ['favicon_path' => $faviconPath, 'favicon_disk' => $disk]),
        ];
        if ($changes === []) {
            return;
        }

        try {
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
            Storage::disk($disk)->delete(array_values(array_filter([$coverPath, $faviconPath])));

            throw $e;
        }
        if ($previous === null) {
            self::deleteAll($resource);

            return;
        }

        DB::afterCommit(static function () use ($previous, $coverPath, $faviconPath): void {
            if ($coverPath !== null) {
                self::delete($previous->cover_image_disk, $previous->cover_image_path);
            }
            if ($faviconPath !== null) {
                self::delete($previous->favicon_disk, $previous->favicon_path);
            }
        });
    }

    /**
     * The image that a new one replaced
     */
    private static function delete(?string $disk, ?string $path): void
    {
        if ($disk !== null && $path !== null) {
            Storage::disk($disk)->delete($path);
        }
    }

    /**
     * Delete the image folder of a resource that no community uses any more (#1265).
     */
    public static function deleteAll(Resource $resource): void
    {
        foreach (FilePlaces::disksOf($resource->cover_image_disk, $resource->favicon_disk) as $disk) {
            Storage::disk($disk)->deleteDirectory('resources/'.$resource->cuid);
        }
    }

    /**
     * Public URL of a stored image, or null.
     */
    public static function url(?string $disk, ?string $path): ?string
    {
        return $disk === null || $path === null ? null : Storage::disk($disk)->url($path);
    }

    private static function put(Resource $resource, string $disk, string $name, ?string $bytes, int $maxDimension): ?string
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
            $path = sprintf('resources/%s/%s-%s.%s', $resource->cuid, $name, (new Cuid2)->toString(), $image['extension']);
            if (! Storage::disk($disk)->put($path, $image['contents'], ['visibility' => 'public'])) {
                Log::warning('Resource image not written', ['resource' => $resource->cuid, 'image' => $name]);

                return null;
            }

            return $path;
        } catch (BusinessException $e) {
            Log::debug('Resource image skipped', ['resource' => $resource->cuid, 'image' => $name, 'reason' => $e->getMessage()]);

            return null;
        } finally {
            @unlink($source);
        }
    }
}
