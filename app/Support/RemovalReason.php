<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiModerationGround;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;

/**
 * Why a person of the team removes content or a member (#1394, decisions 15 and 19 of the reports design): the rule, and
 * the note that the removed person reads in their statement. It holds the rules of the fields `ground` and `note` for the
 * decision in the queue, the direct delete and the removal of a member.
 */
final readonly class RemovalReason
{
    public const string CHOOSE_RULE_MESSAGE = 'Choose the rule that it breaks.';

    public const string NOTE_MESSAGE = 'Name the law or the rule, and say why.';

    public const string MEMBER_NOTE_MESSAGE = 'Say what they wrote, or what in their profile breaks the rule. They read this note.';

    public const string NO_REASON_MESSAGE = 'A rule and a note go with the removal of what another person wrote.';

    public function __construct(
        public KnowiiModerationGround $ground,
        public ?string $note,
    ) {}

    /**
     * @return array<string, list<string|\Stringable>>
     */
    public static function rules(): array
    {
        return [
            'ground' => ['nullable', 'string', Rule::enum(KnowiiModerationGround::class)],
            'note' => ['nullable', 'string', 'max:'.Constants::MODERATION_NOTE_MAX_LENGTH],
        ];
    }

    /**
     * A removal names its rule. The note is required for "Illegal content" and "A rule of this community".
     */
    public static function check(ValidatorInstance $validator, ?KnowiiModerationGround $ground, ?string $note): void
    {
        if ($ground === null) {
            $validator->errors()->add('ground', self::CHOOSE_RULE_MESSAGE);
        } elseif ($ground->needsNote() && $note === null) {
            $validator->errors()->add('note', self::NOTE_MESSAGE);
        }
    }

    /**
     * The reason of a direct delete. The content of another person needs one; any other delete (one's own content, a marker,
     * content without an author) takes none, because nobody reads it.
     *
     * @param  array<mixed>  $input
     *
     * @throws ValidationException
     */
    public static function forContent(array $input, bool $ofAnotherPerson): ?self
    {
        return self::validated($input, static function (ValidatorInstance $validator, ?KnowiiModerationGround $ground, ?string $note) use ($ofAnotherPerson): void {
            if ($ofAnotherPerson) {
                self::check($validator, $ground, $note);

                return;
            }
            foreach (['ground' => $ground, 'note' => $note] as $field => $value) {
                if ($value !== null) {
                    $validator->errors()->add($field, self::NO_REASON_MESSAGE);
                }
            }
        });
    }

    /**
     * The reason of the removal of a member because of what they wrote or of their profile, or null for a removal for another
     * reason (no rule). The removal names no item, so the note is always required: it is where the person reads the facts.
     *
     * @param  array<mixed>  $input
     *
     * @throws ValidationException
     */
    public static function forMember(array $input): ?self
    {
        return self::validated($input, static function (ValidatorInstance $validator, ?KnowiiModerationGround $ground, ?string $note): void {
            if ($ground === null && $note !== null) {
                $validator->errors()->add('ground', 'Choose the rule that they broke, or leave the note out.');
            }
            if ($ground !== null && $note === null) {
                $validator->errors()->add('note', self::MEMBER_NOTE_MESSAGE);
            }
        });
    }

    /**
     * @param  array<mixed>  $input
     * @param  callable(ValidatorInstance, ?KnowiiModerationGround, ?string): void  $check
     */
    private static function validated(array $input, callable $check): ?self
    {
        PlainText::clean($input, [], ['note']);
        $validator = Validator::make($input, self::rules());
        $validator->after(static function (ValidatorInstance $validator) use ($input, $check): void {
            if ($validator->errors()->isEmpty()) {
                $check($validator, self::groundOf($input), self::noteOf($input));
            }
        });
        $validator->validate();
        $ground = self::groundOf($input);

        return $ground !== null ? new self($ground, self::noteOf($input)) : null;
    }

    /**
     * @param  array<mixed>  $input
     */
    private static function groundOf(array $input): ?KnowiiModerationGround
    {
        $ground = $input['ground'] ?? null;

        return is_string($ground) ? KnowiiModerationGround::tryFrom($ground) : null;
    }

    /**
     * @param  array<mixed>  $input
     */
    private static function noteOf(array $input): ?string
    {
        $note = $input['note'] ?? null;

        return is_string($note) && $note !== '' ? $note : null;
    }
}
