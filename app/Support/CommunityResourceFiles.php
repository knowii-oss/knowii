<?php

namespace App\Support;

use App\Support\Files\FilePlaces;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The files of a community resource (ADR 0018): the images of its captured article, under
 * `community-resources/{cuid}/` on the disk that its row names (#1945). They belong to one community and go with the community resource.
 */
final class CommunityResourceFiles
{
    public static function folder(string $communityResourceCuid): string
    {
        return 'community-resources/'.$communityResourceCuid;
    }

    /**
     * @param  list<array{cuid: string, disk: ?string}>  $articles  The community resources, with the disk that their row names
     */
    public static function delete(array $articles): void
    {
        foreach ($articles as $article) {
            foreach (FilePlaces::disksOf($article['disk']) as $disk) {
                Storage::disk($disk)->deleteDirectory(self::folder($article['cuid']));
            }
        }
    }

    /**
     * The images of the captured article only
     *
     * @param  ?string  $disk  The disk that the row names
     */
    public static function deleteImages(string $communityResourceCuid, ?string $disk): void
    {
        foreach (FilePlaces::disksOf($disk) as $name) {
            Storage::disk($name)->deleteDirectory(self::imagesFolder($communityResourceCuid));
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
     * The captured article has no image any more: what its images take (#1909), and their disk (#1945). Written with the query
     * builder: it is no change of the resource, so no event and no new `updated_at`
     */
    public static function forgetImages(int $communityResourceId): void
    {
        DB::table('community_resources')->where('id', $communityResourceId)->update(['captured_images_bytes' => 0, 'captured_images_disk' => null]);
    }

    /**
     * An image comes (its bytes), or its file could not be written (its bytes again, below zero). The images of one article are
     * on one disk
     */
    public static function addImagesBytes(int $communityResourceId, int $bytes, string $disk): void
    {
        DB::update('UPDATE community_resources SET captured_images_bytes = greatest(coalesce(captured_images_bytes, 0) + ?, 0), captured_images_disk = ? WHERE id = ?', [$bytes, $disk, $communityResourceId]);
    }
}
