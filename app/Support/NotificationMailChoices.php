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
     * The groups that the settings turn on and off: the ones whose email is part of the plan of #1393. The slice of another
     * group adds it here, so the settings never offer a switch for an email that does not exist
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
        $settings = NotificationEmailSetting::of($user->id);
        $stopped = NotificationEmailChoice::query()
            ->where('user_id', $user->id)
            ->where('state', NotificationEmailChoice::STATE_OFF)
            ->orderBy('id')
            ->get()
            ->map(static fn (NotificationEmailChoice $choice): KnowiiNotificationEmailGroup => $choice->group)
            ->all();

        return new self(
            self::zoneOf($user),
            $settings->rhythm,
            $settings->quiet_from,
            $settings->quiet_until,
            $settings->paused_until?->toImmutable(),
            array_values($stopped),
            array_values(NotificationEmailCommunityStop::query()->where('user_id', $user->id)->orderBy('id')->get(['community_id'])
                ->map(static fn (NotificationEmailCommunityStop $stop): int => $stop->community_id)
                ->all()),
        );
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
