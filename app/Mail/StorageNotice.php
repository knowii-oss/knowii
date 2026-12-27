<?php

namespace App\Mail;

use App\Models\Community;
use App\Models\StorageAlert;
use App\Models\User;
use App\Support\ModerationNotices;
use App\Support\StorageAlerts;
use App\Support\StorageMessages;

/**
 * The storage of a community is nearly full or full (#1909, ADR 0089): to its owner and its admins, or to the account whose
 * personal communities share the storage. The subject has the words of the line in the application, and it is the first
 * sentence too: the text of the email says alone what it is about.
 */
final class StorageNotice extends AccountNotice
{
    /**
     * The person does not manage the community any more, or the storage has no limit any more
     */
    public const string NOT_FOR_THEM = 'does_not_manage_the_storage';

    public function __construct(User $reader, public StorageAlert $alert, public Community $community)
    {
        parent::__construct($reader);
    }

    /**
     * @return $this
     */
    public function build(): static
    {
        $isAccount = $this->alert->user_id !== null;
        $subject = StorageMessages::ofAlert($this->alert, $this->community);

        return $this->page(
            subject: $subject,
            sentences: [$subject.'.', ...$this->alert->percent === StorageAlert::FULL
                ? [
                    $isAccount ? __('When a file finds no room, you still write as before.') : __('When a file finds no room, people still write, comment, learn and join as before.'),
                    __('Nothing is deleted. To make room, delete what you do not need.'),
                ]
                : [$isAccount
                    ? __('Nothing changes until the storage is full. Then you cannot add a file, and everything else goes on.')
                    : __('Nothing changes until the storage is full. Then nobody can add a file, and everything else goes on.')]],
            button: __('See the files'),
            url: route('communities.storage', ['communitySlug' => $this->community->slug]),
            reason: ($isAccount
                ? __('You got this email because it is about your account.')
                : "You got this email because you are the owner or an admin of {$this->community->name}.").' '.__('You cannot turn it off. It comes again only after there was room again.'),
        );
    }

    public function refusal(User $reader): ?string
    {
        return StorageAlerts::isFor($reader, $this->community) ? ModerationNotices::mailRefusal($reader) : self::NOT_FOR_THEM;
    }

    protected function logName(): string
    {
        return 'An email about the storage of a community';
    }

    protected function logContext(): array
    {
        return ['community' => $this->community->cuid, 'percent' => $this->alert->percent];
    }
}
