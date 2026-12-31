<?php

namespace App\Mail;

use App\Enums\KnowiiCommunityMemberRole;
use App\Models\Community;
use App\Models\User;
use App\Support\ModerationNotices;

/**
 * The answer of the member who was asked to own a community (#1910, ADR 0035): to the person who asked. After a yes, it says what this
 * person is now.
 */
final class OwnershipAnswered extends AccountNotice
{
    public const string OUTDATED = 'the_role_changed_again';

    /**
     * @param  ?KnowiiCommunityMemberRole  $role  What the owner before is now, or null after a no
     */
    public function __construct(User $reader, public Community $community, public User $member, public ?KnowiiCommunityMemberRole $role)
    {
        parent::__construct($reader);
    }

    /**
     * @return $this
     */
    public function build(): static
    {
        $names = ['name' => $this->member->name, 'community' => $this->community->name];
        $isNo = $this->role === null;
        $words = $isNo ? __(':name does not want to become the owner of :community', $names) : __(':name is the owner of :community now', $names);

        return $this->page(
            subject: $words,
            sentences: [
                $words.'.',
                match ($this->role) {
                    null => __('You are still the owner, and nothing changed. You can ask another member in the settings of the community.'),
                    KnowiiCommunityMemberRole::Member => __('You are a member of the community now, because the team had no free place.'),
                    default => __('You are an admin of the community now.'),
                },
            ],
            button: $isNo ? __('Open the settings of the community') : __('Open the community'),
            url: route($isNo ? 'communities.settings' : 'communities.show', ['communitySlug' => $this->community->slug]),
            reason: __('You got this email because you asked :name. You cannot turn it off.', $names),
        );
    }

    public function refusal(User $reader): ?string
    {
        // The email says who owns the community and what the reader is now. Another change since the answer makes it wrong
        $isTrue = $this->role === null
            ? $this->community->owner_id === $reader->id
            : $this->community->owner_id === $this->member->id && $this->community->getMemberById($reader->id)?->role === $this->role;

        return $isTrue ? ModerationNotices::mailRefusal($reader) : self::OUTDATED;
    }

    protected function logName(): string
    {
        return 'An email with the answer about the owner of a community';
    }

    protected function logContext(): array
    {
        return ['community' => $this->community->cuid];
    }
}
