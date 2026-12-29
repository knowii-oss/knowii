<?php

namespace App\Support\Plans;

/**
 * Where a JSON text stops being JSON, for the person who wrote it: PHP says that there is a mistake, and not where. It reads the
 * signs one after the other and stops at the first one that cannot be there. PHP decides whether the text is right.
 */
final class JsonMistake
{
    private const string STRING = '"(?:[^"\\\\\x00-\x1F]|\\\\(?:["\\\\\/bfnrt]|u[0-9a-fA-F]{4}))*+"';

    private const string OTHER_VALUE = '(?:-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?|true|false|null)(?![\w.])';

    /**
     * "line 12, column 5"
     *
     * @param  int  $mistake  The code of PHP: a sign that is no UTF-8 is a mistake of its own
     */
    public static function place(string $json, int $mistake = JSON_ERROR_SYNTAX): string
    {
        // Where the text and the one without its wrong signs are not the same any more
        $before = substr($json, 0, $mistake === JSON_ERROR_UTF8 ? strspn($json ^ mb_scrub($json, 'UTF-8'), "\0") : self::offset($json));
        $line = substr_count($before, "\n") + 1;
        $start = strrpos($before, "\n");

        return "line {$line}, column ".(mb_strlen(mb_scrub($start === false ? $before : substr($before, $start + 1), 'UTF-8')) + 1);
    }

    private static function offset(string $json): int
    {
        // What can come: a value, a name, the colon after a name, or a comma or an end after a value
        $next = 'value';
        /** @var list<string> $open The brackets that are open */
        $open = [];
        $first = false;
        $offset = 0;

        while (true) {
            $offset += strspn($json, " \t\r\n", $offset);
            $sign = $json[$offset] ?? '';
            $ends = $open !== [] && $sign === ($open[array_key_last($open)] === '{' ? '}' : ']');

            if ($ends && ($next === 'after' || $first)) {
                array_pop($open);
                [$next, $first] = ['after', false];
                $offset++;
            } elseif ($next === 'after') {
                if ($sign !== ',' || $open === []) {
                    return $offset;
                }
                $next = $open[array_key_last($open)] === '{' ? 'name' : 'value';
                $offset++;
            } elseif ($next === 'colon') {
                if ($sign !== ':') {
                    return $offset;
                }
                $next = 'value';
                $offset++;
            } elseif ($next === 'value' && ($sign === '{' || $sign === '[')) {
                $open[] = $sign;
                [$next, $first] = [$sign === '{' ? 'name' : 'value', true];
                $offset++;
            } else {
                $expected = $next === 'name' ? self::STRING : self::STRING.'|'.self::OTHER_VALUE;
                if (preg_match('/\G(?:'.$expected.')/', $json, $match, 0, $offset) !== 1) {
                    return $offset;
                }
                [$next, $first] = [$next === 'name' ? 'colon' : 'after', false];
                $offset += strlen($match[0]);
            }
        }
    }
}
