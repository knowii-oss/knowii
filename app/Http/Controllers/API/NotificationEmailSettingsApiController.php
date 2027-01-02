<?php

namespace App\Http\Controllers\API;

use App\Contracts\Notifications\PausesNotificationEmail;
use App\Contracts\Notifications\StopsCommunityEmail;
use App\Contracts\Notifications\UpdatesNotificationEmailSettings;
use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationEmailSettingsResource;
use App\Models\Community;
use App\Models\User;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The settings of the notification email of the current member (#1393, ADR 0084): one set for every community, and the
 * communities whose email the member stopped. Own settings only: no parameter names another account. The mail that a person asks for (the sign-in link, the password reset) and the
 * emails about the account do not depend on them.
 */
class NotificationEmailSettingsApiController extends Controller
{
    use ApiResponses;

    /**
     * The settings of the notification email. `rhythm`: `soon` (the first email of the day after 10 minutes, the later items
     * together at 17:00 or 08:00), `twice_a_day` (08:00 and 17:00) or `never`, for the emails about replies, mentions and
     * direct messages. `quiet_hours`: no notification email goes between `from` and `until`, two wall times in the time zone
     * of the account; the same value twice means no quiet hours. `groups`: true when the
     * member did not turn the group off, also with the rhythm `never`. `groups.member_places` (a community that is nearly full or
     * full) is there only for the owner and the admins of a community, on an instance with plans, and `groups.cohorts` (a kept place, a new host) only for a
     * person who is or was in a cohort, or has a place in one that is open. `paused_until`: the end of the pause, null without a
     * pause. `stopped_communities`: the communities of the member whose notification email they stopped, by name.
     * `time_zone`: the zone of these times, the one of the account, or of the instance when the account has none.
     *
     * @throws AuthenticationException
     */
    final public function show(Request $request): JsonResponse
    {
        return self::success('Notification email settings', null, self::user($request)->toResource(NotificationEmailSettingsResource::class));
    }

    /**
     * Change the settings of the notification email. Each field is optional, and a field that is not given does not change.
     * Answers with the settings.
     *
     * @throws AuthenticationException
     * @throws ValidationException
     */
    #[BodyParameter('rhythm', description: 'When the emails about replies, mentions and direct messages go: `soon`, `twice_a_day` or `never`', required: false, type: 'string', example: 'twice_a_day')]
    #[BodyParameter('quiet_hours', description: 'No notification email between these two times (`HH:MM`, in the time zone of the account). A time that is not given does not change, and an object without a time is refused. The same value twice: no quiet hours', required: false, type: 'array{from?: string, until?: string}', example: ['from' => '22:00', 'until' => '08:00'])]
    #[BodyParameter('groups', description: 'false: the member turns the group off. true: the group is on, and its emails follow the rhythm. A group that is not given does not change. `member_places` and `cohorts` work only when the settings of the account hold them', required: false, type: 'array{replies_and_mentions?: bool, direct_messages?: bool, member_places?: bool, cohorts?: bool}', example: ['direct_messages' => false])]
    final public function update(Request $request): JsonResponse
    {
        $user = self::user($request);
        app(UpdatesNotificationEmailSettings::class)->update($user, $request->only(['rhythm', 'quiet_hours', 'groups']));

        return self::success('Notification email settings updated', null, $user->toResource(NotificationEmailSettingsResource::class));
    }

    /**
     * Pause all the notification email of the account, from now, for two weeks or one month. The pause ends by itself. A
     * pause that runs gets the new end. Answers with the settings.
     *
     * @throws AuthenticationException
     * @throws ValidationException
     */
    #[BodyParameter('duration', description: 'How long the notification email stops: `two_weeks` or `one_month`', required: true, type: 'string', example: 'two_weeks')]
    final public function pause(Request $request): JsonResponse
    {
        $user = self::user($request);
        app(PausesNotificationEmail::class)->pause($user, $request->only(['duration']));

        return self::success('Notification email paused', null, $user->toResource(NotificationEmailSettingsResource::class));
    }

    /**
     * End the pause of the notification email now. Without a pause, nothing changes. Answers with the settings.
     *
     * @throws AuthenticationException
     */
    final public function endPause(Request $request): JsonResponse
    {
        $user = self::user($request);
        app(PausesNotificationEmail::class)->end($user);

        return self::success('Pause of the notification email ended', null, $user->toResource(NotificationEmailSettingsResource::class));
    }

    /**
     * Stop all the notification email about a community, for the current member. The notifications stay in the application,
     * and the other communities do not change. The stop ends when the member leaves the community. Only a member of the
     * community (403 otherwise). Answers with the settings.
     *
     * @throws AuthenticationException
     * @throws AuthorizationException
     */
    final public function stopCommunity(Request $request, Community $community): JsonResponse
    {
        $user = self::user($request);
        app(StopsCommunityEmail::class)->stop($user, $community);

        return self::success('Email of the community stopped', null, $user->toResource(NotificationEmailSettingsResource::class));
    }

    /**
     * Turn the notification email about a community on again: the other settings of the member count for it. Without a
     * stop, nothing changes. Only a member of the community (403 otherwise). Answers with the settings.
     *
     * @throws AuthenticationException
     * @throws AuthorizationException
     */
    final public function turnOnCommunity(Request $request, Community $community): JsonResponse
    {
        $user = self::user($request);
        app(StopsCommunityEmail::class)->turnOn($user, $community);

        return self::success('Email of the community turned on', null, $user->toResource(NotificationEmailSettingsResource::class));
    }

    /**
     * @throws AuthenticationException
     */
    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new AuthenticationException;
    }
}
