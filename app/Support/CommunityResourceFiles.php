<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The files of a community resource (ADR 0018): the images of its captured article, under
 * `community-resources/{cuid}/` on the uploads disk. They belong to one community and go with the community resource.
 */
final class CommunityResourceFiles
{
    public static function folder(string $communityResourceCuid): string
    {
        return 'community-resources/'.$communityResourceCuid;
    }

    /**
     * @param  list<string>  $communityResourceCuids
     */
    public static function delete(array $communityResourceCuids): void
    {
        $disk = Storage::disk(self::disk());
        foreach ($communityResourceCuids as $cuid) {
            $disk->deleteDirectory(self::folder($cuid));
        }
    }

    /**
     * The folder of the images of the captured article
     */
    public static function imagesFolder(string $communityResourceCuid): string
    {
        return self::folder($communityResourceCuid).'/images';
    }

    /**
     * What the images of the captured article take (#1909). Written with the query builder: it is no change of the resource, so no
     * event and no new `updated_at`
     */
    public static function setImagesBytes(int $communityResourceId, int $bytes): void
    {
        DB::table('community_resources')->where('id', $communityResourceId)->update(['captured_images_bytes' => $bytes]);
    }

    /**
     * An image comes (its bytes), or its file could not be written (its bytes again, below zero)
     */
    public static function addImagesBytes(int $communityResourceId, int $bytes): void
    {
        DB::update('UPDATE community_resources SET captured_images_bytes = greatest(coalesce(captured_images_bytes, 0) + ?, 0) WHERE id = ?', [$bytes, $communityResourceId]);
    }

    public static function disk(): string
    {
        $disk = config('filesystems.uploads_disk');

        return is_string($disk) && $disk !== '' ? $disk : 'public';
    }
}
