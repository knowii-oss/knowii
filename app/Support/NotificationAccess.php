<?php

namespace App\Support;

use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\Notification;
use App\Models\NotificationFollow;
use App\Models\NotificationSpaceLevel;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;
use App\Support\Films\FilmMessages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;

/**
 * The access rule of the notifications (#1474, ADR 0042, design 6.8): a member is told about an item only while they
 * can view it. The rule is checked when a row is written, when the list and the count are read, and when the access
 * groups, the members or the visibility of a space change. A row that fails the check is deleted.
 *
 * "Can view" is the community membership plus SpacePolicy::view, the one place that knows the rule (ADR 0025, 0041). The
 * lines about a decision on a report (level 0, #1480) follow the role of the person in the case (ModerationNotices), never
 * the membership. The line about a new report stands while its case is open and waits for the person. The line
 * about a full storage (#1909) stands while the person manages the community and the storage has a limit, and the one about a full
 * community (#1910) while its plan has the number that the line says. A line about a comment
 * of a lesson also needs what the comments need: the quiz of the lesson, when it gives a grade (LessonCommentAccess, #1440). A line
 * about a message of an open session needs the right to join it (SessionChat, #1935). A line about a film stands while it waits for its
 * person, who runs the event (FilmMessages, #1940).
 */
final class NotificationAccess
{
    /**
     * Whether the member can view what happens in the space of the community. A null space (an item without a space)
     * needs the membership only.
     */
    public static function canView(User $user, Community $community, ?Space $space): bool
    {
        // A public space is readable by everyone, but only a member of the community is told about it
        if (! $user->belongsToCommunity($community)) {
            return false;
        }

        if ($space === null) {
            return true;
        }

        $space->setRelation('community', $community);

        return Gate::forUser($user)->allows('view', $space);
    }

    /**
     * The members, among the given ones, who do not read this item yet because of the quiz of its lesson (#1440), by id
     *
     * @param  Collection<int, User>  $users
     * @return array<int, true>
     */
    public static function closedByQuiz(Collection $users, Post|Comment|ChatMessage $item): array
    {
        $page = $item instanceof Comment ? $item->page : null;
        if ($page === null) {
            return [];
        }
        $closed = LessonCommentAccess::closedAmong(array_values($users->map(static fn (User $user): array => [$user, $page])->all()));
        $ids = [];
        foreach ($users as $user) {
            if (isset($closed[LessonCommentAccess::key($user->id, $page->id)])) {
                $ids[$user->id] = true;
            }
        }

        return $ids;
    }

    /**
     * The spaces of the community that the member can view, by id (#1476): the reading rule of SpacePolicy::view for each
     * space, with no query per space (ReadableSpaces).
     *
     * @return Collection<int, Space>
     */
    public static function viewableSpaces(User $user, Community $community): Collection
    {
        // A public space is readable by everyone, but only a member of the community is told about it
        if (! $user->belongsToCommunity($community)) {
            return new Collection;
        }

        $spaces = Space::query()->where('community_id', $community->id)->get();
        $spaces->each(static fn (Space $space) => $space->setRelation('community', $community));

        return ReadableSpaces::among($user, $spaces);
    }

    /**
     * The members, among the given ones, who can view what happens in the space of the community. The members need their
     * communities and their access groups loaded, and the space its access groups and its space group: the check then
     * runs no query per member (one query for the roles of all the members of a "groups" space).
     *
     * @param  Collection<int, User>  $users
     * @return Collection<int, User>
     */
    public static function viewers(Collection $users, Community $community, ?Space $space): Collection
    {
        $ids = array_values(array_map(static fn ($id): int => is_numeric($id) ? (int) $id : 0, $users->modelKeys()));

        return CommunityRoles::withKnownAdmins($community, $ids, static fn () => $users->filter(static fn (User $user): bool => self::canView($user, $community, $space))->values());
    }

    /**
     * Delete the follows and the space levels of the members who cannot view their space any more (#1475, ADR 0042): the
     * "groups" spaces of the community, or one space. The choices of a member who left the community go with
     * PrunesNotifications::forMember. The members, the communities and the spaces load once per chunk of rows.
     *
     * @return int The number of rows deleted
     */
    public static function pruneChoices(Community $community, ?Space $space = null): int
    {
        $spaces = Space::query()
            ->with(['accessGroups', 'spaceGroup.accessGroups'])
            ->where('community_id', $community->id)
            ->when($space !== null, static fn (Builder $query) => $query->whereKey($space?->id), static fn (Builder $query) => $query->where('visibility', KnowiiSpaceVisibility::Groups->value))
            ->get()
            ->keyBy('id');
        if ($spaces->isEmpty()) {
            return 0;
        }

        $deleted = 0;

        NotificationSpaceLevel::query()->whereIn('space_id', $spaces->modelKeys())->chunkById(500, static function (Collection $levels) use ($community, $spaces, &$deleted): void {
            $users = User::query()->with(['communities', 'accessGroups'])->whereIn('id', $levels->pluck('user_id')->unique()->values()->all())->get()->keyBy('id');
            $doomed = $levels->filter(static function (NotificationSpaceLevel $level) use ($community, $spaces, $users): bool {
                $user = $users->get($level->user_id);

                return $user !== null && ! self::canView($user, $community, $spaces->get($level->space_id));
            });
            NotificationSpaceLevel::query()->whereIn('id', $doomed->modelKeys())->delete();
            $deleted += $doomed->count();
        });

        $inSpaces = static fn (Builder $query): Builder => $query
            ->whereIn('post_id', Post::query()->whereIn('space_id', $spaces->modelKeys())->select('id'))
            ->orWhereIn('chat_message_id', ChatMessage::query()->whereIn('space_id', $spaces->modelKeys())->select('id'));
        NotificationFollow::query()->where($inSpaces)->chunkById(500, static function (Collection $follows) use ($community, $spaces, &$deleted): void {
            $users = User::query()->with(['communities', 'accessGroups'])->whereIn('id', $follows->pluck('user_id')->unique()->values()->all())->get()->keyBy('id');
            $postSpaces = Post::query()->whereIn('id', $follows->pluck('post_id')->filter()->values()->all())->pluck('space_id', 'id');
            $messageSpaces = ChatMessage::query()->whereIn('id', $follows->pluck('chat_message_id')->filter()->values()->all())->pluck('space_id', 'id');
            $doomed = $follows->filter(static function (NotificationFollow $follow) use ($community, $spaces, $users, $postSpaces, $messageSpaces): bool {
                $user = $users->get($follow->user_id);
                $spaceId = $follow->post_id !== null ? $postSpaces->get($follow->post_id) : $messageSpaces->get($follow->chat_message_id);

                return $user !== null && is_numeric($spaceId) && ! self::canView($user, $community, $spaces->get((int) $spaceId));
            });
            NotificationFollow::query()->whereIn('id', $doomed->modelKeys())->delete();
            $deleted += $doomed->count();
        });

        return $deleted;
    }

    /**
     * Delete the rows of the query whose recipient cannot view their item any more, and tell the recipients. The
     * members, the communities and the spaces load once for all the rows (no query per row).
     *
     * @param  Builder<Notification>  $rows
     * @return int The number of rows deleted
     */
    public static function prune(Builder $rows): int
    {
        /** @var Collection<int, Notification> $candidates */
        $candidates = (clone $rows)->get(['notifications.id', 'notifications.cuid', 'notifications.user_id', 'notifications.community_id', 'notifications.space_id', 'notifications.kind', 'notifications.comment_id', 'notifications.chat_message_id', 'notifications.moderation_case_id', 'notifications.storage_alert_id', 'notifications.member_alert_id', 'notifications.event_id', 'notifications.dedupe_key']);
        if ($candidates->isEmpty()) {
            return 0;
        }

        $spaces = Space::query()
            ->with(['accessGroups', 'spaceGroup.accessGroups'])
            ->whereIn('id', $candidates->pluck('space_id')->filter()->unique()->values()->all())
            ->get()
            ->keyBy('id');
        $communities = Community::query()
            ->whereIn('id', $candidates->pluck('community_id')->merge($spaces->pluck('community_id'))->unique()->values()->all())
            ->get()
            ->keyBy('id');
        $users = User::query()->with(['communities', 'accessGroups'])->whereIn('id', $candidates->pluck('user_id')->unique()->values()->all())->get()->keyBy('id');

        $candidates->loadMissing('memberAlert');
        $ofCases = ModerationNotices::withStandingRole($candidates);
        $behindQuiz = self::behindQuiz($candidates, $spaces, $communities, $users);
        $aboutFilms = FilmMessages::standing($candidates, $users);
        // All the messages here are of open sessions, so one answer stands for each person and event
        $readsSession = [];
        $ofSessions = SessionChat::ofOpenSessions(array_values(array_filter($candidates->pluck('chat_message_id')->unique()->all(), is_int(...))))->keyBy('id');

        $loose = [];
        $doomed = $candidates->filter(function (Notification $row) use ($spaces, $communities, $users, $ofCases, $behindQuiz, $aboutFilms, $ofSessions, &$readsSession, &$loose): bool {
            if ($row->moderation_case_id !== null) {
                return ! isset($ofCases[$row->id]);
            }
            $user = $users->get($row->user_id);
            $community = $communities->get($row->community_id);
            if ($user === null || $community === null) {
                return false;
            }
            if (in_array($row->kind, KnowiiNotificationKind::ofOwnReplay(), true)) {
                // About their own picture and voice: it needs no access to the event, and leads to their list of recordings without it
                if ($row->space_id !== null && ! self::canView($user, $community, $spaces->get($row->space_id))) {
                    $loose[] = $row->id;
                }

                return false;
            }
            if ($row->storage_alert_id !== null) {
                return ! StorageAlerts::isFor($user, $community);
            }
            if ($row->memberAlert !== null) {
                return ! MemberAlerts::isFor($user, $community, $row->memberAlert);
            }
            $space = $row->space_id === null ? null : $spaces->get($row->space_id);

            if (isset($behindQuiz[$row->id]) || ! self::canView($user, $community, $space)) {
                return true;
            }
            if ($row->kind === KnowiiNotificationKind::EventRecording) {
                return ! isset($aboutFilms[$row->id]);
            }
            $ofSession = $ofSessions->get($row->chat_message_id);

            return $ofSession !== null && ! ($readsSession[$user->id.':'.$ofSession->event_id] ??= SessionChat::reads($user, $ofSession));
        });
        if ($loose !== []) {
            // toBase: the update must not touch updated_at, which orders the list
            Notification::query()->whereIn('id', Notification::query()->whereKey($loose)->orderBy('id')->lockForUpdate()->select('id'))->toBase()->update(['space_id' => null]);
        }
        if ($doomed->isEmpty()) {
            return 0;
        }

        // In the order of the ids, as every action that locks lines (ADR 0042, point 21)
        Notification::query()->whereIn('id', Notification::query()->whereIntegerInRaw('id', $doomed->modelKeys())->orderBy('id')->lockForUpdate()->select('id'))->delete();
        NotificationEvents::changed($doomed);

        return $doomed->count();
    }

    /**
     * The lines about a comment of a lesson whose quiz the member did not answer yet (#1440), by id. A fixed number of queries,
     * whatever the number of lines
     *
     * @param  Collection<int, Notification>  $rows
     * @param  Collection<int, Space>  $spaces
     * @param  Collection<int, Community>  $communities
     * @param  Collection<int, User>  $users
     * @return array<int, true>
     */
    private static function behindQuiz(Collection $rows, Collection $spaces, Collection $communities, Collection $users): array
    {
        $commentIds = $rows->pluck('comment_id')->filter()->unique()->values()->all();
        if ($commentIds === []) {
            return [];
        }
        // Without the text of the lessons
        $comments = Comment::query()->with(['page' => static fn (Relation $query) => $query->select(['id', 'cuid', 'space_id', 'community_id'])])->whereIntegerInRaw('id', $commentIds)->whereNotNull('page_id')->get(['id', 'page_id'])->keyBy('id');

        $pairs = [];
        $keys = [];
        foreach ($rows as $row) {
            $page = $comments->get($row->comment_id)?->page;
            $user = $users->get($row->user_id);
            $space = $page === null ? null : $spaces->get($page->space_id);
            $community = $space === null ? null : $communities->get($space->community_id);
            if ($page !== null && $user !== null && $space !== null && $community !== null) {
                $page->setRelation('space', $space->setRelation('community', $community));
                $pairs[] = [$user, $page];
                $keys[$row->id] = LessonCommentAccess::key($user->id, $page->id);
            }
        }
        $closed = LessonCommentAccess::closedAmong($pairs);

        return array_map(static fn (): bool => true, array_filter($keys, static fn (string $key): bool => isset($closed[$key])));
    }
}
