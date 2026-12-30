<?php

namespace App\Http\Controllers\Inertia;

use App\Constants;
use App\Contracts\Search\SearchesCommunity;
use App\Enums\KnowiiNoAccessKind;
use App\Enums\KnowiiSearchTab;
use App\Enums\KnowiiSpaceType;
use App\Exceptions\BusinessException;
use App\Http\Resources\MemberWithRoleResource;
use App\Http\Resources\SearchResultResource;
use App\Models\Community;
use App\Models\Space;
use App\Models\User;
use App\Support\NoAccess;
use App\Support\Search\CommunitySearch;
use App\Support\Search\SearchBuilds;
use App\Support\Search\SearchLists;
use App\Support\SpaceTree;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Gate;
use Laravel\Jetstream\Jetstream;
use Symfony\Component\HttpFoundation\Response;

/**
 * The search page of a community (#123, ADR 0099; design, section 6). A refusal is a state of the page, so the question of the person stays
 * in its field; the answer keeps the status of the refusal.
 */
class SearchController extends Controller
{
    /**
     * WARNING: aligned with SEARCH_KIND_QUERY_PARAM and SEARCH_SHOWN_QUERY_PARAM (constants.ts)
     */
    public const string KIND_QUERY_PARAM = 'kind';

    public const string SHOWN_QUERY_PARAM = 'shown';

    /**
     * Why there is no answer. WARNING: aligned with SEARCH_REFUSALS (search.schema.ts)
     */
    private const string TOO_MANY = 'too-many';

    private const string NOT_READ = 'not-read';

    public function index(Request $request, string $communitySlug): Response
    {
        $community = Community::where('slug', $communitySlug)->firstOrFail();
        NoAccess::authorizeView($request, $community, $community, KnowiiNoAccessKind::Community);
        /** @var User $reader The route needs an account */
        $reader = $request->user();

        JsonResource::withoutWrapping();

        $status = HttpResponse::HTTP_OK;
        $headers = [];

        // WARNING: aligned with the props of Pages/Search/Index.tsx
        $response = Jetstream::inertia()->render($request, 'Search/Index', [
            'community' => static fn () => $community->toResource()->withLargeFields(),
            'spaceGroups' => static fn () => SpaceTree::forNavigation($community, $reader, $request),
            // One prop, so a reload for another one (the community after an event of its channel) makes no search and counts none
            'search' => static function () use ($request, $community, $reader, &$status, &$headers): array {
                // A value that is not a text (`?query[]=a`) counts as no value, and an unknown kind shows them all
                $question = $request->query('query');
                $question = is_string($question) ? trim(mb_scrub($question, 'UTF-8')) : '';
                $kind = $request->query(self::KIND_QUERY_PARAM);
                $open = is_string($kind) ? KnowiiSearchTab::tryFrom($kind) : null;
                $shown = self::shown($request);
                $answer = ['query' => $question, 'kind' => $open?->value, 'shown' => $shown, 'wasCut' => false, 'results' => null, 'refusal' => null, 'askIn' => null, 'isComplete' => SearchBuilds::isComplete(SearchBuilds::TEXTS)];
                if ($question === '') {
                    return $answer;
                }

                try {
                    // The budget of the routes of the API, only for an answer that searches
                    app(ThrottleRequests::class)->handle($request, static fn (): HttpResponse => new HttpResponse, 'searches');
                    $found = app(SearchesCommunity::class)->search($reader, $community, $question, $open, $shown);
                } catch (ThrottleRequestsException $e) {
                    $status = $e->getStatusCode();
                    $headers = $e->getHeaders();

                    return [...$answer, 'refusal' => ['reason' => self::TOO_MANY, 'message' => null]];
                } catch (BusinessException $e) {
                    $status = HttpResponse::HTTP_UNPROCESSABLE_ENTITY;

                    return [...$answer, 'refusal' => ['reason' => self::NOT_READ, 'message' => $e->getMessage()]];
                }

                return [...$answer, 'wasCut' => $found->isCut, 'results' => self::results($found), 'askIn' => $found->isEmpty() ? self::askIn($community, $reader) : null];
            },
        ])->toResponse($request)->setStatusCode($status);
        $response->headers->add($headers);

        return $response;
    }

    /**
     * How many results of the open kind the page shows: a step back in the history gives the same ones
     */
    private static function shown(Request $request): int
    {
        $shown = $request->query(self::SHOWN_QUERY_PARAM);

        return max(Constants::SEARCH_PAGE_SIZE, min(is_string($shown) ? (int) $shown : 0, SearchLists::MOST));
    }

    /**
     * @return array<string, array{items: JsonResource, total: int, isCapped: bool}>
     */
    private static function results(CommunitySearch $found): array
    {
        $results = [];
        foreach (KnowiiSearchTab::cases() as $tab) {
            $kind = $tab->kind();
            $results[$tab->value] = $kind === null
                ? ['items' => MemberWithRoleResource::collection($found->members), 'total' => $found->memberTotal, 'isCapped' => $found->isMemberCapped]
                : ['items' => SearchResultResource::collection($found->texts($kind)->results), 'total' => $found->texts($kind)->total, 'isCapped' => $found->texts($kind)->isCapped];
        }

        return $results;
    }

    /**
     * Where to ask the question when nothing answers it: the first discussion space of the navigation where the person can write
     *
     * @return array{name: string, slug: string}|null
     */
    private static function askIn(Community $community, User $reader): ?array
    {
        $gate = Gate::forUser($reader);
        foreach (SpaceTree::for($community, $reader) as $group) {
            $space = $group->spaces->first(static fn (Space $space): bool => $space->type === KnowiiSpaceType::Discussion && $gate->allows('contribute', $space));
            if ($space !== null) {
                return ['name' => $space->name, 'slug' => $space->slug];
            }
        }

        return null;
    }
}
