<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiStorageKind;
use App\Enums\KnowiiStoragePlace;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\CourseMaterial;
use App\Models\Post;
use App\Models\Replay;
use App\Models\Space;
use App\Models\Upload;
use App\Models\UploadUsage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The largest files of a storage, each one with the place where a person deletes it (#1909).
 *
 * The policies of the items decide which place this reader sees. An image of a private conversation counts, so it is in the list,
 * with its size only: no text, no link, no date and nobody's name, also for the owner of the community (ADR 0028). Every image is
 * named by its place, in the same way: its alternative text is not in the list. A course file and an article have a name.
 *
 * @phpstan-type StoragePlace array{kind: KnowiiStoragePlace, title: string|null, space: string, community: string|null, url: string, others: int}
 * @phpstan-type LargestFile array{kind: KnowiiStorageKind, name: string|null, bytes: int, place: StoragePlace|null, is_private: bool, goes_on: CarbonImmutable|null}
 */
final readonly class LargestFiles
{
    /**
     * @param  list<int>  $communities  The communities that share the storage
     */
    private function __construct(private Community $community, private array $communities, private User $reader) {}

    /**
     * @return list<LargestFile>
     */
    public static function of(Community $community, User $reader): array
    {
        $list = new self($community, StorageUse::communitiesOf($community), $reader);
        // The role of the reader is read once, not for each file
        $files = CommunityRoles::withKnownReader($reader, $community, static fn (): array => [...$list->films(), ...$list->images(), ...$list->courseFiles(), ...$list->articles()]);
        usort($files, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);

        return array_slice($files, 0, Constants::MAX_LARGEST_FILES);
    }

    /**
     * The films of the replays (#1937). A film has no name of its own: its place is its event
     *
     * @return list<LargestFile>
     */
    private function films(): array
    {
        return array_values(Replay::query()->whereIn('community_id', $this->communities)->whereNotNull('size_bytes')
            ->with(['event.community', 'event.space.community'])
            ->orderByDesc('size_bytes')->orderBy('id')->limit(Constants::MAX_LARGEST_FILES)->get()
            ->map(function (Replay $film): array {
                $event = $film->event;

                return self::file(
                    KnowiiStorageKind::Replays, null, (int) $film->size_bytes,
                    Gate::forUser($this->reader)->check('view', $event)
                        ? $this->place(KnowiiStoragePlace::Event, $event->title, $event->space, ItemAddress::ofPage($event, $event->space->community, $event->space))
                        : null,
                );
            })->all());
    }

    /**
     * @return list<LargestFile>
     */
    private function images(): array
    {
        $uploads = Upload::query()->whereIn('community_id', $this->communities)
            ->orderByRaw('coalesce(stored_bytes, size_bytes) DESC')->orderBy('id')->limit(Constants::MAX_LARGEST_FILES)->get();
        [$usages, $counts] = $this->usagesOf($uploads);

        $files = [];
        foreach ($uploads as $upload) {
            [$others, $private] = $counts[$upload->id] ?? [0, 0];
            $usage = $usages->get($upload->id);
            $place = $usage === null ? null : $this->placeOfImage($usage, $others);
            $isUsed = $usage !== null || $private > 0;

            $files[] = [
                'kind' => KnowiiStorageKind::Images,
                'name' => null,
                'bytes' => $upload->stored_bytes ?? $upload->size_bytes,
                'place' => $place,
                'is_private' => $isUsed && $place === null,
                'goes_on' => $isUsed ? null : self::nightOfPrune($upload),
            ];
        }

        return $files;
    }

    /**
     * The first place of each image that is not a private conversation, and how many more there are of both kinds
     *
     * @param  Collection<int, Upload>  $uploads
     * @return array{0: Collection<int, UploadUsage>, 1: array<int, array{0: int, 1: int}>} By the id of the upload: the place, then the other places and the private ones
     */
    private function usagesOf(Collection $uploads): array
    {
        /** @var list<object{upload_id: int, first_id: int|null, shown: int, private: int}> $rows */
        $rows = DB::table('upload_usages')
            ->leftJoin('chat_messages', 'chat_messages.id', '=', 'upload_usages.chat_message_id')
            ->whereIn('upload_usages.upload_id', $uploads->modelKeys())
            ->groupBy('upload_usages.upload_id')
            ->selectRaw('upload_usages.upload_id, min(upload_usages.id) FILTER (WHERE chat_messages.conversation_id IS NULL) AS first_id, count(*) FILTER (WHERE chat_messages.conversation_id IS NULL) AS shown, count(chat_messages.conversation_id) AS private')
            ->get()->all();

        return [
            UploadUsage::query()->whereKey(array_filter(array_column($rows, 'first_id')))
                ->with(['post.space.community', 'comment.post.space.community', 'comment.communityResource.space.community', 'comment.event.space.community', 'comment.page.space.community', 'page.space.community', 'chatMessage.space.community', 'chatMessage.event.community', 'chatMessage.event.space.community', 'chatMessage.parent', 'event.community', 'event.space.community', 'spaceLockScreen.space.community'])
                ->get()->keyBy('upload_id'),
            array_column(array_map(static fn (object $row): array => ['id' => $row->upload_id, 'counts' => [max(0, $row->shown - 1), $row->private]], $rows), 'counts', 'id'),
        ];
    }

    /**
     * @return StoragePlace|null Null: this reader may not see it
     */
    private function placeOfImage(UploadUsage $usage, int $others): ?array
    {
        if ($usage->spaceLockScreen !== null) {
            $space = $usage->spaceLockScreen->space;

            return Gate::forUser($this->reader)->check('manageLockScreen', $space)
                ? $this->place(KnowiiStoragePlace::LockScreen, null, $space, route('lock-screens.edit', self::routeOf($space)), $others)
                : null;
        }
        if ($usage->chatMessage?->event !== null) {
            $event = $usage->chatMessage->event;

            return SessionChat::reads($this->reader, $usage->chatMessage)
                ? $this->place(KnowiiStoragePlace::ChatMessage, $event->title, $event->space, ItemAddress::forMail($usage->chatMessage, $event->space->community, $event->space, $event), $others)
                : null;
        }
        if ($usage->chatMessage !== null) {
            $space = $usage->chatMessage->space;

            return $space !== null && Gate::forUser($this->reader)->check('view', $space)
                ? $this->place(KnowiiStoragePlace::ChatMessage, null, $space, ItemAddress::forMail($usage->chatMessage, $space->community, $space, null), $others)
                : null;
        }

        $item = $usage->post ?? $usage->comment ?? $usage->page ?? $usage->event;
        if ($item === null || ! Gate::forUser($this->reader)->check('view', $item)) {
            return null;
        }
        if ($usage->comment !== null) {
            $subject = $usage->comment->subject();
            $url = ItemAddress::ofComment(ItemAddress::ofPage($subject, $subject->space->community, $subject->space), $usage->comment);

            return $this->place(KnowiiStoragePlace::Comment, $subject->commentTitle(), $subject->space, $url, $others);
        }
        if ($usage->page !== null) {
            return $this->place(KnowiiStoragePlace::Page, $usage->page->title, $usage->page->space, route('pages.show', [...self::routeOf($usage->page->space), 'pageSlug' => $usage->page->slug]), $others);
        }

        $page = $usage->post ?? $usage->event;

        return $page === null ? null : $this->place(
            $page instanceof Post ? KnowiiStoragePlace::Post : KnowiiStoragePlace::Event, $page->title, $page->space, ItemAddress::ofPage($page, $page->space->community, $page->space), $others,
        );
    }

    /**
     * @return list<LargestFile>
     */
    private function courseFiles(): array
    {
        return array_values(CourseMaterial::query()->whereIn('community_id', $this->communities)->whereNotNull('size_bytes')
            ->with(['space.community', 'page'])
            ->orderByDesc('size_bytes')->orderBy('id')->limit(Constants::MAX_LARGEST_FILES)->get()
            ->map(function (CourseMaterial $material): array {
                $canRead = Gate::forUser($this->reader)->check('view', $material->space);
                // A section has no page of its own: the course shows its files
                $isLesson = $material->page !== null && ! $material->page->isSection();
                $url = $isLesson
                    ? route('pages.show', [...self::routeOf($material->space), 'pageSlug' => $material->page->slug])
                    : route('spaces.show', self::routeOf($material->space));

                return self::file(
                    KnowiiStorageKind::CourseFiles, $canRead ? ($material->file_name ?? $material->title) : null, (int) $material->size_bytes,
                    $canRead ? $this->place($material->page === null ? KnowiiStoragePlace::Course : KnowiiStoragePlace::Page, $material->page?->title, $material->space, $url) : null,
                );
            })->all());
    }

    /**
     * @return list<LargestFile>
     */
    private function articles(): array
    {
        return array_values(CommunityResource::query()->whereIn('community_id', $this->communities)->where('captured_images_bytes', '>', 0)
            ->with(['space.community'])
            ->orderByDesc('captured_images_bytes')->orderBy('id')->limit(Constants::MAX_LARGEST_FILES)->get()
            ->map(function (CommunityResource $article): array {
                $canRead = Gate::forUser($this->reader)->check('view', $article->space);

                return self::file(
                    KnowiiStorageKind::ArticleImages, $canRead ? $article->name : null, (int) $article->captured_images_bytes,
                    $canRead ? $this->place(KnowiiStoragePlace::Article, null, $article->space, ItemAddress::ofPage($article, $article->space->community, $article->space)) : null,
                );
            })->all());
    }

    /**
     * @param  StoragePlace|null  $place
     * @return LargestFile
     */
    private static function file(KnowiiStorageKind $kind, ?string $name, int $bytes, ?array $place): array
    {
        return ['kind' => $kind, 'name' => $name, 'bytes' => $bytes, 'place' => $place, 'is_private' => $place === null, 'goes_on' => null];
    }

    /**
     * @return StoragePlace
     */
    private function place(KnowiiStoragePlace $kind, ?string $title, Space $space, string $url, int $others = 0): array
    {
        return [
            'kind' => $kind,
            'title' => $title,
            'space' => $space->name,
            // The storage of an account: the file is in another of its personal communities
            'community' => $space->community_id === $this->community->id ? null : $space->community->name,
            'url' => $url,
            'others' => $others,
        ];
    }

    /**
     * @return array{communitySlug: string, spaceSlug: string}
     */
    private static function routeOf(Space $space): array
    {
        return ['communitySlug' => $space->community->slug, 'spaceSlug' => $space->slug];
    }

    /**
     * When `uploads:prune` deletes an image that nothing shows: its next run when the image is old enough, else its first run after
     * that day
     */
    private static function nightOfPrune(Upload $upload): CarbonImmutable
    {
        $from = CarbonImmutable::now()->max($upload->created_at->toImmutable()->addDays(Retention::unusedUploadsDays()));
        $run = $from->setTimeFromTimeString(Constants::UPLOADS_PRUNE_TIME);

        return $run->greaterThan($from) ? $run : $run->addDay();
    }
}
