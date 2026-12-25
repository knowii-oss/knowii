<?php

namespace App\Http\Controllers\Inertia;

use App\Constants;
use App\Http\Resources\ModerationDecisionResource;
use App\Models\ModerationCase;
use App\Models\Report;
use App\Models\User;
use App\Support\Pagination;
use App\Support\ReportableItems;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;

/**
 * The page "Your reports" of the account (#1394, slice R3 of the reports design, 6.3): the reports that the person sent
 * with their results, and the decisions about their content or their membership. Both lists are of the account: a person who
 * left or was removed from a community still reads them. The page only reads: a withdraw goes through the API.
 */
class UserReportsPageController extends Controller
{
    /**
     * The query parameters of the page. WARNING: aligned with USER_REPORTS_VIEW_QUERY_PARAM,
     * USER_REPORTS_DECISION_QUERY_PARAM and USER_REPORTS_REPORT_QUERY_PARAM (constants.ts)
     */
    public const string VIEW_QUERY_PARAM = 'view';

    public const string DECISION_QUERY_PARAM = 'decision';

    public const string REPORT_QUERY_PARAM = 'report';

    /**
     * `?view=decisions`: the decisions; any other value: the reports. `?decision=<cuid>` (the link "See why" of a marker)
     * makes the first page long enough to hold that decision of the person, up to Constants::USER_REPORTS_MAX_FIRST_PAGE.
     * `?report=<cuid>` (the line and the email about a result, #1480) does the same for a report that the person sent.
     */
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $decisions = $request->query(self::VIEW_QUERY_PARAM) === 'decisions';

        JsonResource::withoutWrapping();

        if ($decisions) {
            $found = ModerationCase::query()->decisionsAbout($user)->orderByDesc('decided_at')->orderByDesc('id');
            $page = (new Pagination(self::firstPage($request, self::DECISION_QUERY_PARAM, $found), 0))->apply($found->with('community'));
        } else {
            $found = Report::query()->where('reporter_id', $user->id)->latest()->latest('id');
            $page = (new Pagination(self::firstPage($request, self::REPORT_QUERY_PARAM, $found), 0))->apply($found->with(['moderationCase', 'community']));
            ReportableItems::attachUrls($user, $page['items']);
        }

        // WARNING: aligned with the props of Pages/Reports/Index.tsx
        return Jetstream::inertia()->render($request, 'Reports/Index', [
            'view' => $decisions ? 'decisions' : 'sent',
            'reports' => $decisions ? [] : $page['items']->toResourceCollection(),
            'decisions' => $decisions ? $page['items']->toResourceCollection(ModerationDecisionResource::class) : [],
            // The offset of "Load more", null at the end of the list
            'nextOffset' => $page['metadata']['pagination']['nextOffset'],
        ]);
    }

    /**
     * The length of the first page: the usual one, or longer to hold the decision or the report of the link. A cuid that is
     * not in the list of the person changes nothing.
     *
     * @param  Builder<ModerationCase>|Builder<Report>  $list  the whole list of the person, in its order
     */
    private static function firstPage(Request $request, string $parameter, Builder $list): int
    {
        $cuid = $request->query($parameter);
        if (! is_string($cuid) || $cuid === '') {
            return Constants::USER_REPORTS_PAGE_SIZE;
        }
        $position = (clone $list)->limit(Constants::USER_REPORTS_MAX_FIRST_PAGE)->pluck('cuid')->search($cuid);

        return is_int($position) ? max(Constants::USER_REPORTS_PAGE_SIZE, $position + 1) : Constants::USER_REPORTS_PAGE_SIZE;
    }
}
