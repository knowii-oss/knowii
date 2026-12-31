<?php

namespace App\Mail;

use App\Enums\KnowiiCommunityMemberRole;
use App\Models\Community;
use App\Models\User;
use App\Support\ModerationNotices;

/**
 * Tells the new owner of a community what they can do now, and what the owner before is (#1339, ADR 0035). It does not go when the
 * community has another owner by then.
 */
final class CommunityOwnershipTransferred extends AccountNotice
{
    /**
     * @param  KnowiiCommunityMemberRole  $formerOwnerRole  An admin, or a member when the team had no free place (#1910)
     */
    public function __construct(User $reader, public Community $community, public User $formerOwner, public KnowiiCommunityMemberRole $formerOwnerRole)
    {
        parent::__construct($reader);
    }

    /**
     * @return $this
     */
    public function build(): static
    {
        $names = ['name' => $this->formerOwner->name, 'community' => $this->community->name];
        // The owner before can leave, or get another role, before the send
        $isStill = $this->community->getMemberById($this->formerOwner->id)?->role === $this->formerOwnerRole;

        return $this->page(
            subject: __('You are now the owner of :community on Knowii', $names),
            sentences: [
                __('You said yes to :name: you are the owner of the :community community on Knowii now.', $names),
                __('As the owner, you can change the details of the community, choose its admins, give the community to another member and delete it.'),
                ...($isStill ? [$this->formerOwnerRole === KnowiiCommunityMemberRole::Admin
                    ? __(':name is now an admin.', $names)
                    : __(':name is now a member, because the team has no free place.', $names)] : []),
                __('If you do not want to own this community any more, ask another member in the settings. The person must say yes.'),
            ],
            button: __('Open the settings of the community'),
            url: route('communities.settings', ['communitySlug' => $this->community->slug]),
            reason: __('You got this email because you said yes to :name. You cannot turn it off.', $names),
        );
    }

    public function refusal(User $reader): ?string
    {
        return $this->community->owner_id === $reader->id ? ModerationNotices::mailRefusal($reader) : OwnershipAnswered::OUTDATED;
    }

    protected function logName(): string
    {
        return 'An email to the new owner of a community';
    }

    protected function logContext(): array
    {
        return ['community' => $this->community->cuid];
    }
}
