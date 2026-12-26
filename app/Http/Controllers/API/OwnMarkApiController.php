<?php

namespace App\Http\Controllers\API;

use App\Contracts\Pages\TracksLessonProgress;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Support\ProgramAccess;
use App\Traits\ApiResponses;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The own marks of a member (#1881, ADR 0086, design 8): a person always takes their own mark back.
 */
class OwnMarkApiController extends Controller
{
    use ApiResponses;

    /**
     * Take your own mark back.
     *
     * Takes back what you marked as done on a lesson or a page of this community, also when it is closed for you now. The
     * answer is the same 204 without a body for each cuid, with a mark or without one.
     *
     * @throws AuthenticationException
     */
    final public function destroy(Request $request, Community $community, string $page): Response
    {
        $user = $request->user() ?? throw new AuthenticationException;
        ProgramAccess::ensureMember($user, $community);
        app(TracksLessonProgress::class)->takeBack($user, $community, $page);

        return self::deleted();
    }
}
