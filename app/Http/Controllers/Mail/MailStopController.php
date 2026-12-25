<?php

namespace App\Http\Controllers\Mail;

use App\Contracts\Notifications\StopsEmailGroups;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\MailStopLink;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The stop link of a notification email (#1478, ADR 0054; #1393, ADR 0084; design 6.13 point 5, RFC 8058). The link names the
 * groups of its email. Three routes without a sign-in, each limited per IP address and per link before the check of the
 * signature, which is the only proof:
 *
 * - GET `mail.stop.show`: the page. It changes nothing (mail scanners open every link). Its state comes from the address
 *   alone: the link of an email always shows the confirm state with one button. The address of a result, which only the
 *   answer to an action gives, shows the done state with "Undo", or the undone state, for 24 hours after the action, then
 *   the confirm state.
 * - POST `mail.stop.store`: the stop. The one-click POST of a mail program (`List-Unsubscribe=One-Click`, no session, no
 *   CSRF token) answers 200 with an empty body. The POST of the button of the page (`source=page`) answers with the address
 *   of the done state (`next`).
 * - POST `mail.stop.undo`: the undo of a stop of a link (StopsEmailGroups::undo), for 24 hours, then 410 with an empty body.
 *   It answers with the address of the undone state (`next`).
 *
 * A signature that is not valid answers 403: the page in its "not valid" state for the GET, an empty body for a POST
 * (bootstrap/app.php). Every valid link has the same answers, whatever the account chose and also when the account does not
 * exist: nobody learns who has an account or what it chose. The page names no person, no address and no community.
 *
 * One thing depends on the session: the done state says whether the reader is signed in to the account of the link, with a
 * verified address (`ownAccount`), and then gives the community of the link. The page offers the pause and the stop of the
 * community to this reader, through the API. Every other reader gets the same page as a visitor.
 */
class MailStopController extends Controller
{
    public const string PAGE = 'Mail/Stop';

    final public function show(Request $request): Response
    {
        $link = MailStopLink::fromRequest($request);
        if ($link === null) {
            return self::invalid($request);
        }

        $at = MailStopLink::momentOf($request);
        $state = $at === null || ! MailStopLink::isFresh($at) ? 'confirm' : match ($request->query('result')) {
            MailStopLink::RESULT_STOPPED => 'done',
            MailStopLink::RESULT_UNDONE => 'undone',
            default => 'confirm',
        };
        $ownAccount = $state === 'done' && self::isOwnAccount($request, $link);

        return Inertia::render(self::PAGE, [
            'state' => $state,
            'groups' => array_map(static fn (KnowiiNotificationEmailGroup $group): string => $group->value, $link->groups),
            'stopUrl' => $state === 'confirm' ? $link->address() : null,
            'undoUrl' => $state === 'done' ? $link->undo($at) : null,
            'ownAccount' => $ownAccount,
            'communityCuid' => $ownAccount ? $link->communityCuid : null,
        ])->toResponse($request);
    }

    final public function store(Request $request, StopsEmailGroups $stops): Response
    {
        $link = MailStopLink::fromRequest($request);
        if ($link === null) {
            return self::invalid($request);
        }

        $user = User::query()->where('cuid', $link->userCuid)->first();
        if ($user !== null) {
            $stops->stop($user, $link->groups);
        }

        return $request->input('source') === 'page'
            ? response()->json(['next' => $link->result(MailStopLink::RESULT_STOPPED, now())])
            : response('', Response::HTTP_OK);
    }

    final public function undo(Request $request, StopsEmailGroups $stops): Response
    {
        $link = MailStopLink::fromRequest($request);
        $at = MailStopLink::momentOf($request);
        if ($link === null || $at === null) {
            return self::invalid($request);
        }
        if (! MailStopLink::isFresh($at)) {
            return response('', Response::HTTP_GONE);
        }

        $user = User::query()->where('cuid', $link->userCuid)->first();
        if ($user !== null) {
            $stops->undo($user, $link->groups);
        }

        return response()->json(['next' => $link->result(MailStopLink::RESULT_UNDONE, now())]);
    }

    /**
     * The answer to a link that is not valid: the page in its "not valid" state for a GET, an empty body for a POST
     */
    public static function invalid(Request $request): Response
    {
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return response('', Response::HTTP_FORBIDDEN);
        }

        return Inertia::render(self::PAGE, [
            'state' => 'invalid',
            'groups' => [],
            'stopUrl' => null,
            'undoUrl' => null,
            'ownAccount' => false,
            'communityCuid' => null,
        ])->toResponse($request)->setStatusCode(Response::HTTP_FORBIDDEN);
    }

    /**
     * The reader is signed in to the account of the link, and can use the API (which asks for a verified address)
     */
    private static function isOwnAccount(Request $request, MailStopLink $link): bool
    {
        $reader = $request->user();

        return $reader instanceof User && $reader->cuid === $link->userCuid && $reader->hasVerifiedEmail();
    }
}
