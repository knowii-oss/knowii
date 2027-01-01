<?php

namespace App\Mail;

use App\Enums\KnowiiEventState;
use App\Models\Event;
use App\Models\User;
use App\Support\ModerationNotices;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Gate;

/**
 * A person went out of a replay that cannot be made again (#1941, ADR 0104). To the people who run the event: when it is deleted, and what
 * they can do until then, at once and again near the end. To the person who went out: that it is gone. No email says who went out, or why.
 * Beside it is a line in the application (FilmMessages).
 */
final class ReplayNotice extends AccountNotice
{
    public const string GOES = 'goes';

    public const string GOES_SOON = 'goes_soon';

    public const string GONE = 'gone';

    /**
     * The person does not run the event any more, or the film is gone, replaced or made again
     */
    public const string OVER = 'nothing_to_do_any_more';

    /**
     * @param  self::GOES|self::GOES_SOON|self::GONE  $about
     */
    public function __construct(User $reader, public Event $event, public string $about)
    {
        parent::__construct($reader);
    }

    /**
     * @return $this
     */
    public function build(): static
    {
        $title = '"'.$this->event->title.'"';
        if ($this->about === self::GONE) {
            return $this->page(
                subject: "The replay of {$title} is deleted",
                sentences: [
                    "The replay of {$title} that you were in is deleted. Nobody can watch it here any more.",
                    __('If somebody downloaded it before, we cannot delete that copy. You do not have to do anything.'),
                ],
                button: __('See your recordings'),
                url: route('profile.show').'#recordings',
                reason: __('You got this email because you said yes to a recording and were in its replay, until you went out or the people who run the event took you out. There is one email for each replay.'),
            );
        }

        $end = $this->event->replay?->goes_at;
        $day = $end === null ? '' : self::inZoneOf($this->reader, $end)->format('j F Y');
        $isSoon = $this->about === self::GOES_SOON;

        return $this->page(
            subject: ($isSoon ? 'Reminder: the' : 'The')." replay of {$title} will be deleted on {$day}",
            sentences: [
                "The replay of {$title} will be deleted on {$day}".($end === null ? '' : ' at '.self::inZoneOf($this->reader, $end)->format('H:i (e)')).'.',
                __('A person went out of it, and we cannot make it again without them. The members cannot watch it.'),
                $this->event->state === KnowiiEventState::Published && $this->event->isPast()
                    ? __('You can keep the talk: download the film, cut the person out with another tool, and add your new film as a link. Then delete each copy that shows the person.')
                    : __('You can keep the talk: download the film, and cut the person out with another tool. Then delete each copy that shows the person.'),
                __('If you do nothing, we delete the film on that day. It goes earlier when another person in it deletes their account, so download it now.'),
            ],
            button: __('Open the event'),
            url: route('events.show', ['communitySlug' => $this->event->community->slug, 'spaceSlug' => $this->event->space->slug, 'eventSlug' => $this->event->slug]),
            reason: __('You got this email because you run this event.').' '.($isSoon ? __('It is the last one about this replay.') : __('It comes once more, two days before the end.')),
        );
    }

    public function refusal(User $reader): ?string
    {
        $film = $this->event->replay()->first();
        $isOver = $this->about !== self::GONE && ($film?->goes_at?->isFuture() !== true || Gate::forUser($reader)->denies('manageReplay', $this->event));

        return $isOver ? self::OVER : ModerationNotices::mailRefusal($reader);
    }

    /**
     * The zone that the reader chose, else the one of the instance: the email names it
     */
    private static function inZoneOf(User $reader, CarbonInterface $at): CarbonInterface
    {
        return $at->copy()->setTimezone($reader->timeZone() ?? config()->string('app.timezone'));
    }

    protected function logName(): string
    {
        return 'An email about the end of a replay';
    }

    protected function logContext(): array
    {
        return ['event' => $this->event->cuid, 'about' => $this->about];
    }
}
