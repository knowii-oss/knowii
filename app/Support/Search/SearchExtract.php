<?php

namespace App\Support\Search;

/**
 * The part of a text around the words of a question (#123, ADR 0099; design, section 6): plain text in parts, never HTML. The parts that
 * match have `match`, and the application shows them bold.
 *
 * It reads the text of one item that the reader can open, with the rules of SearchText, and nothing else. It counts in signs as a person
 * sees them (a letter with its accents, an emoji with its joiners), so a cut is never inside one.
 *
 * @phpstan-type Parts list<array{text: string, match: bool}>
 * @phpstan-type Asked list<non-empty-list<array{word: string, isStart: bool, step: int}>>
 */
final class SearchExtract
{
    /**
     * The signs of an extract at most, without the "…" at its ends
     */
    public const int LENGTH = 240;

    /**
     * The signs before the first word that matches. A wide sign counts as two
     */
    private const int BEFORE = 60;

    /**
     * The same, when the text ends soon after this word. The page shows three lines on a phone, about 120 signs: the word is in them
     */
    private const int MOST_BEFORE = 100;

    /**
     * A sign with the room of two letters: Chinese, Japanese, Korean, an emoji
     */
    private const string WIDE = '/^[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\x{3000}-\x{303F}\x{FF01}-\x{FF60}\x{1F000}-\x{1FAFF}]/u';

    /**
     * The signs of a text that are read at once, from its start to the first piece with a match
     */
    private const int PIECE = 1000;

    /**
     * The matches of a piece that are compared, to start at the place with the most different words of the question
     */
    private const int PLACES = 50;

    /**
     * A sign of more bytes is no letter and no emoji, but a pile of marks: it is left out
     */
    private const int MAX_SIGN = 64;

    /**
     * The short words beside an apostrophe, which a word written in parts leaves out: "l'e-mail" is "email" (SearchText::read)
     */
    private const string SHORT_WORDS = "/(?<![\\p{L}\\p{N}\\p{M}])(?:qu|[cdjlmnst])'|'(?:re|ll|ve|[dmst])(?![\\p{L}\\p{N}\\p{M}])/u";

    /**
     * The folded signs that are known: a text has few different ones
     *
     * @var array<string, string>
     */
    private static array $folded = [];

    /**
     * The text of an item around the first words that match. When none matches (they are in the title), its start
     *
     * @param  Asked  $asked  SearchText::parts()
     * @return Parts
     */
    public static function ofHtml(string $html, array $asked): array
    {
        $text = self::clean(SearchText::ofHtml($html));
        $pattern = self::pattern($asked);
        $first = null;
        $at = 0;
        // The signs before a piece, for the start of its extract, and the ones after it, for its last matches
        $before = '';
        do {
            preg_match('/\G(\X{0,'.(self::PIECE - self::BEFORE).'})(\X{0,'.self::BEFORE.'})(\X{0,'.self::LENGTH.'})/u', $text, $read, 0, $at);
            [$all, $piece, $end] = [$read[0] ?? '', ($read[1] ?? '').($read[2] ?? ''), $read[2] ?? ''];
            $isStart = $at === 0;
            $isEnd = $at + strlen($all) >= strlen($text) || $piece === '';
            $first ??= $all;
            if (self::canMatch($before.$all, $pattern)) {
                $lead = self::signs($before);
                $signs = [...$lead, ...self::signs($all)];
                $from = count($lead);
                $to = $isEnd ? count($signs) : $from + self::PIECE;
                // The first sign before a piece can be inside a word: this word is not known
                $found = array_values(array_filter(self::find($signs, $asked), static fn (array $one): bool => $isStart || $one['from'] > 0));
                $here = array_values(array_filter($found, static fn (array $one): bool => $one['from'] >= $from && $one['from'] < $to));
                if ($here !== []) {
                    return self::around($signs, self::best($here), $found, $isStart, $isEnd);
                }
            }
            $at += strlen($piece);
            $before = $end;
        } while (! $isEnd);

        return self::around(self::signs($first), 0, [], true, strlen($first) === strlen($text));
    }

    /**
     * The start of a text, with the words that match in it: the short way for a search whose time ends. It does not look for the first match
     *
     * @param  Asked  $asked
     * @return Parts
     */
    public static function ofStart(string $html, array $asked): array
    {
        $text = self::clean(SearchText::ofHtml($html));
        preg_match('/\A\X{0,'.(self::LENGTH + 1).'}/u', $text, $read);
        $start = $read[0] ?? '';
        $signs = self::signs($start);

        return self::around($signs, 0, self::find($signs, $asked), true, strlen($start) === strlen($text));
    }

    /**
     * A whole title, with the words that match
     *
     * @param  Asked  $asked
     * @return Parts
     */
    public static function ofTitle(string $title, array $asked): array
    {
        $signs = self::signs(self::clean($title));

        return self::parts($signs, 0, count($signs), self::find($signs, $asked));
    }

    /**
     * One line of text: each space, new line and control sign is one space
     */
    private static function clean(string $text): string
    {
        return trim(preg_replace('/[\s\p{Cc}]+/u', ' ', mb_scrub($text, 'UTF-8')) ?? '');
    }

    /**
     * @return list<string>
     */
    private static function signs(string $text): array
    {
        preg_match_all('/\X/u', $text, $found);

        return array_map(static fn (string $sign): string => strlen($sign) > self::MAX_SIGN ? '' : $sign, $found[0]);
    }

    /**
     * What a piece must hold to have a match, on its text without capitals and accents. It only saves the time to look closer at a piece of a
     * long text: each match has it, and not each text that has it is a match
     *
     * @param  Asked  $asked
     */
    private static function pattern(array $asked): string
    {
        $parts = [];
        foreach ($asked as $words) {
            $isPlain = array_all($words, static fn (array $one): bool => $one['step'] < 2 && preg_match('/^[a-z0-9]+$/', $one['word']) === 1);
            // A word of other scripts can start inside a run of signs, so the first one of them is enough here
            $parts[] = $isPlain ? '(?<![a-z0-9])'.implode('[^a-z0-9]*', array_column($words, 'word')) : preg_quote($words[0]['word'], '~');
        }

        return '~'.implode('|', $parts).'~u';
    }

    /**
     * Also for a word that the text writes in parts ("e-mail"), and for an emoji of another color
     */
    private static function canMatch(string $text, string $pattern): bool
    {
        $folded = SearchText::fold($text);

        return preg_match($pattern, $folded) === 1
            || preg_match($pattern, preg_replace([self::SHORT_WORDS, "/[-'\x{FE0F}\x{1F3FB}-\x{1F3FF}]+/u"], '', $folded) ?? '') === 1;
    }

    /**
     * The places of the signs that match, from the first one on: `from` and `to` in signs, and which part of the question it is
     *
     * @param  list<string>  $signs
     * @param  Asked  $asked
     * @return list<array{from: int, to: int, part: int}>
     */
    private static function find(array $signs, array $asked): array
    {
        $folded = '';
        // The sign of each byte of the folded text
        $signAt = [];
        foreach ($signs as $number => $sign) {
            $small = self::$folded[$sign] ??= SearchText::fold($sign);
            $folded .= $small;
            for ($i = strlen($small); $i > 0; $i--) {
                $signAt[] = $number;
            }
        }
        if (count(self::$folded) > 5000) {
            self::$folded = [];
        }

        $places = [];
        foreach (SearchText::read($folded) as $one) {
            $places[$one['place']][] = $one;
        }

        $found = [];
        foreach ($places as $place => $words) {
            foreach ($words as $word) {
                foreach ($asked as $part => $wanted) {
                    $to = self::matches($word, $place, $wanted, $places);
                    if ($to !== null) {
                        $found[] = ['from' => $signAt[$word['at']], 'to' => $signAt[$to - 1] + 1, 'part' => $part];
                    }
                }
            }
        }
        usort($found, static fn (array $a, array $b): int => [$a['from'], $a['to']] <=> [$b['from'], $b['to']]);

        return $found;
    }

    /**
     * The end of a part of the question that starts with this word, as the database compares it: the other words are at their distance
     *
     * @param  array{word: string, place: int, as: string, at: int, to: int}  $first
     * @param  non-empty-list<array{word: string, isStart: bool, step: int}>  $wanted
     * @param  array<int, list<array{word: string, place: int, as: string, at: int, to: int}>>  $places
     */
    private static function matches(array $first, int $place, array $wanted, array $places): ?int
    {
        $to = null;
        foreach ($wanted as $number => $one) {
            $place += $number === 0 ? 0 : $one['step'];
            $to = null;
            foreach ($number === 0 ? [$first] : $places[$place] ?? [] as $word) {
                if ($one['isStart'] ? str_starts_with($word['word'], $one['word']) : $word['word'] === $one['word']) {
                    $to = max($to ?? 0, $word['to']);
                }
            }
            if ($to === null) {
                return null;
            }
        }

        return $to;
    }

    /**
     * The match with the most different words of the question after it; the first one of them
     *
     * @param  non-empty-list<array{from: int, to: int, part: int}>  $found
     */
    private static function best(array $found): int
    {
        $best = $found[0]['from'];
        $most = 0;
        foreach (array_slice($found, 0, self::PLACES) as $number => $start) {
            $parts = [];
            for ($i = $number; isset($found[$i]) && $found[$i]['to'] <= $start['from'] + self::LENGTH - self::BEFORE; $i++) {
                $parts[$found[$i]['part']] = true;
            }
            if (count($parts) > $most) {
                $most = count($parts);
                $best = $start['from'];
            }
        }

        return $best;
    }

    /**
     * The signs around a place, from the start of a word to the end of one when there is a space, with "…" where the text goes on
     *
     * @param  list<string>  $signs
     * @param  list<array{from: int, to: int, part: int}>  $found
     * @return Parts
     */
    private static function around(array $signs, int $place, array $found, bool $isStart, bool $isEnd): array
    {
        $from = self::before($signs, $place, self::BEFORE);
        if ($isEnd) {
            // The text ends soon after the match: some of the room that is left shows more of what comes before it
            $from = min($from, max(0, count($signs) - self::LENGTH, self::before($signs, $place, self::MOST_BEFORE)));
        }
        if ($from > 0 || ! $isStart) {
            $space = array_search(' ', array_slice($signs, $from, $place - $from), true);
            $from += $space === false ? 0 : $space + 1;
        }
        $to = min(count($signs), $from + self::LENGTH);
        $isCut = $to < count($signs) || ! $isEnd;
        if ($to < count($signs) && $signs[$to] !== ' ') {
            for ($i = $to - 1; $i > $place + self::BEFORE; $i--) {
                if ($signs[$i] === ' ') {
                    $to = $i;
                    break;
                }
            }
        }
        $parts = self::parts($signs, $from, $to, $found);
        if ($from > 0 || ! $isStart) {
            $parts = self::join([['text' => '…', 'match' => false], ...$parts]);
        }

        return $isCut ? self::join([...$parts, ['text' => '…', 'match' => false]]) : $parts;
    }

    /**
     * The first sign of this much room before a place
     *
     * @param  list<string>  $signs
     */
    private static function before(array $signs, int $place, int $room): int
    {
        for ($from = $place; $from > 0; $from--) {
            $room -= preg_match(self::WIDE, $signs[$from - 1]) === 1 ? 2 : 1;
            if ($room < 0) {
                break;
            }
        }

        return $from;
    }

    /**
     * @param  list<string>  $signs
     * @param  list<array{from: int, to: int, part: int}>  $found
     * @return Parts
     */
    private static function parts(array $signs, int $from, int $to, array $found): array
    {
        $parts = [];
        $at = $from;
        foreach ($found as $one) {
            // Two matches can share signs: the pairs of a text without spaces
            $start = max($at, $one['from']);
            $end = min($to, $one['to']);
            if ($end <= $start) {
                continue;
            }
            $parts[] = ['text' => implode('', array_slice($signs, $at, $start - $at)), 'match' => false];
            $parts[] = ['text' => implode('', array_slice($signs, $start, $end - $start)), 'match' => true];
            $at = $end;
        }
        $parts[] = ['text' => implode('', array_slice($signs, $at, max(0, $to - $at))), 'match' => false];

        return self::join($parts);
    }

    /**
     * No empty part, and no two parts of the same kind side by side
     *
     * @param  Parts  $parts
     * @return Parts
     */
    private static function join(array $parts): array
    {
        $joined = [];
        foreach ($parts as $part) {
            $last = count($joined) - 1;
            if ($part['text'] === '') {
                continue;
            }
            if ($last >= 0 && $joined[$last]['match'] === $part['match']) {
                $joined[$last] = ['text' => $joined[$last]['text'].$part['text'], 'match' => $part['match']];
            } else {
                $joined[] = $part;
            }
        }

        return $joined;
    }
}
