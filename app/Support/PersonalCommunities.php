<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\KnowiiCommunityVisibility;
use App\Models\Community;
use Illuminate\Validation\ValidationException;

/**
 * A personal community is for one person, always (ADR 0033, ADR 0035): the server refuses the settings that need a
 * second person, and the page does not offer them (#1575)
 */
final class PersonalCommunities
{
    public const string NO_MODERATORS = 'A personal community has no moderators';

    public const string NO_DIRECT_MESSAGES = 'A personal community has no direct messages';

    public const string NO_ACCESS_GROUPS = 'A personal community has no access groups';

    public const string NO_MEMBER_TAGS = 'A personal community has no member tags';

    public const string NO_JOINS = 'Nobody joins a personal community';

    /**
     * A validation error on `community`, after the check of the right of the person and before the first write
     *
     * @throws ValidationException
     */
    public static function refuse(Community $community, string $message): void
    {
        if ($community->visibility === KnowiiCommunityVisibility::Personal) {
            throw ValidationException::withMessages(['community' => $message]);
        }
    }
}
