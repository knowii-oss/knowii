<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiFileKind;
use App\Enums\KnowiiStorageKind;
use App\Exceptions\BusinessException;
use App\Models\CommunityResource;
use App\Models\ResourceCapture;
use App\Support\Files\FileAddress;
use App\Support\Files\FilePlaces;
use App\Support\Files\LooseFiles;
use App\Support\Files\NewFile;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Visus\Cuid2\Cuid2;

/**
 * The images of a captured article (ADR 0018, #1247): downloaded through SafeUrl, re-encoded and stored by Knowii
 * under `community-resources/{cuid}/images/`, so readers never call the curated site. The Markdown points to the
 * stored copies. Each copy has a name of its own, so an address has one content (#1945). An image that cannot be stored, an
 * image that finds no room in the storage of the community (#1909), and every image after the first CAPTURE_MAX_IMAGES,
 * becomes its alternative text.
 *
 * A capture runs in `during`, one at a time for each article: `store` writes the new images next to the ones of before, the
 * caller stores the text, and at the end, also of a capture that failed, the images that the stored text names stay and the
 * others go.
 */
final class ArticleImages
{
    /**
     * `![alt](url)` and `![alt](url "title")`, also with the URL between angle brackets
     */
    private const string IMAGE_PATTERN = '/!\[((?:[^\]\\\\]|\\\\.)*)\]\(\s*<?([^)\s>]+)>?(?:\s+"[^"]*")?\s*\)/';

    /**
     * Runs the part of a capture that stores the images and the text. Two captures of one article never run it at the same moment:
     * the second one stops here, before its first write, and the job tries again. The lock belongs to the connection, so it ends
     * with a worker that is killed. It also ends when the connection is lost and Laravel opens a new one: this capture is over then
     * (`assertAlone`), and it deletes nothing
     *
     * @param  Closure(?NewFile): void  $capture  It takes the images as a reference (`store`), and says in the transaction of the text that the
     *                                            text names them. The ones that no text names go at the end
     */
    public static function during(CommunityResource $communityResource, Closure $capture): void
    {
        if (! self::lock($communityResource)) {
            throw new RuntimeException('Another capture of this resource runs');
        }

        try {
            // What a capture that was killed left: from here, the row counts the images of the stored text
            self::keepNamed($communityResource);
            /** @var ?NewFile $images */
            $images = null;
            try {
                $capture($images);
            } finally {
                $images?->giveUp();
                if (self::isLocked($communityResource)) {
                    self::keepNamed($communityResource);
                }
            }
        } finally {
            self::unlock($communityResource);
        }
    }

    /**
     * Call it in the transaction that stores the text, before its first write: another capture can have deleted the new images
     * when the lock ended in the middle. In a transaction, a lost connection is an error, so the answer holds until the commit
     */
    public static function assertAlone(CommunityResource $communityResource): void
    {
        if (! self::isLocked($communityResource)) {
            throw new RuntimeException('The connection to the database changed during the capture');
        }
    }

    /**
     * After a capture that could not end by itself (its time was over): the same end. A capture that runs now does it on its own.
     * A text that no commit stored decides nothing: when the worker stops in the transaction of the text, the next capture does it
     */
    public static function endStopped(CommunityResource $communityResource): void
    {
        // The change is stored: a place that does not give its list is no error of it
        DB::afterCommit(static fn () => rescue(static function () use ($communityResource): void {
            if (self::lock($communityResource)) {
                try {
                    self::keepNamed($communityResource);
                } finally {
                    self::unlock($communityResource);
                }
            }
        }));
    }

    /**
     * Call it in `during`
     *
     * @param  Closure(string): ?string  $download  The bytes of an image, or null (FetchUrl::downloadImage)
     * @param  ?NewFile  $images  It gets the images that are stored: call `named` in the transaction of the text, after the text
     */
    public static function store(CommunityResource $communityResource, string $markdown, Closure $download, ?NewFile &$images = null): string
    {
        $folder = CommunityResourceFiles::imagesFolder($communityResource->cuid);
        // A new capture replaces the images of the previous one, and can use the room that they took also when the community is
        // full (#1909): a limit never takes the images of an article. So the row counts the new ones from here
        $ownBytes = CommunityResource::query()->whereKey($communityResource->id)->first(['id', 'captured_images_bytes'])->captured_images_bytes ?? 0;
        DB::table('community_resources')->where('id', $communityResource->id)->update(['captured_images_bytes' => 0]);

        /** @var array<string, string|null> $stored URL of the page => URL of the stored copy (null: not stored) */
        $stored = [];
        // The place is asked once for the whole capture: the row of the article names one place for all its images
        $images = null;

        $result = preg_replace_callback(self::IMAGE_PATTERN, static function (array $match) use (&$stored, &$ownBytes, &$images, $download, $folder, $communityResource): string {
            $alt = trim(str_replace(['\\[', '\\]'], ['[', ']'], $match[1]));
            $url = $match[2];

            if (! array_key_exists($url, $stored)) {
                // At most CAPTURE_MAX_IMAGES stored, and as many failed tries
                $stored[$url] = count(array_filter($stored)) < Constants::CAPTURE_MAX_IMAGES && count($stored) < 2 * Constants::CAPTURE_MAX_IMAGES
                    ? self::storeOne($communityResource, $url, $download, $folder, $ownBytes, $images)
                    : null;
            }

            $copy = $stored[$url];

            return $copy === null ? $alt : '!['.$match[1].']('.$copy.')';
        }, $markdown);

        if ($result === null) {
            // PHP gave up on this text: it stays as it is, and names no copy
            $images?->giveUp();
        }

        Log::info('Article images stored', ['resource' => $communityResource->cuid, 'images' => count(array_filter($stored)), 'skipped' => count($stored) - count(array_filter($stored))]);

        return $result ?? $markdown;
    }

    /**
     * The paths of the stored images that a text of an article names. The text comes from another site, so only a plain name counts
     *
     * @return list<string>
     */
    public static function named(string $communityResourceCuid, string $text): array
    {
        preg_match_all('~/('.preg_quote(CommunityResourceFiles::imagesFolder($communityResourceCuid), '~').'/[a-z0-9-]{1,100}\.[a-z]{2,5})\)~i', $text, $found);

        return array_values(array_unique($found[1]));
    }

    private static function lock(CommunityResource $communityResource): bool
    {
        $result = DB::selectOne('select pg_try_advisory_lock(?, ?) as locked', [AdvisoryLocks::ARTICLE_CAPTURE, $communityResource->id % 2147483647]);

        return is_object($result) && isset($result->locked) && $result->locked === true;
    }

    /**
     * Whether this connection has the lock
     */
    private static function isLocked(CommunityResource $communityResource): bool
    {
        return DB::table('pg_locks')->where('locktype', 'advisory')->whereRaw('pid = pg_backend_pid()')
            ->whereRaw('classid::bigint = ? and objid::bigint = ?', [AdvisoryLocks::ARTICLE_CAPTURE, $communityResource->id % 2147483647])->exists();
    }

    private static function unlock(CommunityResource $communityResource): void
    {
        DB::select('select pg_advisory_unlock(?, ?)', [AdvisoryLocks::ARTICLE_CAPTURE, $communityResource->id % 2147483647]);
    }

    /**
     * The images that the stored text names stay, with their bytes and their disk in the row, and every other one goes. Only
     * under the lock: the images of a capture that runs have no text yet
     */
    private static function keepNamed(CommunityResource $communityResource): void
    {
        $text = ResourceCapture::query()->where('community_resource_id', $communityResource->id)->first(['id', 'markdown'])->markdown ?? '';
        $row = CommunityResource::query()->whereKey($communityResource->id)->first(['id', 'community_id', 'captured_images_disk']);
        $named = $row?->captured_images_disk;
        // A place that is closed shows no file: the row goes on naming it
        [$bytes, $keeper, $others] = [0, $named !== null && ! FilePlaces::knows($named) ? $named : null, []];
        foreach (array_filter(FilePlaces::disksOf(...CommunityResourceFiles::places($named, $row?->community_id)), FilePlaces::knows(...)) as $disk) {
            foreach (FilePlaces::files($disk, CommunityResourceFiles::imagesFolder($communityResource->cuid)) as $file) {
                if (str_contains($text, '/'.$file->path().')')) {
                    $bytes += $file->fileSize() ?? 0;
                    $keeper = $disk;
                } else {
                    $others[$disk][] = $file->path();
                }
            }
        }

        DB::transaction(static function () use ($communityResource, $text, $bytes, $keeper, $others): void {
            // The text can have gone since then, with its images: the row names none then
            CommunityResource::query()->whereKey($communityResource->id)->lock('for no key update')->first(['id']);
            if ($text !== '' && ResourceCapture::query()->where('community_resource_id', $communityResource->id)->doesntExist()) {
                [$bytes, $keeper] = [0, null];
            }
            DB::table('community_resources')->where('id', $communityResource->id)->update(['captured_images_bytes' => $bytes, 'captured_images_disk' => $keeper]);
            LooseFiles::going($others);
        });
    }

    /**
     * @param  Closure(string): ?string  $download
     * @param  int  $ownBytes  What is left of the room that the images of the capture before took
     * @param  ?NewFile  $first  The first image of this capture: the other ones go beside it
     */
    private static function storeOne(CommunityResource $communityResource, string $url, Closure $download, string $folder, int &$ownBytes, ?NewFile &$first): ?string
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
            $new = $first?->also($path) ?? FilePlaces::forNew($communityResource->community, KnowiiFileKind::Images, $path);
            $first ??= $new;
            $bytes = strlen($image['contents']);
            // Its room first, then its file: an image without room is a text, and the article stays whole
            StorageUse::reserve(
                $communityResource->community, null, KnowiiStorageKind::ArticleImages, $bytes,
                static function () use ($communityResource, $bytes, $new): null {
                    CommunityResourceFiles::addImagesBytes($communityResource->id, $bytes, $new->place);

                    return null;
                }, $ownBytes,
            );
            $isWritten = false;
            try {
                $isWritten = $new->write($image['contents']);
            } finally {
                if (! $isWritten) {
                    CommunityResourceFiles::addImagesBytes($communityResource->id, -$bytes, $new->place);
                }
            }
            if (! $isWritten) {
                Log::warning('Article image not written', ['resource' => $communityResource->cuid]);

                return null;
            }
            $ownBytes = max(0, $ownBytes - $bytes);
            // Asked after the file is written: when the resource is deleted later than this, its deletion takes the file
            if (CommunityResource::query()->whereKey($communityResource->id)->doesntExist()) {
                $new->giveUp();

                return null;
            }

            return FileAddress::of($new->path);
        } catch (BusinessException $e) {
            Log::debug('Article image skipped', ['reason' => $e->getMessage()]);

            return null;
        } finally {
            @unlink($source);
        }
    }
}
