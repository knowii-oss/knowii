<?php

namespace App\Mail;

use App\Models\Community;
use App\Models\OwnershipOffer;
use App\Models\User;
use App\Support\AccessLength;
use App\Support\ModerationNotices;
use App\Support\NotificationMailChoices;
use App\Support\OwnershipOffers;
use Carbon\Carbon;

/**
 * The owner of a community asks a member to become its owner (#1910, ADR 0035): to this member. When the question is over at the send, no
 * email goes: the job holds the question by its cuid, and not as a model, so that its delivery says so also when the row is gone.
 */
final class OwnershipAsked extends AccountNotice
{
    public const string OVER = 'the_question_is_over';

    public User $owner;

    public Community $community;

    public string $question;

    public Carbon $endsAt;

    public function __construct(User $reader, OwnershipOffer $offer)
    {
        parent::__construct($reader);
        [$this->owner, $this->community, $this->question, $this->endsAt] = [$offer->owner, $offer->community, $offer->cuid, $offer->ends_at];
    }

    /**
     * @return $this
     */
    public function build(): static
    {
        $names = ['name' => $this->owner->name, 'community' => $this->community->name];
        $words = __(':name asks you to become the owner of :community', $names);

        return $this->page(
            subject: $words,
            sentences: [
                $words.'.',
                __('As the owner, you run the community and choose who helps you. You are responsible for the community and for the data of its members.'),
                __('Nothing changes before you say yes. You can answer until :end.', ['end' => AccessLength::inWords($this->endsAt, NotificationMailChoices::zoneOf($this->reader), true)]),
            ],
            button: __('Read the question'),
            url: route('communities.show', ['communitySlug' => $this->community->slug]).'#ownership',
            reason: __('You got this email because :name asked you. You cannot turn it off.', $names),
        );
    }

    public function refusal(User $reader): ?string
    {
        return OwnershipOffers::open($this->community)?->cuid === $this->question ? ModerationNotices::mailRefusal($reader) : self::OVER;
    }

    protected function logName(): string
    {
        return 'An email with the question to own a community';
    }

    protected function logContext(): array
    {
        return ['community' => $this->community->cuid];
    }
}
