<?php

namespace App\Support;

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiLimit;
use App\Enums\KnowiiStorageKind;
use App\Exceptions\StorageFullException;
use App\Models\Community;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * What the files of a community take (#1909, ADR 0089): the one sum, over its rows. Nothing counts up or down, so the sum is
 * right after an upload, a delete, a cascade, an import and a restore.
 *
 * The films of its replays with the raw files of its recordings, the images of the community with their smaller versions, the files of its courses and the images of
 * its captured articles count. Links, text, the picture of an account and the cover of a resource do not. The personal communities of one account
 * share one storage: each of them gives the sum of all.
 *
 * A new file asks for its room here: `assertRoom` before the work on the file, then `reserve` around the write of its row. A film
 * that is there already asks nothing: `record` counts it.
 */
final class StorageUse
{
    /**
     * The bytes that the files take
     */
    public static function of(Community $community): int
    {
        return array_sum(self::ofKinds($community));
    }

    /**
     * The same, for each kind of file
     *
     * @return array{replays: int, images: int, course_files: int, article_images: int}
     */
    public static function ofKinds(Community $community): array
    {
        return self::sums(...self::scope($community));
    }

    /**
     * Whether nothing more fits: a recording that has not begun is refused then (#1939)
     */
    public static function isFull(Community $community): bool
    {
        $limit = Features::limit($community, KnowiiLimit::Storage);

        return $limit !== null && self::of($community) >= $limit;
    }

    /**
     * The bytes of this community alone: also for a personal one
     */
    public static function ofThisOne(Community $community): int
    {
        return array_sum(self::sums('= ?', $community->id));
    }

    /**
     * The bytes of each community that has a file, by its id: in one question, for an operator who reads about all of them. It counts
     * the same rows as `sums`. A personal community has its own files here, without the other ones of the account
     *
     * @return array<int, int>
     */
    public static function ofEach(): array
    {
        /** @var list<object{community_id: int, bytes: int}> $rows */
        $rows = DB::select(
            'SELECT community_id, sum(bytes)::bigint AS bytes FROM ('
            .'SELECT community_id, size_bytes AS bytes FROM replays WHERE size_bytes IS NOT NULL '
            .'UNION ALL SELECT community_id, size_bytes FROM recordings WHERE size_bytes > 0 '
            .'UNION ALL SELECT community_id, coalesce(stored_bytes, size_bytes) FROM uploads '
            .'UNION ALL SELECT community_id, size_bytes FROM course_materials WHERE size_bytes IS NOT NULL '
            .'UNION ALL SELECT community_id, captured_images_bytes FROM community_resources WHERE captured_images_bytes > 0'
            .') AS files GROUP BY community_id',
        );

        return array_column($rows, 'bytes', 'community_id');
    }

    /**
     * How many films, images, course files and articles with images there are
     *
     * @return array{replays: int, images: int, course_files: int, article_images: int}
     */
    public static function countOfKinds(Community $community): array
    {
        [$in, $target] = self::scope($community);
        /** @var object{replays: int, images: int, course_files: int, article_images: int} $counts */
        $counts = DB::selectOne(
            "SELECT (SELECT count(*) FROM replays WHERE size_bytes IS NOT NULL AND community_id {$in}) "
            ."+ (SELECT count(*) FROM recordings WHERE size_bytes > 0 AND community_id {$in}) AS replays, "
            ."(SELECT count(*) FROM uploads WHERE community_id {$in}) AS images, "
            ."(SELECT count(*) FROM course_materials WHERE size_bytes IS NOT NULL AND community_id {$in}) AS course_files, "
            ."(SELECT count(*) FROM community_resources WHERE captured_images_bytes > 0 AND community_id {$in}) AS article_images",
            [$target, $target, $target, $target, $target],
        );

        return ['replays' => $counts->replays, 'images' => $counts->images, 'course_files' => $counts->course_files, 'article_images' => $counts->article_images];
    }

    /**
     * The communities that share this storage
     *
     * @return list<int>
     */
    public static function communitiesOf(Community $community): array
    {
        return $community->visibility === KnowiiCommunityVisibility::Personal
            ? array_values(Community::query()->where('owner_id', $community->owner_id)->where('visibility', KnowiiCommunityVisibility::Personal)->get(['id'])->map(static fn (Community $one): int => $one->id)->all())
            : [$community->id];
    }

    /**
     * @param  literal-string  $in
     * @return array{replays: int, images: int, course_files: int, article_images: int}
     */
    private static function sums(string $in, int $target): array
    {
        /** @var object{replays: int, images: int, course_files: int, article_images: int} $sums */
        $sums = DB::selectOne(
            "SELECT (SELECT coalesce(sum(size_bytes), 0)::bigint FROM replays WHERE size_bytes IS NOT NULL AND community_id {$in}) "
            ."+ (SELECT coalesce(sum(size_bytes), 0)::bigint FROM recordings WHERE size_bytes > 0 AND community_id {$in}) AS replays, "
            ."(SELECT coalesce(sum(coalesce(stored_bytes, size_bytes)), 0)::bigint FROM uploads WHERE community_id {$in}) AS images, "
            ."(SELECT coalesce(sum(size_bytes), 0)::bigint FROM course_materials WHERE size_bytes IS NOT NULL AND community_id {$in}) AS course_files, "
            ."(SELECT coalesce(sum(captured_images_bytes), 0)::bigint FROM community_resources WHERE captured_images_bytes > 0 AND community_id {$in}) AS article_images",
            [$target, $target, $target, $target, $target],
        );

        return ['replays' => $sums->replays, 'images' => $sums->images, 'course_files' => $sums->course_files, 'article_images' => $sums->article_images];
    }

    /**
     * The quick answer before the work on a file: it takes no lock, so only `reserve` decides
     *
     * @param  ?User  $user  Who reads the refusal; null: nobody
     * @param  int  $bytes  What the file takes; 1 when it is not known yet: any file needs some room
     *
     * @throws StorageFullException
     */
    public static function assertRoom(Community $community, ?User $user, KnowiiStorageKind $kind, int $bytes = 1): void
    {
        $limit = Features::limit($community, KnowiiLimit::Storage);
        if ($limit !== null && self::of($community) + $bytes > $limit) {
            self::reserve($community, $user, $kind, $bytes, static fn (): null => null);
        }
    }

    /**
     * Writes the row of a file, when the file has room: the row and the check are one step for everybody who adds a file at the
     * same moment. The file itself is written before, and the caller deletes it when this throws.
     *
     * Two people wait for each other at the lock, and the sum is a statement of its own after it: so the second one reads the row
     * that the first one committed. The limit is the one of the row under the lock, because a plan can end while the file waits (#1910).
     * Without a limit there is no sum, and without plans no lock either.
     *
     * @template TRow of Model|null
     *
     * @param  ?User  $user  Who reads the refusal; null: nobody
     * @param  Closure(): TRow  $write
     * @param  int  $ownBytes  Room that the same act gave back: up to this, the file goes through in a full community too
     * @return TRow
     *
     * @throws StorageFullException
     */
    public static function reserve(Community $community, ?User $user, KnowiiStorageKind $kind, int $bytes, Closure $write, int $ownBytes = 0): ?Model
    {
        if (! Features::limitCanChange($community, KnowiiLimit::Storage)) {
            return DB::transaction($write);
        }

        // The refusal leaves the transaction as a value: the message to the managers commits with it, then it is thrown
        $result = DB::transaction(static function () use ($community, $user, $kind, $bytes, $write, $ownBytes): array|StorageFullException {
            $limit = Features::limit(self::lock($community), KnowiiLimit::Storage);
            if ($limit === null) {
                return ['row' => $write()];
            }
            $used = self::of($community);
            if ($used + $bytes > $limit && $bytes > $ownBytes) {
                StorageAlerts::check($community, $used, $used, $limit);

                return StorageMessages::refusal($community, $user, $kind, $bytes, $used, $limit);
            }

            $row = $write();
            StorageAlerts::check($community, $used, self::of($community), $limit);

            return ['row' => $row];
        });

        return $result instanceof StorageFullException ? throw $result : $result['row'];
    }

    /**
     * Writes the row of a file that exists already, and that nobody can refuse any more: the film of a session that is over. It
     * counts, the managers are told as after an upload, and a full community keeps it.
     *
     * `$write` runs under the lock of the community, also of a personal one, whose storage has the lock of the account: a delete of
     * the community or of a space waits, and then finds the row with its file. It takes the lock of the event after it, as every
     * writer does (community, space, event), and writes nothing when the event is gone: the caller then deletes the file.
     *
     * @template TRow of Model|null
     *
     * @param  Closure(): TRow  $write
     * @return TRow
     */
    public static function record(Community $community, Closure $write): ?Model
    {
        return DB::transaction(static function () use ($community, $write): ?Model {
            $now = Community::query()->whereKey($community->id)->lock('for no key update')->firstOrFail();
            self::lock($community);
            $before = self::of($community);
            $row = $write();
            $limit = Features::limit($now, KnowiiLimit::Storage);
            if ($limit !== null && $row !== null) {
                StorageAlerts::check($community, $before, self::of($community), $limit);
            }

            return $row;
        });
    }

    /**
     * One file at a time for each storage: the community, or the account for the personal ones. `for no key update` lets every
     * other write go on: a post, a comment or a new member names the row and does not wait
     *
     * @return Community The community of now. No plan limits a personal one, so its row says nothing about a limit
     */
    private static function lock(Community $community): Community
    {
        if ($community->visibility !== KnowiiCommunityVisibility::Personal) {
            return Community::query()->whereKey($community->id)->lock('for no key update')->firstOrFail();
        }
        User::query()->whereKey($community->owner_id)->lock('for no key update')->firstOrFail(['id']);

        return $community;
    }

    /**
     * Which communities share the storage: this one, or every personal community of its owner
     *
     * @return array{0: literal-string, 1: int}
     */
    private static function scope(Community $community): array
    {
        return $community->visibility === KnowiiCommunityVisibility::Personal
            ? ["IN (SELECT id FROM communities WHERE visibility = 'personal' AND owner_id = ?)", $community->owner_id]
            : ['= ?', $community->id];
    }
}
