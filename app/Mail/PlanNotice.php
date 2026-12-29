<?php

namespace App\Mail;

use App\Enums\KnowiiFeature;
use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Models\User;
use App\Support\Features;
use App\Support\ModerationNotices;
use App\Support\PlanMailWords;
use Illuminate\Support\Facades\Mail;

/**
 * An administrator of the instance gave a plan to a community by hand, or ended it (#1910, ADR 0090): to its owner, with the reason.
 * Whether it tells the start or the end is read from the row at the send, and so is what counts for the community now.
 */
final class PlanNotice extends AccountNotice
{
    /**
     * The person does not own the community any more, or the instance has no plans any more
     */
    public const string NOT_FOR_THEM = 'does_not_own_the_community';

    /**
     * The end has an email of its own, and a plan that was given again too
     */
    public const string OVER = 'the_plan_ended_before_the_email';

    public function __construct(User $reader, public CommunityPlanGrant $grant, public bool $isEnd)
    {
        parent::__construct($reader);
    }

    /**
     * Queues the email about this act for the owner of now. The caller commits first
     */
    public static function tell(Community $community, CommunityPlanGrant $grant): void
    {
        $owner = User::query()->whereIn('id', Community::query()->whereKey($community->id)->select('owner_id'))->first();
        if ($owner !== null && ModerationNotices::mailRefusal($owner) === null) {
            Mail::queue((new self($owner, $grant, $grant->ended_at !== null))->recordDelivery($owner));
        }
    }

    /**
     * @return $this
     */
    public function build(): static
    {
        $community = $this->grant->community;
        $words = $this->isEnd ? PlanMailWords::ended($this->grant) : PlanMailWords::given($this->grant);

        return $this->page(
            subject: $words[0],
            // The text of the email says alone what it is about
            sentences: [$words[0].'.', ...array_slice($words, 1)],
            button: __('Open the community'),
            url: route('communities.show', ['communitySlug' => $community->slug]),
            reason: "You got this email because you are the owner of {$community->name}. ".__('You cannot turn it off. It comes when the team of this site changes your plan.'),
        );
    }

    public function refusal(User $reader): ?string
    {
        return match (true) {
            ! Features::exists(KnowiiFeature::Plans), $this->grant->community->owner_id !== $reader->id => self::NOT_FOR_THEM,
            ! $this->isEnd && $this->grant->ended_at !== null => self::OVER,
            default => ModerationNotices::mailRefusal($reader),
        };
    }

    protected function logName(): string
    {
        return 'An email about the plan of a community';
    }

    protected function logContext(): array
    {
        return ['community' => $this->grant->community->cuid, 'grant' => $this->grant->cuid];
    }
}
