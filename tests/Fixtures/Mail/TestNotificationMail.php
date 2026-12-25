<?php

namespace Tests\Fixtures\Mail;

use App\Enums\KnowiiNotificationEmailGroup;
use App\Mail\NotificationMail;
use App\Models\Community;
use App\Models\NotificationEmailSetting;
use App\Models\User;
use Symfony\Component\Mime\Email;

/**
 * A notification mail for the tests of the email delivery (#1477, #1478): its groups and its community are fixed when it is
 * queued. Without an account, it makes one with no quiet hours, so that a test runs at any time of the day. Its HTML and its
 * plain text end with the footer of every notification mail.
 */
class TestNotificationMail extends NotificationMail
{
    public User $user;

    public function __construct(
        public string $text = 'A test notification',
        ?User $user = null,
        public KnowiiNotificationEmailGroup $group = KnowiiNotificationEmailGroup::RepliesAndMentions,
        public ?KnowiiNotificationEmailGroup $secondGroup = null,
        public ?Community $about = null,
    ) {
        $this->user = $user ?? User::factory()->create();
        if ($user === null) {
            NotificationEmailSetting::factory()->withoutQuietHours()->create(['user_id' => $this->user->id]);
        }
    }

    public function account(): User
    {
        return $this->user;
    }

    /**
     * @return non-empty-list<KnowiiNotificationEmailGroup>
     */
    public function emailGroups(): array
    {
        return $this->secondGroup === null ? [$this->group] : [$this->group, $this->secondGroup];
    }

    public function community(): ?Community
    {
        return $this->about;
    }

    /**
     * @return $this
     */
    public function build(): static
    {
        $footer = $this->footerData();
        $html = '<p>'.e($this->text).'</p>'.view('emails.partials.notification-footer', $footer)->render();
        $plain = $this->text."\n\n".view('emails.partials.notification-footer', $footer + ['plain' => true])->render();

        return $this->html($html)
            ->subject($this->text)
            ->withSymfonyMessage(static fn (Email $message) => $message->text($plain));
    }
}
