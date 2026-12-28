<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\CommunityStorageResource;
use App\Models\Community;
use App\Support\CommunityStorage;
use App\Traits\ApiResponses;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The storage of a community (#1909, ADR 0089): the same as its page
 */
class CommunityStorageApiController extends Controller
{
    use ApiResponses;

    /**
     * Read how much the files of the community take (owner and admins). `used_bytes` is a sum of now. `limit_bytes`, `left_bytes` and
     * `state` (`room`, `nearly_full` from 80 %, `full` when the largest image finds no room) are null when the instance has no
     * limit. The personal communities of one account share their limit: `scope` is then `account`, the numbers are of all of
     * them, and `community_bytes` is what this one takes.
     *
     * `kinds` are the films of the replays (`replays`), the images (`images`), the files of courses (`course_files`) and the images
     * of captured articles (`article_images`). `largest_files` are the 20 largest ones, with the place that shows each one. An image of a private
     * conversation has no name and no place (`is_private`). An image that nothing shows says when it goes by itself (`goes_on`).
     *
     * @throws AuthenticationException
     */
    final public function show(Request $request, Community $community): JsonResponse
    {
        Gate::authorize('viewStorage', $community);

        return self::success('Storage of the community', null, CommunityStorageResource::make(CommunityStorage::for($community, $request->user() ?? throw new AuthenticationException)));
    }
}
