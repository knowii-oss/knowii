<?php

namespace App\Support\Files;

use App\Exceptions\StorageUnavailableException;
use App\Models\CommunityResource;
use App\Models\Resource;
use App\Models\Upload;
use App\Models\User;
use App\Support\CommunityResourceFiles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

    public const array FOLDERS = ['uploads', 'community-resources', 'resources', 'avatars'];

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
     * Where the rows name these files now, for a delete (LooseFiles): each kind of file of the members, and for the image of an article also
     * its text. One question for all of them. A path that is not in the answer has no row
     *
     * @param  list<string>  $paths  A path that ends with "/" is the folder of an owner: it has a row as long as its owner has one
     * @return array<string, string> The place by the path
     */
    public static function placesOf(array $paths): array
    {
        /** @var list<object{path: string, place: string}> $rows */
        $rows = DB::select(<<<'SQL'
            WITH paths AS (
                SELECT path, split_part(path, '/', 1) AS kind, split_part(path, '/', 2) AS owner, split_part(path, '/', 3) AS item, right(path, 1) = '/' AS is_folder
                FROM json_array_elements_text(?::json) AS all_paths (path)
            ), images AS (
                SELECT path, substring(path from '([^/-]+)(-\d{1,6})?\.[^./]+$') AS cuid, regexp_replace(path, '-\d{1,6}(\.[^./]+)$', '\1') AS original, substring(path from '-(\d{1,6})\.[^./]+$') AS width
                FROM paths WHERE kind = 'uploads' AND NOT is_folder
            )
            SELECT i.path, u.disk AS place FROM images i JOIN uploads u ON u.cuid = i.cuid
                WHERE u.path = i.path OR (u.path = i.original AND u.sizes::jsonb @> to_jsonb(i.width::int))
            UNION ALL SELECT p.path, m.disk FROM paths p JOIN course_materials m ON m.cuid = p.item WHERE p.kind = 'course-materials' AND (p.is_folder OR m.path = p.path)
            UNION ALL SELECT p.path, f.disk FROM paths p JOIN replays f ON f.path = p.path WHERE p.kind = 'films'
            UNION ALL SELECT p.path, r.captured_images_disk FROM paths p JOIN community_resources r ON r.cuid = p.owner JOIN resource_captures c ON c.community_resource_id = r.id
                WHERE p.kind = 'community-resources' AND NOT p.is_folder AND position('/' || p.path || ')' in c.markdown) > 0
            UNION ALL SELECT p.path, r.cover_image_disk FROM paths p JOIN resources r ON r.cuid = p.owner WHERE p.kind = 'resources' AND r.cover_image_path = p.path
            UNION ALL SELECT p.path, r.favicon_disk FROM paths p JOIN resources r ON r.cuid = p.owner WHERE p.kind = 'resources' AND r.favicon_path = p.path
            UNION ALL SELECT p.path, u.avatar_disk FROM paths p JOIN users u ON u.cuid = p.owner WHERE p.kind = 'avatars' AND u.avatar_path = p.path
            UNION ALL SELECT p.path, 'the owner' FROM paths p WHERE p.is_folder AND CASE p.kind
                WHEN 'avatars' THEN EXISTS (SELECT FROM users WHERE cuid = p.owner)
                WHEN 'resources' THEN EXISTS (SELECT FROM resources WHERE cuid = p.owner)
                WHEN 'community-resources' THEN EXISTS (SELECT FROM community_resources WHERE cuid = p.owner)
                WHEN 'course-materials' THEN p.item = '' AND EXISTS (SELECT FROM communities WHERE cuid = p.owner)
                ELSE EXISTS (SELECT FROM communities WHERE cuid = p.owner) END
            SQL, [json_encode($paths, JSON_THROW_ON_ERROR)]);

        return array_column($rows, 'place', 'path');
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
        $file = FilePlaces::readablePath($disk, $path);
        if ($file !== null) {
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
        return self::placesOf([$path]) !== [];
    }
}
