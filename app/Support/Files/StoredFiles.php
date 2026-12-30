<?php

namespace App\Support\Files;

use App\Exceptions\StorageUnavailableException;
use App\Models\CommunityResource;
use App\Models\Resource;
use App\Models\ResourceCapture;
use App\Models\Upload;
use App\Models\User;
use App\Support\CommunityResourceFiles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The stored image behind an address of the instance (#1945, ADR 0098). The address leads to a row, and the row says where the
 * file is. The path of the file comes from the row; an address that the row does not have leads to nothing.
 *
 * @phpstan-type Place array{disk: string, path: string}
 */
final class StoredFiles
{
    /**
     * Letters, digits, "-" and "/", with one extension: no other sign ever reaches the database or a disk
     */
    private const string PATTERN = '~\A[a-z0-9/-]{1,300}\.(webp|png|jpe?g|gif)\z~i';

    /**
     * The folder of each kind of image, and how many parts its paths have
     */
    private const array PARTS = ['uploads' => 5, 'community-resources' => 4, 'resources' => 3, 'avatars' => 3];

    private const array TYPES = ['webp' => 'image/webp', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif'];

    /**
     * The disk and the path of the image, as its row has them. Null without a row
     *
     * @param  string  $path  What follows `/files/` in the address
     * @return Place|null
     */
    public static function find(string $path): ?array
    {
        if (! self::isAddress($path)) {
            return null;
        }
        $parts = explode('/', $path);

        return match ($parts[0]) {
            'uploads' => self::upload($path),
            'community-resources' => self::articleImage($parts[1], $path),
            'resources' => self::coverOrIcon($parts[1], $path),
            'avatars' => self::avatar($parts[1], $path),
            default => null,
        };
    }

    /**
     * Whether a path has one of the forms of a stored image. It asks no row, so the answer says nothing about what is stored
     *
     * @param  string  $path  What follows `/files/` in the address, or `/storage/` in an address of before
     */
    public static function isAddress(string $path): bool
    {
        $parts = explode('/', $path);

        return preg_match(self::PATTERN, $path) === 1 && ! in_array('', $parts, true) && count($parts) === (self::PARTS[$parts[0]] ?? 0);
    }

    /**
     * The file on this server. Null when it is not there: the log then names it for the operator, once an hour
     *
     * @param  Place  $place
     *
     * @throws StorageUnavailableException When its place is closed: nobody knows whether it is there
     */
    public static function onThisServer(array $place): ?string
    {
        ['disk' => $disk, 'path' => $path] = $place;
        $file = FilePlaces::find($disk, $path) === null ? null : FilePlaces::pathOnThisServer($disk, $path);
        if ($file !== null && is_file($file) && is_readable($file)) {
            return $file;
        }
        if (self::isExpected($path) && Cache::add('missing-file:'.hash('sha256', $disk.':'.$path), true, 3600)) {
            Log::error('A stored image is not on the disk that its row names', $place);
        }

        return null;
    }

    public static function type(string $path): string
    {
        return self::TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    /**
     * uploads/<community>/<year>/<month>/<cuid>.<extension>, or a smaller version that the row has (`<cuid>-640`)
     *
     * @return Place|null
     */
    private static function upload(string $path): ?array
    {
        $cuid = (string) preg_replace('~-\d+\z~', '', pathinfo($path, PATHINFO_FILENAME));
        $upload = Upload::query()->where('cuid', $cuid)->first(['id', 'disk', 'path', 'sizes']);
        if ($upload === null) {
            return null;
        }
        $found = array_find([$upload->path, ...array_map($upload->sizePath(...), $upload->sizes ?? [])], static fn (string $stored): bool => $stored === $path);

        return $found === null ? null : ['disk' => $upload->disk, 'path' => $found];
    }

    /**
     * community-resources/<cuid>/images/<name>.<extension>: the row has one disk for all the images of its article
     *
     * @return Place|null
     */
    private static function articleImage(string $cuid, string $path): ?array
    {
        $disk = CommunityResource::query()->where('cuid', $cuid)->first(['id', 'captured_images_disk'])?->captured_images_disk;
        $stored = CommunityResourceFiles::imagesFolder($cuid).'/'.basename($path);

        return $disk === null || $stored !== $path ? null : ['disk' => $disk, 'path' => $stored];
    }

    /**
     * resources/<cuid>/<name>.<extension>
     *
     * @return Place|null
     */
    private static function coverOrIcon(string $cuid, string $path): ?array
    {
        $resource = Resource::query()->where('cuid', $cuid)->first(['id', 'cover_image_path', 'cover_image_disk', 'favicon_path', 'favicon_disk']);

        return match (true) {
            $resource === null => null,
            $resource->cover_image_path === $path && $resource->cover_image_disk !== null => ['disk' => $resource->cover_image_disk, 'path' => $resource->cover_image_path],
            $resource->favicon_path === $path && $resource->favicon_disk !== null => ['disk' => $resource->favicon_disk, 'path' => $resource->favicon_path],
            default => null,
        };
    }

    /**
     * avatars/<user>/<name>.<extension>
     *
     * @return Place|null
     */
    private static function avatar(string $cuid, string $path): ?array
    {
        $user = User::query()->where('cuid', $cuid)->first(['id', 'avatar_path', 'avatar_disk']);

        return $user === null || $user->avatar_path !== $path || $user->avatar_disk === null ? null : ['disk' => $user->avatar_disk, 'path' => $user->avatar_path];
    }

    /**
     * Whether something still names this file. The names of the images of an article are in its text only
     */
    private static function isExpected(string $path): bool
    {
        [$kind, $cuid] = explode('/', $path);

        return $kind !== 'community-resources'
            || ResourceCapture::query()->whereRelation('communityResource', 'cuid', $cuid)->where('markdown', 'like', '%/'.$path.')%')->exists();
    }
}
