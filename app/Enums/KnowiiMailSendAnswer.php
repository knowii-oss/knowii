<?php

namespace App\Enums;

/**
 * What a send that threw an error means (#1393, ADR 0084), read by App\Support\MailSendAnswer. `not_sent`: the mail did not
 * go, for sure. `already_known`: the provider knows the key of the mail with another content, from an earlier try. `unsure`: everything else, the
 * mail can be in the mailbox.
 */
enum KnowiiMailSendAnswer: string
{
    case NotSent = 'not_sent';
    case AlreadyKnown = 'already_known';
    case Unsure = 'unsure';
}
