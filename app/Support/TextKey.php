<?php

namespace App\Support;

use App\Contracts\Comments\HoldsComments;
use App\Exceptions\ConflictException;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use ReflectionParameter;
use Visus\Cuid2\Cuid2;

/**
 * The key of a text that a person sends (ADR 0109, #1981): a second try has the same key, and the text is saved once.
 *
 * A controller that saves a new text takes a `TextKey` as a parameter, which also puts the header in the OpenAPI document, and gives it
 * to its action. The action asks `first()` in the transaction that saves the text, before its first write. The line of the key is stored
 * with the text or not at all: a try that failed leaves nothing. A second try that comes while the first one runs waits here for its end.
 *
 * A line holds no text: a code of the key, a code of the text and the cuid of what was saved. It belongs to one account.
 */
final readonly class TextKey
{
    public const string HEADER = 'Idempotency-Key';

    public const int HOURS = 24;

    public const int MAX_LENGTH = 255;

    /**
     * The first text is there, and this one has other words
     */
    public const string OTHER_TEXT_MESSAGE = 'Your first text is already saved, and this one is not. Edit the saved one, or send this one again to add it too.';

    public const string GONE_MESSAGE = 'Your first text was saved, and it is not here any more. Send this one again to add it.';

    /**
     * @param  ?string  $key  Null: the request has no key, and each try is a new text
     * @param  ?string  $cuid  The cuid of the item that the text becomes
     */
    private function __construct(private ?string $key, public ?string $cuid) {}

    /**
     * @throws ValidationException
     */
    public static function of(Request $request): self
    {
        $key = $request->headers->get(self::HEADER);
        if ($key === null) {
            return new self(null, null);
        }
        if (preg_match('/^[\x21-\x7E]{1,'.self::MAX_LENGTH.'}$/D', $key) !== 1) {
            throw ValidationException::withMessages([self::HEADER => 'The key has 1 to '.self::MAX_LENGTH.' letters, digits or signs, without a space']);
        }

        return new self(self::code('key', $key), (new Cuid2(24))->toString());
    }

    /**
     * What the first try of this text saved, as it is now. Null: this is the first try, and its item takes `cuid`.
     *
     * The caller asked for the right to write before, so a second try has the rules of a first one.
     *
     * @template T of Model
     *
     * @param  Model|HoldsComments  $place  Where the text goes
     * @param  Builder<T>|Relation<T, covariant Model, *>  $there  The items of this place that the person can read
     * @param  array<array-key, array<array-key, string>|bool|string|null>  $text  The input after its validation
     * @param  ?Closure(T): ?string  $named  The cuid that the refusal gives. Null: the one of the item
     * @return ?T
     *
     * @throws ConflictException The key belongs to another text, or its item is gone
     */
    public function first(User $user, Model|HoldsComments $place, Builder|Relation $there, array $text, ?Closure $named = null): ?Model
    {
        if ($this->key === null) {
            return null;
        }
        $code = self::code('text', json_encode([$there->getModel()::class, $place::class, $place->getKey(), $text], JSON_THROW_ON_ERROR));
        // One statement, which waits for another try with this key. A key whose day is over starts again
        $isFirst = DB::affectingStatement(
            'insert into sent_texts (user_id, key, text, item_cuid, created_at) values (?, ?, ?, ?, ?)
            on conflict (user_id, key) do update set text = excluded.text, item_cuid = excluded.item_cuid, created_at = excluded.created_at
            where sent_texts.created_at <= ?',
            [$user->id, $this->key, $code, $this->cuid, now(), now()->subHours(self::HOURS)],
        ) === 1;
        if ($isFirst) {
            return null;
        }

        /** @var object{text: string, item_cuid: string} $line The statement above holds it until the end of the transaction */
        $line = DB::table('sent_texts')->where('user_id', $user->id)->where('key', $this->key)->sole(['text', 'item_cuid']);
        /** @var ?T $item */
        $item = $there->where('cuid', $line->item_cuid)->first();
        // A delete can leave a marker without its text
        $isThere = $item !== null && ($item->getAttributes()['deleted_at'] ?? null) === null;
        if (! $isThere) {
            throw new ConflictException(self::GONE_MESSAGE);
        }
        if (! hash_equals($line->text, $code)) {
            throw new ConflictException(self::OTHER_TEXT_MESSAGE, metadata: ['saved_cuid' => $named === null ? $line->item_cuid : $named($item)]);
        }

        return $item;
    }

    /**
     * Whether an action of a controller takes the key of a text
     *
     * @param  array<array-key, ReflectionParameter>  $parameters
     */
    public static function isAmong(array $parameters): bool
    {
        return array_any($parameters, static fn (ReflectionParameter $one): bool => (string) $one->getType() === self::class);
    }

    private static function code(string $of, string $value): string
    {
        return hash_hmac('sha256', "sent-text:{$of}:{$value}", config()->string('app.key'));
    }
}
