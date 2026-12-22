<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\ModerationDecisionResource;
use App\Models\ModerationCase;
use App\Support\Pagination;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The decisions of the team of a community about the content or the membership of the person (#1394, slice R2b of the
 * reports design): the statement of reasons of each removal. A decision is of the account: a person who left or was
 * removed still reads it.
 */
class ModerationDecisionApiController extends Controller
{
    use ApiResponses;

    /**
     * The decisions about your content or your membership, in every community, newest first: what the team removed
     * (`content_action` `removed` or `removed_with_replies`, `member_removed`), the rule (`ground`), the note of the team,
     * whether a report of a member started it (`source`), the date, the words of the statement of reasons (`statement`: the
     * decision, the rule, how it started, its effect and how to contest it), and the copy of the content as it was reported. A
     * "keep" is not a decision about you and is not listed. Never who reported or who decided. The copy of a direct message
     * needs `messages:read` too with a token: without it, `content_copy` is null. Offset pagination (ADR 0011).
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('limit', description: 'Number of decisions (default 10, maximum 100)', type: 'int', example: 10)]
    #[QueryParameter('offset', description: 'Number of decisions to skip (default 0)', type: 'int', example: 0)]
    final public function index(Request $request): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;

        $page = Pagination::fromRequest($request)->apply(
            ModerationCase::query()->decisionsAbout($user)->with('community')->orderByDesc('decided_at')->orderByDesc('id')
        );

        return self::success('Decisions about your content', $page['metadata'], $page['items']->toResourceCollection(ModerationDecisionResource::class));
    }
}
