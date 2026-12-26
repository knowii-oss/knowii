<?php

namespace App\Http\Resources\Concerns;

use App\Http\Resources\AuthorResource;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Post;
use App\Models\User;
use App\Models\UserProfile;
use App\Support\AuthorLinks;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\MissingValue;

/**
 * For the resource of an item that a member wrote, hosts or added: the author with `can_open`, read once for a whole list
 */
trait HasAuthor
{
    /**
     * Null when the author deleted their account
     */
    private static function authorOf(Request $request, int $communityId, User|UserProfile|null $author): ?AuthorResource
    {
        return $author === null ? null : $author->toResource(AuthorResource::class)->withCanOpen(AuthorLinks::canOpen($request, $communityId, $author));
    }

    /**
     * A list reads the reader and all its authors first, so the number of queries does not depend on the number of authors
     *
     * @param  iterable<int, Post|Comment|ChatMessage|CommunityResource|Event>|MissingValue  $resource
     */
    protected static function newCollection($resource): AnonymousResourceCollection
    {
        if (! $resource instanceof MissingValue) {
            AuthorLinks::preload(request(), $resource);
        }

        return new AnonymousResourceCollection($resource, static::class);
    }
}
