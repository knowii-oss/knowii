<?php

namespace App\Support;

use App\Enums\KnowiiGettingStartedState;
use App\Models\Community;

/**
 * The "Getting started" card of one membership (#1398, ADR 0083), as GettingStarted reads it. GettingStartedResource gives
 * it to the member, and to nobody else.
 *
 * @phpstan-type LandingStep array{cuid: string, name: string, slug: string, type: string, can_contribute: bool}
 * @phpstan-type ProgramStepDetails array{cuid: string, title: string, slug: string}
 * @phpstan-type Step array{key: string, done: bool, space?: LandingStep, programs?: int, program?: ProgramStepDetails}
 */
final readonly class GettingStartedCard
{
    /**
     * @param  list<Step>|null  $steps  Null: the steps were not read (a card of the list of the account after the first)
     * @param  Community|null  $community  Set when the card shows outside its community (the dashboard, the list of the account)
     */
    public function __construct(
        public KnowiiGettingStartedState $state,
        public ?array $steps,
        public ?Community $community = null,
    ) {}

    public function doneCount(): int
    {
        return count(array_filter($this->steps ?? [], static fn (array $step): bool => $step['done']));
    }

    public function total(): int
    {
        return count($this->steps ?? []);
    }

    /**
     * Whether every step reads as done now. The state alone tells that the card is finished
     */
    public function allDone(): bool
    {
        return $this->steps !== null && $this->doneCount() === $this->total();
    }

    public function withState(KnowiiGettingStartedState $state): self
    {
        return new self($state, $this->steps, $this->community);
    }

    public function withCommunity(Community $community): self
    {
        return new self($this->state, $this->steps, $community);
    }
}
