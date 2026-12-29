<?php

namespace App\Http\Controllers\API;

use App\Contracts\Comments\SettlesLessonQuestions;
use App\Http\Controllers\Controller;
use App\Http\Resources\LessonQuestionResource;
use App\Models\Community;
use App\Models\Space;
use App\Support\LessonQuestions;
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
 * The comments of the lessons and of the pages that wait for an answer (#1440, ADR 0097), for the people who manage the pages of
 * at least one course or pages space (403 for the other members, 404 for a person who is not a member). They get the threads of
 * these spaces only. A thread is here when a person outside of the team (the owner, the admins and the moderators) started it.
 */
class LessonQuestionApiController extends Controller
{
    use ApiResponses;

    /**
     * The comments of the lessons and of the pages that you manage, one line for each thread.
     *
     * `view=waiting` (the default): the threads that wait for an answer. The last comment is by the person who started the
     * thread, nobody said that it needs no answer since, and the comments of the page are on. The threads that nobody of the
     * team ever answered come first, then the ones whose author wrote again after an answer of the team; the longest waiting
     * first in both. `view=all`: every thread, the latest activity first.
     *
     * A line has the first comment, its page and its space, the number of replies, `last_words` (the last comment, when the
     * person who started the thread wrote it), `answered_by_team`, `settled` ("No answer needed"), `waiting`, and `can_reply` (the
     * comments of the page are on). Reply with `POST` on the comments of the page. Offset pagination (ADR 0011).
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('view', description: 'waiting (default) or all', type: 'string', example: 'waiting')]
    #[QueryParameter('space', description: 'Only the threads of one course or pages space, by its cuid. 404 for one that you do not manage', type: 'string')]
    #[QueryParameter('limit', description: 'Number of threads (default 10, maximum 100)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: 'Number of threads to skip (default 0)', type: 'int', example: 0)]
    final public function index(Request $request, Community $community): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        Gate::forUser($user)->authorize('viewLessonQuestions', $community);

        /** @var array{view?: string|null, space?: string|null} $filters */
        $filters = Validator::make($request->query(), [
            'view' => ['nullable', 'string', Rule::in([LessonQuestions::WAITING, LessonQuestions::ALL])],
            'space' => ['nullable', 'string'],
        ])->validate();

        $spaces = LessonQuestions::spaces($user, $community);
        if (filled($filters['space'] ?? null)) {
            $spaces = $spaces->where('cuid', $filters['space']);
            if ($spaces->isEmpty()) {
                throw (new ModelNotFoundException)->setModel(Space::class, [$filters['space']]);
            }
        }
        $page = LessonQuestions::page($community, $spaces, $filters['view'] ?? LessonQuestions::WAITING, Pagination::fromRequest($request));

        return self::success('Lesson comments', $page['metadata'], LessonQuestionResource::collection($page['items']));
    }

    /**
     * Say that a thread needs no answer.
     *
     * It leaves the threads that wait, until the person who started it writes again. The comment does not change, and nobody is
     * told. `comment` is the first comment of a thread of the list, 404 else. Give `last_comment`, the last comment of the thread that
     * you read, so that a newer one still waits; without it, the last one counts.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('last_comment', description: 'The cuid of the last comment of the thread that you read. 400 when the thread does not hold it', required: false, type: 'string', example: 'tz4a98xxat96iws9zmbrgj3a')]
    final public function settle(Request $request, Community $community, string $comment): JsonResponse
    {
        $question = app(SettlesLessonQuestions::class)->set($request->user() ?? throw new AuthenticationException, $community, $comment, true, $request->only(['last_comment']));

        return self::success('No answer needed', null, LessonQuestionResource::make($question));
    }

    /**
     * Take "no answer needed" back.
     *
     * The thread waits again when its last comment is by the person who started it. 404 as for the other route.
     *
     * @throws AuthenticationException
     */
    final public function unsettle(Request $request, Community $community, string $comment): JsonResponse
    {
        $question = app(SettlesLessonQuestions::class)->set($request->user() ?? throw new AuthenticationException, $community, $comment, false);

        return self::success('The comment waits for an answer again', null, LessonQuestionResource::make($question));
    }
}
