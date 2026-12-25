<?php

namespace App\Support;

/**
 * A short plain-text excerpt of a Markdown or HTML text: no HTML, no Markdown signs, one line.
 */
final class Excerpt
{
    public static function of(string $text, int $length): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);
        $text = (string) preg_replace(['/!?\[([^\]]*)\]\([^)]*\)/', '/[*_`>#~\[\]]+/', '/\s+/u'], ['$1', '', ' '], $text);

        return self::cut(trim($text), $length);
    }

    /**
     * A plain text of $length characters at most, with "…" at the end when a part is left out
     */
    public static function cut(string $text, int $length): string
    {
        return mb_strlen($text) > $length
            ? rtrim(mb_substr($text, 0, $length - 1)).'…'
            : $text;
    }
}
