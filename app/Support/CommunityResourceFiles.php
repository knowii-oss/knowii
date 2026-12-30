<?php

namespace App\Support;

use App\Models\Community;
use App\Support\Files\FilePlaces;
use Illuminate\Support\Facades\DB;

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
     * The places that can hold the images of an article: the one that its row names, and the one of the new images of its community,
     * because an image is written before its row names it. The deletes add the public one (FilePlaces::disksOf)
     *
     * @return list<?string>
     */
    public static function places(?string $named, ?int $communityId): array
    {
        $new = Community::query()->whereKey($communityId)->value('images_place');

        return [$named, is_string($new) ? $new : null];
    }

    /**
     * @param  list<array{cuid: string, places: list<?string>}>  $articles  The community resources, with the places of their images
     */
    public static function delete(array $articles): void
    {
        foreach ($articles as $article) {
            FilePlaces::deleteFolder(self::folder($article['cuid']), ...$article['places']);
        }
    }

    /**
     * The images of the captured article only
     *
     * @param  list<?string>  $places  The places that can hold them
     */
    public static function deleteImages(string $communityResourceCuid, array $places): void
    {
        FilePlaces::deleteFolder(self::imagesFolder($communityResourceCuid), ...$places);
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
     * An image comes (its bytes), or its file could not be written (its bytes again, below zero). A row that names a disk keeps it
     * until the new text is stored (ArticleImages::keepNamed): the images of before are there
     */
    public static function addImagesBytes(int $communityResourceId, int $bytes, string $disk): void
    {
        DB::update('UPDATE community_resources SET captured_images_bytes = greatest(coalesce(captured_images_bytes, 0) + ?, 0), captured_images_disk = coalesce(captured_images_disk, ?) WHERE id = ?', [$bytes, $disk, $communityResourceId]);
    }
}
