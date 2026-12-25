<?php

namespace App\Http\Controllers\Mail;

use App\Contracts\Notifications\StopsEmailGroups;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Http\Controllers\Controller;
use App\Models\NotificationEmailChoice;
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
 * - GET `mail.stop.show`: the page. It changes nothing (mail scanners open every link). The state comes from the rows of the
 *   account: done when every group of the link is off, with "Undo" while the undo can act; else the confirm state with one
 *   button, or after the undo the undone state with the groups that are on.
 * - POST `mail.stop.store`: the stop. The one-click POST of a mail program (`List-Unsubscribe=One-Click`, no session, no
 *   CSRF token) answers 200 with an empty body. The POST of the button of the page (`source=page`) answers a 303 to the
 *   page.
 * - POST `mail.stop.undo`: the undo of a stop of a link (StopsEmailGroups::undo), then a 303 to the page.
 *
 * A signature that is not valid answers 403: the page in its "not valid" state for the GET, an empty body for a POST
 * (bootstrap/app.php). A valid link of an account that does not exist gives the answers of a live account and writes
 * nothing: nobody learns who has an account. The page names no person, no address and no community.
 */
class MailStopController extends Controller
{
    public const string PAGE = 'Mail/Stop';

    final public function show(Request $request): Response
    {
        $groups = self::groups($request);
        $cuid = self::userCuid($request);
        if ($groups === [] || $cuid === null) {
            return self::invalid($request);
        }

        $result = $request->query('result');
        $user = User::query()->where('cuid', $cuid)->first();
        if ($user === null) {
            // As a live account that just used the page
            $state = match ($result) {
                MailStopLink::RESULT_STOPPED => 'done',
                MailStopLink::RESULT_UNDONE => 'undone',
                default => 'confirm',
            };

            return self::page($request, $state, $cuid, $groups, $groups, $state === 'done');
        }

        $off = NotificationEmailChoice::query()
            ->where('user_id', $user->id)
            ->whereIn('group', $groups)
            ->where('state', NotificationEmailChoice::STATE_OFF)
            ->get();
        $on = array_values(array_filter($groups, static fn (KnowiiNotificationEmailGroup $group): bool => ! $off->contains('group', $group)));
        if ($on === []) {
            return self::page($request, 'done', $cuid, $groups, $groups, $off->contains(static fn (NotificationEmailChoice $choice): bool => $choice->canUndo()));
        }

        return $result === MailStopLink::RESULT_UNDONE
            ? self::page($request, 'undone', $cuid, $groups, $on, false)
            : self::page($request, 'confirm', $cuid, $groups, $groups, false);
    }

    final public function store(Request $request, StopsEmailGroups $stops): Response
    {
        $groups = self::groups($request);
        $cuid = self::userCuid($request);
        if ($groups === [] || $cuid === null) {
            return self::invalid($request);
        }

        $user = User::query()->where('cuid', $cuid)->first();
        if ($user !== null) {
            $stops->stop($user, $groups);
        }

        return $request->input('source') === 'page'
            ? redirect()->to(MailStopLink::done($cuid, ...$groups), Response::HTTP_SEE_OTHER)
            : response('', Response::HTTP_OK);
    }

    final public function undo(Request $request, StopsEmailGroups $stops): Response
    {
        $groups = self::groups($request);
        $cuid = self::userCuid($request);
        if ($groups === [] || $cuid === null) {
            return self::invalid($request);
        }

        $user = User::query()->where('cuid', $cuid)->first();
        if ($user !== null) {
            $stops->undo($user, $groups);
        }

        return redirect()->to(MailStopLink::undone($cuid, ...$groups), Response::HTTP_SEE_OTHER);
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
            'doneUrl' => null,
            'undoUrl' => null,
            'undoneUrl' => null,
        ])->toResponse($request)->setStatusCode(Response::HTTP_FORBIDDEN);
    }

    /**
     * @param  list<KnowiiNotificationEmailGroup>  $groups  the groups of the link
     * @param  list<KnowiiNotificationEmailGroup>  $named  the groups that the page names
     */
    private static function page(Request $request, string $state, string $cuid, array $groups, array $named, bool $canUndo): Response
    {
        return Inertia::render(self::PAGE, [
            'state' => $state,
            'groups' => array_map(static fn (KnowiiNotificationEmailGroup $group): string => $group->value, $named),
            'stopUrl' => $state === 'confirm' ? MailStopLink::address($cuid, ...$groups) : null,
            'doneUrl' => $state === 'confirm' ? MailStopLink::done($cuid, ...$groups) : null,
            'undoUrl' => $canUndo ? MailStopLink::undo($cuid, ...$groups) : null,
            'undoneUrl' => $canUndo ? MailStopLink::undone($cuid, ...$groups) : null,
        ])->toResponse($request);
    }

    /**
     * The groups that the link names, in the order of the enum. Empty when one of them is not a group
     *
     * @return list<KnowiiNotificationEmailGroup>
     */
    private static function groups(Request $request): array
    {
        $value = $request->query('group');
        $groups = [];
        foreach (is_string($value) ? explode(MailStopLink::SEPARATOR, $value) : [] as $name) {
            $group = KnowiiNotificationEmailGroup::tryFrom($name);
            if ($group === null) {
                return [];
            }
            $groups[] = $group;
        }

        return KnowiiNotificationEmailGroup::inOrder($groups);
    }

    private static function userCuid(Request $request): ?string
    {
        $value = $request->query('user');

        return is_string($value) && $value !== '' ? $value : null;
    }
}
