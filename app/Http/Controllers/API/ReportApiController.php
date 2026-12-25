<?php

namespace App\Http\Controllers\API;

use App\Actions\Reports\ReportContent;
use App\Contracts\Reports\ReportsContent;
use App\Contracts\Reports\WithdrawsReports;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Models\Report;
use App\Support\Pagination;
use App\Support\ReportableItems;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Reports of content (#1394, ADR 0081): a member reports an item of a community, withdraws their report while its case
 * is open, and lists the reports that they sent with the result for each item. A report is for its reporter only: no route
 * here gives another reporter, the number of reports, the rule, the note or who decided. The team reads the cases through
 * the queue (slice R2a). The writes are delegated to the actions (ADR 0006).
 */
class ReportApiController extends Controller
{
    use ApiResponses;

    /**
     * Report an item of the community: a post, a comment (of a post, a resource or an event), a chat message of a space, a
     * direct message, a resource, or the profile of a member (`item_cuid` is then the cuid of the user). A direct message is
     * reported by a participant of its conversation who is still a member; with a token, also with `messages:read`, else 404. Only the people of the team of the
     * community who may decide on that content see the report, with your name; its author is not told who reported, and
     * nothing marks the item for its readers. The answer is 201 with the new report, or 200 with the report that you sent
     * on the same open case before: it changes nothing. 404 for an item that does not exist in the community or that you
     * cannot read; 403 when you read it and are not a member; 422 for your own item, a deleted item, the content of the
     * owner of the community (the message gives the address of the operator), or an item that the team kept after your
     * report and that did not change since; 429 after 10 new reports in 24 hours in the community (a withdrawn report
     * counts). A report with the reason `illegal` also goes to the operator, without your name.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('item_kind', description: 'post, comment, chat_message, direct_message (a participant of the conversation who is still a member; with a token, also messages:read, else 404), resource, event (its author is its host) or profile', required: true, type: 'string', example: 'post')]
    #[BodyParameter('item_cuid', description: 'The cuid of the item; for a profile, the cuid of the member', required: true, type: 'string', example: 'tz4a98xxat96iws9zmbrgj3a')]
    #[BodyParameter('reason', description: 'spam, harassment ("Harassment or hate"), rules ("Against the rules of this community"), illegal ("Against the law") or other ("Something else")', required: true, type: 'string', example: 'spam')]
    #[BodyParameter('text', description: 'What the team should know: plain text, up to 1000 characters, line breaks kept. Required with illegal and other', required: false, type: 'string', example: 'The same link in every space.')]
    #[BodyParameter('good_faith', description: '"I believe that this report is correct and complete": must be true with illegal', required: false, type: 'boolean', example: false)]
    final public function store(Request $request, Community $community): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        try {
            $report = app(ReportsContent::class)->report(
                $user,
                $community,
                $request->only(['item_kind', 'item_cuid', 'reason', 'text', 'good_faith']),
            );
        } catch (ThrottleRequestsException) {
            // The daily limit of the action, in its own words: the dialog shows them (6.2 point 10 of the reports design)
            return self::httpIssue(Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => (string) ReportContent::dailyRetryAfter($user, $community)], ReportContent::dailyLimitMessage());
        }

        ReportableItems::attachUrls($user, [$report]);

        if ($report->wasRecentlyCreated) {
            return self::created($report->toResource(), 'Thanks. The team of '.$community->name.' will look at it. You can follow it in Your reports.');
        }

        return self::success('You reported this already.', null, $report->toResource());
    }

    /**
     * The answer of the limit of reports in one minute (the rate limiter `reports`)
     *
     * @param  array<string, int|string>  $headers
     */
    final public static function tooManyInAMinute(Request $request, array $headers): JsonResponse
    {
        return self::httpIssue(Response::HTTP_TOO_MANY_REQUESTS, array_map(strval(...), $headers), 'You sent several reports in a short time. Wait a minute, then send again.');
    }

    /**
     * Withdraw your report while its case is open (204). When it was the last report of the case, the case and its copy of
     * the item go too. A report of another person answers 404; a report whose case is closed answers 422. The report still
     * counts in your daily limit.
     *
     * @throws AuthenticationException
     */
    final public function destroy(Request $request, Community $community, Report $report): Response
    {
        app(WithdrawsReports::class)->withdraw($request->user() ?? throw new AuthenticationException, $community, $report);

        return self::deleted();
    }

    /**
     * The reports that you sent, in every community, newest first: the community, the kind and the cuid of the item, the
     * reason, your text, and `result`: open, removed, kept, gone (the item went before a decision), not_decided,
     * removed_from_community (a profile), or kept_member_removed (the team kept the item and removed its author from the
     * community). `result_label` holds the words of the result, and `result_text` says who decided, or why nobody did, and how to
     * contest (null while the report is open). `item_url` is the address of the item while you can read it
     * (a direct message: its conversation; with a token, also `messages:read`), else null: the item is gone, or you no longer
     * have access. Never another reporter, the rule, the note or who decided. Offset pagination (ADR 0011).
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('limit', description: 'Number of reports (default 10, maximum 100)', type: 'int', example: 10)]
    #[QueryParameter('offset', description: 'Number of reports to skip (default 0)', type: 'int', example: 0)]
    final public function index(Request $request): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;

        $page = Pagination::fromRequest($request)->apply(
            Report::query()->where('reporter_id', $user->id)->with(['moderationCase', 'community'])->latest()->latest('id')
        );

        ReportableItems::attachUrls($user, $page['items']);

        return self::success('Your reports', $page['metadata'], $page['items']->toResourceCollection());
    }
}
