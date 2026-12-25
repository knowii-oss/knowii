<?php

namespace App\Http\Controllers\API;

use App\Contracts\Reports\DecidesModerationCases;
use App\Enums\KnowiiReportItemKind;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Models\ModerationCase;
use App\Support\ModerationCases;
use App\Support\Pagination;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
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
 * does not exist (404), and no list or count holds it. The decision (slice R2b) is delegated to DecideModerationCase.
 */
class ModerationCaseApiController extends Controller
{
    use ApiResponses;

    /**
     * The cases of the community that you may decide on. `status=open` (the default): the open cases, oldest first.
     * `status=closed`: the decided cases and the cases that closed without a decision (`gone`, `not_decided`), the latest
     * close first. A line holds the item, its author, the excerpt of the copy as it was reported, the number of reports and
     * their reasons, and the decision with who decided, its rule (`ground`) and its note to the author (`note`); never who
     * reported. The excerpt of a direct message needs `messages:read` too with a token: without it, it is null. 403 for a
     * person without the right "delete content" in the community. Offset pagination (ADR 0011).
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('status', description: 'open (default) or closed', type: 'string', example: 'open')]
    #[QueryParameter('itemKind', description: 'Only one kind of item: post, comment, chat_message, direct_message, resource, event or profile', type: 'string', example: 'post')]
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

        $query = ModerationCases::queue($user, $community, $filters['status'] ?? null, $filters['itemKind'] ?? null);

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
            'count' => ModerationCases::openCount($user, $community),
        ]);
    }

    /**
     * One case that you may decide on: the line of the queue, the whole copy as it was reported (`content_copy`), the item
     * as it is now (`current`, null when it is gone, with `changed` since the copy and the address of its page, null for a
     * direct message), for a direct message the window `context` while the case is open (up to 5 earlier messages of its
     * author and of the people who reported it, oldest first; a line of `kind` `other` for messages of other participants,
     * without text, name or date; empty for a closed case; null for the other kinds), each report with the person who
     * reported, its reason and its text (`is_mine` for your own report), and the earlier decisions on the same item. The
     * text of a direct message (the excerpt, `content_copy`, `current.copy` and `context`) needs `messages:read` too with a
     * token: without it, these fields are null. A case that you may not read, or of another community, answers 404, as a
     * case that does not exist.
     *
     * @throws AuthenticationException
     */
    final public function show(Request $request, Community $community, ModerationCase $moderationCase): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        if (! Gate::forUser($user)->allows('view', $moderationCase)) {
            throw (new ModelNotFoundException)->setModel(ModerationCase::class, [$moderationCase->cuid]);
        }

        $moderationCase->load(['author', 'space', 'decider', 'reports.reporter'])->loadCount('reports');

        return self::success('Moderation case', null, $moderationCase->toResource()->withLargeFields());
    }

    /**
     * Decide on an open case that you may decide on: keep the item (`content_action` `kept`) or remove it (`removed`, with
     * `delete_replies` for the comments of a post or the replies of a comment), and remove its author from the community or
     * not (`remove_member`). A profile is kept; the action on it is `remove_member`. A removal needs `ground`, the rule that
     * it applies; `note`, the words to the author, is required with `policy_illegal` and `community_rules`. A "keep" without
     * a removal of the member carries no rule and no note. The removal goes through the delete of a moderator (a post or a
     * comment that other people answered stays as a marker) and the removal of a member (they cannot join again by
     * themselves). 200 with the decided case. 404 for a case that you may not read, as for a case that does not exist; 400
     * for the fields; 403 for `remove_member` without the right "manage members", above your rank, or with a token without
     * `communities:write`; 409 when the case is no longer open (the message says who decided and the result); 422 when the
     * item went or became a marker, or when the author is no longer a member and `remove_member` is asked.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('content_action', description: 'kept or removed', required: true, type: 'string', example: 'removed')]
    #[BodyParameter('delete_replies', description: 'With removed, on a post or a comment: also delete its comments or its replies', required: false, type: 'boolean', example: false)]
    #[BodyParameter('remove_member', description: 'Also remove the author from the community. Needs "manage members" and, with a token, communities:write', required: false, type: 'boolean', example: false)]
    #[BodyParameter('ground', description: 'The rule that a removal applies: policy_illegal, policy_harassment, policy_minors, policy_personal_data, policy_impersonation, policy_spam, policy_malware, policy_rights or community_rules. Required with a removal, refused without one', required: false, type: 'string', example: 'policy_spam')]
    #[BodyParameter('note', description: 'The note to the author: plain text, up to 1000 characters, line breaks kept. Required with policy_illegal and community_rules, refused without a removal', required: false, type: 'string', example: 'Rule 3 of the community: no selling.')]
    final public function decide(Request $request, Community $community, ModerationCase $moderationCase): JsonResponse
    {
        $decided = app(DecidesModerationCases::class)->decide(
            $request->user() ?? throw new AuthenticationException,
            $community,
            $moderationCase,
            $request->only(['content_action', 'delete_replies', 'remove_member', 'ground', 'note']),
        );

        return self::success('Decision saved', null, $decided->toResource()->withLargeFields());
    }
}
