<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiStorageKind;
use App\Exceptions\BusinessException;
use App\Models\CommunityResource;
use App\Support\Files\FilePlaces;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Visus\Cuid2\Cuid2;

/**
 * The images of a captured article (ADR 0018, #1247): downloaded through SafeUrl, re-encoded and stored by Knowii
 * under `community-resources/{cuid}/images/`, so readers never call the curated site. The Markdown points to the
 * stored copies. Each copy has a name of its own, so an address has one content (#1945). An image that cannot be stored, an
 * image that finds no room in the storage of the community (#1909), and every image after the first CAPTURE_MAX_IMAGES,
 * becomes its alternative text.
 */
final class ArticleImages
{
    /**
     * `![alt](url)` and `![alt](url "title")`, also with the URL between angle brackets
     */
    private const string IMAGE_PATTERN = '/!\[((?:[^\]\\\\]|\\\\.)*)\]\(\s*<?([^)\s>]+)>?(?:\s+"[^"]*")?\s*\)/';

    /**
     * @param  Closure(string): ?string  $download  The bytes of an image, or null (FetchUrl::downloadImage)
     */
    public static function store(CommunityResource $communityResource, string $markdown, Closure $download): string
    {
        $disk = FilePlaces::diskOfNewImages();
        $folder = CommunityResourceFiles::imagesFolder($communityResource->cuid);
        // A new capture replaces the images of the previous one, and can use the room that they took also when the community is
        // full (#1909): a limit never takes the images of an article
        $before = CommunityResource::query()->whereKey($communityResource->id)->first(['id', 'captured_images_disk'])?->captured_images_disk;
        $ownBytes = 0;
        foreach (FilePlaces::disksOf($before) as $name) {
            $ownBytes += array_sum(array_map(Storage::disk($name)->size(...), Storage::disk($name)->allFiles($folder)));
        }
        CommunityResourceFiles::deleteImages($communityResource->cuid, $before);
        CommunityResourceFiles::forgetImages($communityResource->id);

        /** @var array<string, string|null> $stored URL of the page => URL of the stored copy (null: not stored) */
        $stored = [];

        $result = preg_replace_callback(self::IMAGE_PATTERN, static function (array $match) use (&$stored, &$ownBytes, $download, $disk, $folder, $communityResource): string {
            $alt = trim(str_replace(['\\[', '\\]'], ['[', ']'], $match[1]));
            $url = $match[2];

            if (! array_key_exists($url, $stored)) {
                // At most CAPTURE_MAX_IMAGES stored, and as many failed tries
                $stored[$url] = count(array_filter($stored)) < Constants::CAPTURE_MAX_IMAGES && count($stored) < 2 * Constants::CAPTURE_MAX_IMAGES
                    ? self::storeOne($communityResource, $url, $download, $disk, $folder, $ownBytes)
                    : null;
            }

            $copy = $stored[$url];

            return $copy === null ? $alt : '!['.$match[1].']('.$copy.')';
        }, $markdown);

        Log::info('Article images stored', ['resource' => $communityResource->cuid, 'images' => count(array_filter($stored)), 'skipped' => count($stored) - count(array_filter($stored))]);

        return $result ?? $markdown;
    }

    /**
     * @param  Closure(string): ?string  $download
     * @param  int  $ownBytes  What is left of the room that the images of the capture before took
     */
    private static function storeOne(CommunityResource $communityResource, string $url, Closure $download, string $disk, string $folder, int &$ownBytes): ?string
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (! in_array($scheme, ['http', 'https'], true)) {
            // data: URIs and relative paths that the capture could not resolve
            return null;
        }

        $bytes = $download($url);
        if ($bytes === null) {
            return null;
        }

        $source = tempnam(sys_get_temp_dir(), 'knowii-article-image-');
        if ($source === false) {
            return null;
        }

        try {
            file_put_contents($source, $bytes);
            $image = ImageProcessor::process($source);
            $path = sprintf('%s/%s.%s', $folder, (new Cuid2)->toString(), $image['extension']);
            $bytes = strlen($image['contents']);
            // Its room first, then its file: an image without room is a text, and the article stays whole
            StorageUse::reserve(
                $communityResource->community, null, KnowiiStorageKind::ArticleImages, $bytes,
                static function () use ($communityResource, $bytes, $disk): null {
                    CommunityResourceFiles::addImagesBytes($communityResource->id, $bytes, $disk);

                    return null;
                }, $ownBytes,
            );
            $isWritten = false;
            try {
                $isWritten = Storage::disk($disk)->put($path, $image['contents'], ['visibility' => 'public']);
            } finally {
                if (! $isWritten) {
                    CommunityResourceFiles::addImagesBytes($communityResource->id, -$bytes, $disk);
                }
            }
            if (! $isWritten) {
                Log::warning('Article image not written', ['resource' => $communityResource->cuid]);

                return null;
            }
            $ownBytes = max(0, $ownBytes - $bytes);
            // Asked after the file is written: when the resource is deleted later than this, its deletion takes the file
            if (CommunityResource::query()->whereKey($communityResource->id)->doesntExist()) {
                CommunityResourceFiles::delete([['cuid' => $communityResource->cuid, 'disk' => $disk]]);

                return null;
            }

            return Storage::disk($disk)->url($path);
        } catch (BusinessException $e) {
            Log::debug('Article image skipped', ['reason' => $e->getMessage()]);

            return null;
        } finally {
            @unlink($source);
        }
    }
}
