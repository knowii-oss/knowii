<?php

namespace App\Mail;

use App\Enums\KnowiiNotificationKind;
use App\Models\ModerationCase;
use App\Models\User;
use App\Support\ModerationNotices;

/**
 * An email about a decision on a report (#1480, ADR 0081, ADR 0054): to the author of the content, or to a reporter. The words
 * and the right to get it are read from the case at the send (AccountNotice).
 */
abstract class ModerationMail extends AccountNotice
{
    /**
     * The person is no longer the author or a reporter of the case
     */
    public const string NO_ROLE = 'no_role_in_the_case';

    final public function __construct(User $reader, public ModerationCase $case)
    {
        parent::__construct($reader);
    }

    /**
     * The kind of the line that the mail goes with
     */
    abstract public function kind(): KnowiiNotificationKind;

    public function refusal(User $reader): ?string
    {
        return ModerationNotices::hasRole($this->case, $reader->id, $this->kind()) ? ModerationNotices::mailRefusal($reader) : self::NO_ROLE;
    }

    protected function logName(): string
    {
        return 'An email about a decision on a report';
    }

    protected function logContext(): array
    {
        return ['case' => $this->case->cuid, 'kind' => $this->kind()->value];
    }
}
