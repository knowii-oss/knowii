<?php

namespace App\Support;

use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationEmailRhythm;
use App\Models\NotificationEmailChoice;
use App\Models\NotificationEmailSetting;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * What a member chose for the notification email, as one value (#1393, ADR 0084): the time zone of the account, the rhythm,
 * the quiet hours, the pause and the groups that are off. The rhythm and the gate read it, and no other code reads the two
 * tables to decide about a mail.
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
     * @param  list<KnowiiNotificationEmailGroup>  $stoppedGroups
     */
    public function __construct(
        public string $zone,
        public KnowiiNotificationEmailRhythm $rhythm = KnowiiNotificationEmailRhythm::Soon,
        public string $quietFrom = NotificationEmailSetting::DEFAULT_QUIET_FROM,
        public string $quietUntil = NotificationEmailSetting::DEFAULT_QUIET_UNTIL,
        public ?CarbonImmutable $pausedUntil = null,
        public array $stoppedGroups = [],
    ) {}

    /**
     * The choices of an account, read now. An account without a time zone has the one of the instance (ADR 0048)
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
            $user->timeZone() ?? config()->string('app.timezone'),
            $settings->rhythm,
            $settings->quiet_from,
            $settings->quiet_until,
            $settings->paused_until?->toImmutable(),
            array_values($stopped),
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

    public function isPausedAt(CarbonImmutable $moment): bool
    {
        return $this->pausedUntil !== null && $this->pausedUntil->greaterThan($moment);
    }
}
