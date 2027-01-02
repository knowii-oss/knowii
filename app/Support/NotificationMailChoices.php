<?php

namespace App\Support;

use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationEmailRhythm;
use App\Models\NotificationEmailChoice;
use App\Models\NotificationEmailCommunityStop;
use App\Models\NotificationEmailSetting;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * What a member chose for the notification email, as one value (#1393, ADR 0084): the time zone of the account, the rhythm,
 * the quiet hours, the pause, the groups that are off and the communities that are stopped. The rhythm and the gate read it,
 * and no other code reads the three tables to decide about a mail.
 */
final readonly class NotificationMailChoices
{
    /**
     * The groups that follow "Email me when I am away" (design 6.2). The other groups have a moment of their own
     *
     * @var list<KnowiiNotificationEmailGroup>
     */
    public const array RHYTHM_GROUPS = [KnowiiNotificationEmailGroup::RepliesAndMentions, KnowiiNotificationEmailGroup::DirectMessages];

    /**
     * The groups that the settings of every account turn on and off: the ones whose email is part of the plan of #1393. The slice of
     * another group adds it here, so the settings never offer a switch for an email that does not exist
     *
     * @var list<KnowiiNotificationEmailGroup>
     */
    public const array SETTINGS_GROUPS = [KnowiiNotificationEmailGroup::RepliesAndMentions, KnowiiNotificationEmailGroup::DirectMessages];

    /**
     * @param  list<KnowiiNotificationEmailGroup>  $stoppedGroups
     * @param  list<int>  $stoppedCommunityIds
     */
    public function __construct(
        public string $zone,
        public KnowiiNotificationEmailRhythm $rhythm = KnowiiNotificationEmailRhythm::Soon,
        public string $quietFrom = NotificationEmailSetting::DEFAULT_QUIET_FROM,
        public string $quietUntil = NotificationEmailSetting::DEFAULT_QUIET_UNTIL,
        public ?CarbonImmutable $pausedUntil = null,
        public array $stoppedGroups = [],
        public array $stoppedCommunityIds = [],
    ) {}

    /**
     * The groups that the settings of this account turn on and off. The one about the places for members (#1910) is there for a person who
     * can get its email: they manage a community, on an instance with plans. The one about cohorts (#2064) for a person who is in one or has a
     * kept place
     *
     * @return list<KnowiiNotificationEmailGroup>
     */
    public static function settingsGroupsOf(User $user): array
    {
        return [
            ...self::SETTINGS_GROUPS,
            ...(MemberAlerts::concern($user) ? [KnowiiNotificationEmailGroup::MemberPlaces] : []),
            ...(CohortMessages::concern($user) ? [KnowiiNotificationEmailGroup::Cohorts] : []),
        ];
    }

    /**
     * The time zone of an account. An account without one has the time zone of the instance (ADR 0048)
     */
    public static function zoneOf(User $user): string
    {
        return $user->timeZone() ?? config()->string('app.timezone');
    }

    /**
     * The choices of an account, read now
     */
    public static function of(User $user): self
    {
        return self::ofMany([$user])[$user->id];
    }

    /**
     * The choices of a chunk of accounts, by account, with three queries
     *
     * @param  iterable<User>  $users
     * @return array<int, self>
     */
    public static function ofMany(iterable $users): array
    {
        $byId = [];
        foreach ($users as $user) {
            $byId[$user->id] = $user;
        }
        $ids = array_keys($byId);

        $settings = NotificationEmailSetting::query()->whereIn('user_id', $ids)->get()->keyBy('user_id');
        $groups = [];
        foreach (NotificationEmailChoice::query()->whereIn('user_id', $ids)->where('state', NotificationEmailChoice::STATE_OFF)->orderBy('id')->get() as $choice) {
            $groups[$choice->user_id][] = $choice->group;
        }
        $communities = [];
        foreach (NotificationEmailCommunityStop::query()->whereIn('user_id', $ids)->orderBy('id')->get(['user_id', 'community_id']) as $stop) {
            $communities[$stop->user_id][] = $stop->community_id;
        }

        return array_map(static function (User $user) use ($settings, $groups, $communities): self {
            $chosen = $settings->get($user->id) ?? new NotificationEmailSetting(['user_id' => $user->id]);

            return new self(
                self::zoneOf($user),
                $chosen->rhythm,
                $chosen->quiet_from,
                $chosen->quiet_until,
                $chosen->paused_until?->toImmutable(),
                $groups[$user->id] ?? [],
                $communities[$user->id] ?? [],
            );
        }, $byId);
    }

    /**
     * The group sends email: the member did not stop it, and the rhythm of its email is not "Never"
     */
    public function allows(KnowiiNotificationEmailGroup $group): bool
    {
        return ! in_array($group, $this->stoppedGroups, true)
            && ! ($this->rhythm === KnowiiNotificationEmailRhythm::Never && in_array($group, self::RHYTHM_GROUPS, true));
    }

    /**
     * The community sends email: the member did not stop it
     */
    public function allowsCommunity(int $communityId): bool
    {
        return ! in_array($communityId, $this->stoppedCommunityIds, true);
    }

    public function isPausedAt(CarbonImmutable $moment): bool
    {
        return $this->pausedUntil !== null && $this->pausedUntil->greaterThan($moment);
    }
}
