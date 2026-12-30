<?php

namespace App\Support;

use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Post;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;

/**
 * Whether the reader of a request can open the member page of the author of an item (`can_open` on the author, #1586): the
 * reader and the author are both members of the community of the item now, the owner too (User::belongsToCommunity()). It is
 * the rule of the member page (MemberController::show) for a member. A name is a link only then.
 *
 * The answer says who is a member. A token gets it with the ability that the member list needs only (reader()).
 *
 * One query for the reader and all the authors of a page: preload() reads them, and each list of items calls it
 * (HasAuthor). An answer for one item asks for its author alone.
 */
final class AuthorLinks
{
    // Memo of the request: whether the reader and each author are members, by community and user
    private const string REQUEST_ATTRIBUTE = 'knowii.author-links';

    /**
     * Null when the reader is not a member of the community, or uses a token without the ability of the member list: the
     * answer then holds no such field
     */
    public static function canOpen(Request $request, int $communityId, User|UserProfile $author): ?bool
    {
        $reader = self::reader($request);
        if ($reader === null) {
            return null;
        }

        $userId = $author instanceof UserProfile ? $author->user_id : $author->id;
        self::load($request, $reader, [$communityId => [$userId]]);
        $known = self::known($request)[$communityId];

        return $known[$reader->id] ? $known[$userId] : null;
    }

    /**
     * Read the authors of these items, with the replies of a comment that are loaded
     *
     * @param  iterable<Post|Page|Comment|ChatMessage|CommunityResource|Event>  $items
     */
    public static function preload(Request $request, iterable $items): void
    {
        $reader = self::reader($request);
        if ($reader === null) {
            return;
        }

        $authors = [];
        foreach ($items as $item) {
            foreach (self::authorsOf($item) as $userId) {
                $authors[$item->community_id][] = $userId;
            }
        }
        self::load($request, $reader, $authors);
    }

    /**
     * The person who gets the field: null for a visitor, and for a token without `communities:read`, the ability of the
     * member list. The session of the application has every ability
     */
    private static function reader(Request $request): ?User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return null;
        }
        // A TransientToken (web session) or none, despite the PHPDoc of HasApiTokens
        /** @var PersonalAccessToken|TransientToken|null $token */
        $token = $user->currentAccessToken();

        return $token instanceof PersonalAccessToken && ! $token->can('communities:read') ? null : $user;
    }

    /**
     * @return list<int>
     */
    private static function authorsOf(Post|Page|Comment|ChatMessage|CommunityResource|Event $item): array
    {
        $ids = match (true) {
            $item instanceof Event => [$item->host_id, $item->relationLoaded('creator') ? $item->created_by : null],
            // The curator is a profile: its account is known when it is loaded
            $item instanceof CommunityResource => [$item->relationLoaded('curator') ? $item->curator?->user_id : null],
            $item instanceof Comment && $item->relationLoaded('replies') => [$item->author_id, ...$item->replies->map(static fn (Comment $reply): ?int => $reply->author_id)->all()],
            default => [$item->author_id],
        };

        return array_values(array_filter($ids, static fn (?int $id): bool => $id !== null));
    }

    /**
     * One query for the reader and the authors, also for the items of several communities ("Your events")
     *
     * @param  array<int, list<int>>  $authors  The accounts, by community
     */
    private static function load(Request $request, User $reader, array $authors): void
    {
        $known = self::known($request);
        $missing = [];
        foreach ($authors as $communityId => $userIds) {
            $unknown = array_filter([$reader->id, ...$userIds], static fn (int $id): bool => ! isset($known[$communityId][$id]));
            if ($unknown !== []) {
                $missing[$communityId] = $unknown;
            }
        }
        if ($missing === []) {
            return;
        }

        $communityIds = array_keys($missing);
        $userIds = array_values(array_unique(array_merge(...array_values($missing))));
        $members = CommunityMember::query()
            ->whereIn('community_id', $communityIds)
            ->whereIn('user_id', $userIds)
            ->select(['community_id', 'user_id'])
            ->union(Community::query()->toBase()->whereIn('id', $communityIds)->whereIn('owner_id', $userIds)->select(['id', 'owner_id']))
            ->get()
            ->map(static fn (CommunityMember $member): string => $member->community_id.':'.$member->user_id)
            ->flip();

        foreach ($missing as $communityId => $unknown) {
            foreach ($unknown as $userId) {
                $known[$communityId][$userId] = $members->has($communityId.':'.$userId);
            }
        }
        $request->attributes->set(self::REQUEST_ATTRIBUTE, $known);
    }

    /**
     * @return array<int, array<int, bool>>
     */
    private static function known(Request $request): array
    {
        /** @var array<int, array<int, bool>> $known */
        $known = $request->attributes->get(self::REQUEST_ATTRIBUTE, []);

        return $known;
    }
}
