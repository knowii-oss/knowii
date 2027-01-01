<?php

namespace App\Mail;

use App\Enums\KnowiiEventState;
use App\Enums\KnowiiReplaySource;
use App\Models\Event;
use App\Models\User;
use App\Support\ModerationNotices;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Gate;

/**
 * A person went out of a replay that cannot be made again (#1941, ADR 0104). To the people who run the event: when it is deleted, and what
 * they can do until then, at once and again near the end. To the person who went out: that it is gone. No email says who went out, or why.
 * To the people who run the event too: somebody did not agree to be in the replay, and it goes offline without an answer. At once, and to
 * everybody who runs it near that day. The email does not name them. Beside each one is a line in the application (FilmMessages).
 */
final class ReplayNotice extends AccountNotice
{
    public const string GOES = 'goes';

    public const string GOES_SOON = 'goes_soon';

    public const string GONE = 'gone';

    public const string ASKED = 'asked';

    public const string ASKED_SOON = 'asked_soon';

    /**
     * The person does not run the event any more, the film is gone, replaced or made again, or each request has its answer
     */
    public const string OVER = 'nothing_to_do_any_more';

    /**
     * @param  self::GOES|self::GOES_SOON|self::GONE|self::ASKED|self::ASKED_SOON  $about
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

        $isRequest = str_starts_with($this->about, self::ASKED);
        $end = $isRequest ? $this->event->openReplayRequests()->where('due_at', '>', now())->first()?->due_at : $this->event->replay?->goes_at;
        $day = $end === null ? '' : self::inZoneOf($this->reader, $end)->format('j F Y');
        $isSoon = in_array($this->about, [self::GOES_SOON, self::ASKED_SOON], true);
        $url = route('events.show', ['communitySlug' => $this->event->community->slug, 'spaceSlug' => $this->event->space->slug, 'eventSlug' => $this->event->slug]);
        if ($isRequest) {
            $isShown = $this->event->state === KnowiiEventState::Published && $this->event->isPast();

            return $this->page(
                subject: ($isSoon ? 'Reminder: answer' : 'Answer')." by {$day}: somebody did not agree to be in the replay of {$title}",
                sentences: [
                    "Somebody says that they are in the replay of {$title} and did not agree. The page of the event says who, and where in the film when they said it.",
                    $this->event->replay?->source === KnowiiReplaySource::Link
                        ? ($isShown
                            ? __('If they are in it, change the link to a video without them, and then say so in your answer. You can also say that they are not in it, or remove the replay.')
                            : __('If they are in it, remove the replay: you can change its link only when the event is published and over. You can also say that they are not in it.'))
                        : __('You can take a person out whose microphone, camera or screen has them, say that they are not in it, or delete the replay.'),
                    match (true) {
                        $this->event->replay?->taken_out_at !== null => __('Members cannot watch it, because another person went out of it.'),
                        $this->event->replay?->published_at === null || ! $isShown => "Members cannot watch it now. From {$day} on, nobody can publish it without your answer.",
                        default => "Without an answer, no member can watch the replay from {$day}".($end === null ? '' : ' at '.self::inZoneOf($this->reader, $end)->format('H:i (e)')).' on. '.__('We do not delete it. It stays offline until one of you answers and publishes it again.'),
                    },
                ],
                button: __('Open the event'),
                url: $url,
                reason: __('You got this email because you run this event.').' '.($isSoon ? __('Everybody who runs it gets this one.') : __('If nobody answers, it comes once more, two days before the end.')),
            );
        }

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
            url: $url,
            reason: __('You got this email because you run this event.').' '.($isSoon ? __('It is the last one about this replay.') : __('It comes once more, two days before the end.')),
        );
    }

    public function refusal(User $reader): ?string
    {
        $end = str_starts_with($this->about, self::ASKED) ? $this->event->openReplayRequests()->where('due_at', '>', now())->first()?->due_at : $this->event->replay()->first()?->goes_at;
        $isOver = $this->about !== self::GONE && ($end?->isFuture() !== true || Gate::forUser($reader)->denies('manageReplay', $this->event));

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
