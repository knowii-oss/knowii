<?php

namespace App\Casts;

use App\Support\Files\TextAddresses;
use Illuminate\Contracts\Database\Eloquent\CastsInboundAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A text of a member that can show stored images (#1945, ADR 0098): it is stored with the address of the instance, whoever writes
 * it. Every column of Markdown has it; its HTML gets the same from App\Support\Markdown.
 */
final class TextWithAddresses implements CastsInboundAttributes
{
    /**
     * @param  string|null  $value
     */
    public function set(Model $model, string $key, $value, array $attributes): ?string
    {
        return is_string($value) ? TextAddresses::renew($value) : null;
    }
}
