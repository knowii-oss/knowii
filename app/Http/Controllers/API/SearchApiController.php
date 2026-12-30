<?php

namespace App\Http\Controllers\API;

use App\Constants;
use App\Contracts\Search\SearchesTexts;
use App\Enums\KnowiiSearchKind;
use App\Http\Controllers\Controller;
use App\Http\Resources\SearchResultResource;
use App\Models\Community;
use App\Support\Pagination;
use App\Support\Search\SearchBuilds;
use App\Support\Search\SearchLists;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The search of a community (#123, ADR 0099), one route for each kind of text: a token searches a kind with the abilities that read it. The
 * members have their own list, with the same search of names.
 */
class SearchApiController extends Controller
{
    use ApiResponses;

    private const string QUERY = 'One or more words. Each word is the start of a word of the text or of its title, in any order; capitals and accents do not count. Words between quotes are side by side, and exactly these. The first 100 characters and 10 words count';

    // WARNING: aligned with SearchLists::MOST
    private const string OFFSET = 'Results to skip, 500 at most: an answer has at most 500 results in all its pages';

    private const string NOT_A_MEMBER = 'A person who is not a member of the community, also when it has public spaces, or a token without an ability of this route';

    private const string REFUSED = 'The question has no word, or the search took more than 2 seconds: `message` says which one';

    private const string REFUSED_SHAPE = 'array{message: string, errors: array<string, list<string>>}';

    private const string MESSAGE_SHAPE = 'array{message: string}';

    private const string TOO_MANY = 'More than 30 searches in a minute, all kinds together. `Retry-After` has the seconds to wait';

    /**
     * Search the posts of a community.
     *
     * Only the posts that you can open now. A result has `cuid`, `type` (`post`), `slug`, `title`, `title_parts` and `extract` (plain text in
     * parts, `{text, match}`; `match` marks the words that answer the question), `author`, `created_at` and `space`. The text in full comes
     * from the route of the post.
     *
     * The order: every word in the title, then the exact words, then the newest. `metadata.pagination.totalCount` counts what you can open, 500
     * at most; `metadata.isCapped` says that there are more. `metadata.isComplete` is false while the instance still reads its older texts
     * for the search (after an update): some results can be missing then.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('query', description: self::QUERY, required: true, type: 'string', example: 'weekly review')]
    #[QueryParameter('limit', description: 'Results per answer (1 to 50, default 20)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: self::OFFSET, type: 'int', example: 0)]
    #[OpenApiResponse(403, self::NOT_A_MEMBER, type: self::MESSAGE_SHAPE)]
    #[OpenApiResponse(422, self::REFUSED, type: self::REFUSED_SHAPE)]
    #[OpenApiResponse(429, self::TOO_MANY, type: self::MESSAGE_SHAPE)]
    final public function posts(Request $request, Community $community): JsonResponse
    {
        return self::answer($request, $community, KnowiiSearchKind::Post);
    }

    /**
     * Search the lessons and the pages of a community.
     *
     * Only the ones that you can open now, with the free previews. The fields are the ones of a post, with `type` `lesson` or `page`. For a free
     * preview of a space that you cannot open, `space` has the fields of the free previews: `cuid`, `emoji` and `space_group_cuid` only when
     * the space shows with a lock.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('query', description: self::QUERY, required: true, type: 'string', example: 'weekly review')]
    #[QueryParameter('limit', description: 'Results per answer (1 to 50, default 20)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: self::OFFSET, type: 'int', example: 0)]
    #[OpenApiResponse(403, self::NOT_A_MEMBER, type: self::MESSAGE_SHAPE)]
    #[OpenApiResponse(422, self::REFUSED, type: self::REFUSED_SHAPE)]
    #[OpenApiResponse(429, self::TOO_MANY, type: self::MESSAGE_SHAPE)]
    final public function pages(Request $request, Community $community): JsonResponse
    {
        return self::answer($request, $community, KnowiiSearchKind::Page);
    }

    /**
     * Search the comments of a community: on posts, lessons, pages, events and resources.
     *
     * Only the comments that you can open now. A token needs `posts:read`, `pages:read`, `events:read` and `resources:read`, all four. `slug`,
     * `title` and `title_parts` are null; `item` is what the comment is about: `type` (`post`, `lesson`, `page`, `event` or `resource`), `cuid`,
     * `slug`, `title` and `is_deleted` (a deleted post keeps the answers of other people, and has no title).
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('query', description: self::QUERY, required: true, type: 'string', example: 'weekly review')]
    #[QueryParameter('limit', description: 'Results per answer (1 to 50, default 20)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: self::OFFSET, type: 'int', example: 0)]
    #[OpenApiResponse(403, self::NOT_A_MEMBER, type: self::MESSAGE_SHAPE)]
    #[OpenApiResponse(422, self::REFUSED, type: self::REFUSED_SHAPE)]
    #[OpenApiResponse(429, self::TOO_MANY, type: self::MESSAGE_SHAPE)]
    final public function comments(Request $request, Community $community): JsonResponse
    {
        return self::answer($request, $community, KnowiiSearchKind::Comment);
    }

    /**
     * @throws AuthenticationException
     */
    private static function answer(Request $request, Community $community, KnowiiSearchKind $kind): JsonResponse
    {
        $reader = $request->user() ?? throw new AuthenticationException;
        // A value that is not a text (`?query[]=a`) counts as no value
        $question = $request->query('query');
        $pagination = Pagination::fromRequest($request, Constants::SEARCH_PAGE_SIZE, Constants::SEARCH_MAX_PAGE_SIZE, SearchLists::MOST);
        $page = app(SearchesTexts::class)->search($reader, $community, is_string($question) ? $question : '', [$kind], $pagination->limit, $pagination->offset)[$kind->value];

        return self::success('Results', ['pagination' => $pagination->metadata($page->total), 'isCapped' => $page->isCapped, 'isComplete' => SearchBuilds::isComplete(SearchBuilds::TEXTS)], SearchResultResource::collection($page->results));
    }
}
