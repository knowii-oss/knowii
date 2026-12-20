<?php

namespace App\Http\Controllers\API;

use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiReportItemKind;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Models\ModerationCase;
use App\Support\Pagination;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The queue of the team of a community (#1394, slice R2a of the reports design): the moderation cases that the person may
 * decide, their count, and one case. "May decide" is ModerationCasePolicy: the right "delete content", a rank above the
 * author of the case, and the read of the space of the item. A case that the person may not read answers as a case that
 * does not exist (404), and no list or count holds it. These routes only read: the decision comes with slice R2b.
 */
class ModerationCaseApiController extends Controller
{
    use ApiResponses;

    /**
     * The cases of the community that you may decide on. `status=open` (the default): the open cases, oldest first.
     * `status=closed`: the decided cases and the cases that closed without a decision (`gone`, `not_decided`), the latest
     * close first. A line holds the item, its author, the excerpt of the copy as it was reported, the number of reports and
     * their reasons, and the decision; never who reported. 403 for a person without the right "delete content" in the
     * community. Offset pagination (ADR 0011).
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('status', description: 'open (default) or closed', type: 'string', example: 'open')]
    #[QueryParameter('itemKind', description: 'Only one kind of item: post, comment, chat_message, direct_message, resource or profile', type: 'string', example: 'post')]
    #[QueryParameter('limit', description: 'Number of cases (default 10, maximum 100)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: 'Number of cases to skip (default 0)', type: 'int', example: 0)]
    final public function index(Request $request, Community $community): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        Gate::forUser($user)->authorize('viewAny', [ModerationCase::class, $community]);

        /** @var array{status?: string|null, itemKind?: string|null} $filters */
        $filters = Validator::make($request->query(), [
            'status' => ['nullable', 'string', Rule::in(['open', 'closed'])],
            'itemKind' => ['nullable', 'string', Rule::enum(KnowiiReportItemKind::class)],
        ])->validate();

        $query = ModerationCase::query()->decidableBy($user, $community)
            ->with(['author', 'space', 'decidedBy', 'reports:id,moderation_case_id,reason'])
            ->withCount('reports');
        if (($filters['status'] ?? null) === 'closed') {
            $query->where('status', '!=', KnowiiModerationCaseStatus::Open->value)->orderByDesc('closed_at')->orderByDesc('id');
        } else {
            $query->where('status', KnowiiModerationCaseStatus::Open->value)->orderBy('created_at')->orderBy('id');
        }
        if (($filters['itemKind'] ?? null) !== null) {
            $query->where('item_kind', $filters['itemKind']);
        }

        $page = Pagination::fromRequest($request)->apply($query);

        return self::success('Moderation cases', $page['metadata'], $page['items']->toResourceCollection());
    }

    /**
     * The number of open cases of the community that you may decide on: the number of the community menu. 403 for a
     * person without the right "delete content" in the community.
     *
     * @throws AuthenticationException
     */
    final public function count(Request $request, Community $community): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        Gate::forUser($user)->authorize('viewAny', [ModerationCase::class, $community]);

        return self::success('Open moderation cases', null, [
            'count' => ModerationCase::query()->decidableBy($user, $community)->where('status', KnowiiModerationCaseStatus::Open->value)->count(),
        ]);
    }

    /**
     * One case that you may decide on: the line of the queue, the whole copy as it was reported (`content_copy`), the item
     * as it is now (`current`, null when it is gone, with `changed` since the copy and the address of its page), each
     * report with the person who reported, its reason and its text (`is_mine` for your own report), and the earlier
     * decisions on the same item. A case that you may not read, or of another community, answers 404, as a case that does
     * not exist.
     *
     * @throws AuthenticationException
     */
    final public function show(Request $request, Community $community, ModerationCase $moderationCase): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        if (! Gate::forUser($user)->allows('view', $moderationCase)) {
            throw (new ModelNotFoundException)->setModel(ModerationCase::class, [$moderationCase->cuid]);
        }

        $moderationCase->load(['author', 'space', 'decidedBy', 'reports.reporter'])->loadCount('reports');

        return self::success('Moderation case', null, $moderationCase->toResource()->withLargeFields());
    }
}
