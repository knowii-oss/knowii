<?php

namespace App\Http\Controllers\API;

use App\Constants;
use App\Contracts\Notifications\ListsNotifications;
use App\Contracts\Notifications\MarksNotificationsRead;
use App\Contracts\Notifications\MarksNotificationsSeen;
use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Support\Conversations;
use App\Support\Pagination;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The notifications of the current member, in every community (#1474, ADR 0042, design 5.1, 5.2, 6.1). Own rows only:
 * the row of another member gives a 404. No endpoint deletes a row. Every read checks the access first: a row that the
 * member cannot view any more is deleted, not listed and not counted. Offset pagination (ADR 0011).
 */
class NotificationApiController extends Controller
{
    use ApiResponses;

    /**
     * The "Needs you" notifications of the member, the newest news first (a bundled row moves up when a new comment
     * arrives). Each one holds the community, the space, the last author, up to 3 authors with `others_count`, a plain
     * text excerpt (300 characters at most) and the title built from the live content, and the target to open.
     * Without `older`, the rows of the last 14 days; with `older=true`, the older ones. Without `state`, the open
     * notifications (not read: the "Needs you" list); `state=read` gives the ones that the member opened or marked
     * done, `state=all` gives both. `level=2` gives "Following" instead (a new comment in a thread that the member
     * follows, a new post in a space at Everything, a new lesson of a course that they started, a new event, the replay
     * of an event that they answered Yes): the last 14 days only, never counted by the bell. The members who answered an
     * event get `event_changed`, `event_reminder_24h`, `event_reminder_1h` and `event_replay` in "Needs you", and
     * `event_replay_yes` in "Following" (#1482). A person whose content or membership the team of a community removed gets
     * `moderation_decision`, and a person who sent a report gets `report_result` when its case is closed (#1480): level 0, in
     * "Needs you", also for a person who left the community. `message` is their whole text (null for the other kinds), and
     * `target` holds `decision_cuid` or `report_cuid`, the item of "Your reports". With a token, these two kinds need the
     * ability `reports:read` too: without it, no list and no count holds them. A person who may decide on a report of another
     * person gets `report_new` in "Needs you" (#1480): `message` is its whole text, `target.moderation_case_cuid` is the case,
     * and a token needs the ability `moderation:read` too. It goes when the case is closed, or when the person may not decide on
     * it any more. The owner and the admins of a community get `storage` when its storage is nearly full or full (#1909): level 0,
     * `message` is its whole text, `target.storage_alert_cuid` is set, and a token needs the ability `communities:read` too. It
     * comes again only after the use was under 70 %. They get `member_places` when a community with a number of members on its plan is
     * nearly full (80 %) or full (#1910): level 1, `message` is its whole text, `target.member_alert_cuid` is there on this kind only,
     * and a token needs `communities:read` too. Each of the two comes one time for one number. The owner of a community
     * gets `ownership_unanswered` when their question about a new owner ended without an answer, and a new owner gets
     * `ownership_received` after their yes (#1910): level 1, `message` is its whole
     * text, `target.ownership_offer_cuid` is there on these two kinds only, and a token needs `communities:read` too. The host of an event and the person who
     * recorded its session get `event_recording` when the film is ready or when there is none (#1940): level 1, `message` is its whole
     * text, and it goes when somebody publishes, removes or tries it again. It comes at once and again two days before the end for a film
     * that a person went out of and that is deleted at `goes_at` (#1941), null for the other kinds. Each person who can
     * publish the replay gets one more when a person went out of a film that the team could download, and somebody else did it. That person gets `replay_gone` when the
     * film is deleted, and a person whom the team took out gets `replay_out` at once: level 0, `message` is its whole text, also after they left the community. `in_the_replay`
     * says whether you are in the replay that an `event_replay` or an `event_replay_yes` is about, null when the server does not know it. A member whose access to a group ends gets `access_ends_soon` some
     * days before, and `access_ended` when the end came (#1452): `access` holds the group and `ends_at`, null for the other
     * kinds. A person with a kept place in an open cohort gets `cohort_place`, its people get `cohort_host` for a host who came after them, and a person
     * who was taken out gets `cohort_taken_out` (#2064): level 1, `message` is the whole text, `target.program_slug` is there on these kinds only,
     * with `target.cohort_slug` for the page of the cohort, and a token needs `programs:read` too. `actor` can be null on a `cohort_place`. Each notification holds `reason`, a code that the client turns into the sentence "Why did I get this?"
     * (`wrote_post`, `wrote_comment`, `mentioned`, `follows_thread`, `space_everything`, `started_course`, `hosts_event`,
     * `answered_event`, `said_yes`, `asked_replay`, `decision_about_you`, `sent_report`, `moderates_community`,
     * `manages_community`, `has_access`, `runs_event`, `went_out`), the `follow_reason` of a thread that the member follows (`wrote`, `replied`,
     * `manual`), `items_count`, the live posts, comments, replies or lessons that a bundled notification holds,
     * `event_starts_at` and `event_ends_at` (the times of the event of a line about an event), `event_change` (`moved`,
     * `details`, `cancelled`, `restored` for `event_changed`, else null) and `can_join` (true for the 1-hour reminder of an
     * event with a meeting address or a live room, until the event ends).
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('limit', description: 'Notifications per page (default 20, maximum 100)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: 'Notifications to skip (default 0)', type: 'int', example: 0)]
    #[QueryParameter('community', description: 'Keep the notifications of this community (cuid)', type: 'string')]
    #[QueryParameter('older', description: 'true: the notifications that are older than 14 days', type: 'bool', example: false)]
    #[QueryParameter('state', description: 'open (default): not read. read: opened or marked done. all: both', type: 'string', example: 'open')]
    #[QueryParameter('level', description: '1 (default): "Needs you". 2: "Following", the last 14 days only', type: 'int', example: 1)]
    final public function index(Request $request): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        $community = $request->query('community');

        $page = app(ListsNotifications::class)->list(
            $user,
            Pagination::fromRequest($request, Constants::NOTIFICATIONS_PER_PAGE),
            is_string($community) && $community !== '' ? $community : null,
            $request->boolean('older'),
            self::readFilter($request),
            self::levelFilter($request),
        );

        return self::success('Notifications', $page['metadata'], $page['items']->toResourceCollection());
    }

    /**
     * The `state` of the list: false for the open rows, true for the read ones, null for both
     */
    private static function readFilter(Request $request): ?bool
    {
        $state = $request->query('state', 'open');

        return match ($state) {
            'open' => false,
            'read' => true,
            'all' => null,
            default => throw ValidationException::withMessages(['state' => 'The state is open, read or all']),
        };
    }

    /**
     * The `level` of the list: 1 for "Needs you" (the default), 2 for "Following"
     */
    private static function levelFilter(Request $request): int
    {
        $level = $request->query('level', '1');

        return match (is_string($level) ? $level : '') {
            '1' => 1,
            '2' => 2,
            default => throw ValidationException::withMessages(['level' => 'The level is 1 (Needs you) or 2 (Following)']),
        };
    }

    /**
     * The number that the bell shows: the "Needs you" notifications that the member did not see, 14 days old at most,
     * after the access check (with a token, the ones about a decision on a report count with `reports:read` only, and the
     * ones about a new report with `moderation:read` only, the ones about the storage or the members of a community with `communities:read` only). The client shows 1 to 9, then "9+", and nothing at zero.
     * `messages` is the number of conversations with new messages for the member (the same cursor as the unread counts of the
     * direct messages), for the title of the browser tab (#1476).
     *
     * @throws AuthenticationException
     */
    final public function count(Request $request): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;

        return self::success('Unseen notifications', null, [
            'count' => app(ListsNotifications::class)->unseenCount($user),
            'messages' => Conversations::unreadConversations($user),
        ]);
    }

    /**
     * The lines were on screen: mark notifications as seen. A cuid that is not a notification of the member is ignored.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('notification_cuids', description: 'The cuids of 1 to 100 notifications', required: true, type: 'array<string>')]
    #[BodyParameter('as_of', description: 'By cuid, the updated_at of the notification that was on screen. A notification that changed after it (a new reply joined it) stays unseen. Without a date, the notification is seen as it is now', required: false, type: 'array<string, string>', example: ['n4notificationexample0001' => '2026-12-25T10:00:00Z'])]
    final public function seen(Request $request): JsonResponse
    {
        app(MarksNotificationsSeen::class)->seen($request->user() ?? throw new AuthenticationException, $request->only(['notification_cuids', 'as_of']));

        return self::success('Notifications seen');
    }

    /**
     * "I am caught up": every open notification of level 2 ("Following") of the member is marked as read, in every
     * community or in the one that `community` names. It never touches "Needs you". It answers with the number of
     * notifications that it marked. When the request has a session, it also forgets the date of the "Catch up" card (#1476).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('community', description: 'Only the notifications of this community (cuid)', required: false, type: 'string')]
    final public function caughtUp(Request $request): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        $community = $request->input('community');
        if ($community !== null && ! is_string($community)) {
            throw ValidationException::withMessages(['community' => 'The community is a cuid']);
        }

        $marked = app(MarksNotificationsRead::class)->caughtUp($user, $community);
        if ($request->hasSession()) {
            $request->session()->forget(Constants::SESSION_CATCH_UP_SINCE);
        }

        return self::success('Caught up', null, ['marked' => $marked]);
    }

    /**
     * The line was opened or marked done: the notification is read, and seen. A mention in a chat space also moves the
     * chat cursor of the member forward to its message, never backward.
     *
     * @throws AuthenticationException
     */
    final public function read(Request $request, Notification $notification): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        $read = app(MarksNotificationsRead::class)->read($user, $notification);

        return self::success('Notification read', null, app(ListsNotifications::class)->present($user, $read)->toResource());
    }

    /**
     * Undo "read" (the "Done. Undo" of the list): the notification is open again, and still seen. It fails with a
     * business error when a newer notification about the same thing is open already. The chat cursor stays where it is.
     *
     * @throws AuthenticationException
     */
    final public function unread(Request $request, Notification $notification): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        $open = app(MarksNotificationsRead::class)->unread($user, $notification);

        return self::success('Notification open again', null, app(ListsNotifications::class)->present($user, $open)->toResource());
    }
}
