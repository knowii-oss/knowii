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
 * The account of the owner asked a member to become the owner of a community (#1910, ADR 0035): to the owner, with the way to take the
 * question back. It does not go when the question is over at the send. The job holds the member by the cuid, and not as a model, so that its
 * delivery says so also when this person deleted the account.
 */
final class OwnershipQuestionSent extends AccountNotice
{
    public string $member;

    public Community $community;

    public string $question;

    public Carbon $endsAt;

    public function __construct(User $reader, OwnershipOffer $offer, User $member)
    {
        parent::__construct($reader);
        [$this->member, $this->community, $this->question, $this->endsAt] = [$member->cuid, $offer->community, $offer->cuid, $offer->ends_at];
    }

    /**
     * @return $this
     */
    public function build(): static
    {
        $names = ['name' => User::query()->where('cuid', $this->member)->firstOrFail()->name, 'community' => $this->community->name];
        $words = __('You asked :name to become the owner of :community', $names);

        return $this->page(
            subject: $words,
            sentences: [
                $words.'.',
                __('Nothing changes before :name says yes. The question ends on :end.', [...$names, 'end' => AccessLength::inWords($this->endsAt, NotificationMailChoices::zoneOf($this->reader), true)]),
                __('After a yes, only the new owner can give the community back to you. Until then, you can take the question back in the settings of the community.'),
                __('You did not ask this? Take the question back, then change your password.'),
            ],
            button: __('Open the question'),
            // WARNING: aligned with OWNER_SECTION_ID (ownership-words.ts)
            url: route('communities.settings', ['communitySlug' => $this->community->slug]).'#owner',
            reason: __('You got this email because the question was asked with your account. You cannot turn it off.'),
        );
    }

    public function refusal(User $reader): ?string
    {
        return OwnershipOffers::open($this->community)?->cuid === $this->question ? ModerationNotices::mailRefusal($reader) : OwnershipAsked::OVER;
    }

    protected function logName(): string
    {
        return 'An email to an owner who asked a member to own a community';
    }

    protected function logContext(): array
    {
        return ['community' => $this->community->cuid];
    }
}
