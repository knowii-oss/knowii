<?php

namespace App\Actions\Spaces;

use App\Constants;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Community;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validation rules shared by the space actions. WARNING: aligned with space.schema.ts (libs/common).
 */
final class SpaceInputRules
{
    public const string PERSONAL_COMMUNITY_MESSAGE = 'A personal community has no public space';

    // The words of the framework name the field, not what to do
    public const array MESSAGES = ['space_group_cuid.required_if' => 'Choose the space group of a space for access groups'];

    /**
     * @return array<string, list<string|object>>
     */
    public static function editable(bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return [
            'name' => [$presence, 'string', 'min:'.Constants::MIN_LENGTH_SPACE_NAME, 'max:'.Constants::MAX_LENGTH_SPACE_NAME],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_SPACE_DESCRIPTION],
            // One emoji (possibly with modifiers), not text
            'emoji' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_SPACE_EMOJI, 'not_regex:/[\p{L}\p{N}<>]/u'],
            'visibility' => [$presence, Rule::enum(KnowiiSpaceVisibility::class)],
            'posting_policy' => [$presence, Rule::enum(KnowiiSpacePostingPolicy::class)],
            'space_group_cuid' => [$presence, 'string'],
            // The access groups of a "groups" space (#1241): cuids of groups of the community
            'access_groups' => ['sometimes', 'array', 'max:20'],
            'access_groups.*' => ['string'],
            // Link spaces only (#1294, ADR 0026): the page outside Knowii that the navigation opens
            'url' => ['sometimes', 'string', Constants::RULE_WEB_ADDRESS, 'max:'.Constants::MAX_LENGTH_SPACE_URL],
            // A course and a pages space only (#1440, ADR 0097): whether people comment on the lessons or the pages
            'comments_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, list<string|object>>
     */
    public static function create(): array
    {
        return [
            ...self::editable(true),
            'type' => ['required', Rule::enum(KnowiiSpaceType::class)],
            // Without it, CreateSpace takes the first group of the navigation (#1575). Never for a space with access groups: the
            // groups of its space group open it too (ADR 0041), so the person chooses it
            'space_group_cuid' => ['required_if:visibility,'.KnowiiSpaceVisibility::Groups->value, 'string'],
            // A link space holds no content: nobody posts in it, its posting policy is the default
            'posting_policy' => ['required_unless:type,'.KnowiiSpaceType::Link->value, Rule::enum(KnowiiSpacePostingPolicy::class)],
            'url' => ['required_if:type,'.KnowiiSpaceType::Link->value, 'prohibited_unless:type,'.KnowiiSpaceType::Link->value, 'string', Constants::RULE_WEB_ADDRESS, 'max:'.Constants::MAX_LENGTH_SPACE_URL],
        ];
    }

    /**
     * Only a course and a pages space have the switch of the comments (#1440). The other types keep their own rules
     *
     * @param  array<string, array<array-key, string>|bool|int|string|null>  $input  the validated fields
     *
     * @throws ValidationException
     */
    public static function refuseCommentsOfOtherTypes(KnowiiSpaceType $type, array $input): void
    {
        if (array_key_exists('comments_enabled', $input) && ! $type->holdsPages()) {
            throw ValidationException::withMessages(['comments_enabled' => 'Only a course and a pages space have this choice']);
        }
    }

    /**
     * A space of a personal community is never public: a personal community is the place of one person and has no
     * public page (PublicCommunity, ADR 0044). Called by the create and the update of a space, after the validation,
     * with the visibility of the request (null: the request does not change it).
     *
     * @throws ValidationException
     */
    public static function refusePublicInPersonalCommunity(Community $community, ?string $visibility): void
    {
        if ($visibility === KnowiiSpaceVisibility::Public->value && $community->visibility === KnowiiCommunityVisibility::Personal) {
            throw ValidationException::withMessages(['visibility' => self::PERSONAL_COMMUNITY_MESSAGE]);
        }
    }
}
