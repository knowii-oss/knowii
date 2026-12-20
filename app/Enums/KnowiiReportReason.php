<?php

namespace App\Enums;

/**
 * Why a member reports an item (#1394, ADR 0081). "Against the law" is a notice of illegal content (article 16 of the
 * Digital Services Act): it needs a text and the statement of good faith, and it also goes to the operator by mail.
 * "Something else" needs a text. WARNING: aligned with REPORT_REASONS (report.schema.ts)
 */
enum KnowiiReportReason: string
{
    case Spam = 'spam';
    case Harassment = 'harassment';
    // Against the rules of this community
    case Rules = 'rules';
    // Against the law
    case Illegal = 'illegal';
    // Something else
    case Other = 'other';

    /**
     * The reasons that need a text
     */
    public function needsText(): bool
    {
        return $this === self::Illegal || $this === self::Other;
    }

    /**
     * The words of the reason, as the dialog shows them
     */
    public function label(): string
    {
        return match ($this) {
            self::Spam => 'Spam',
            self::Harassment => 'Harassment or hate',
            self::Rules => 'Against the rules of this community',
            self::Illegal => 'Against the law',
            self::Other => 'Something else',
        };
    }

    /**
     * @return list<string>
     */
    public static function toStringArray(): array
    {
        return array_column(self::cases(), 'value');
    }
}
