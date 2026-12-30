<?php

namespace App\Support\Search;

use Closure;
use Generator;
use Normalizer;

/**
 * The words of a text and of a question (#123, ADR 0099): the one place that makes them, with the same rules for every
 * language. A text says no language, and one text can have two, so PostgreSQL gets the words as they are, without a dictionary
 * (`::tsvector`, `::tsquery`). The rules and their examples are in documentation/design/search/design.md, section 4.
 *
 * A word holds letters, digits and marks, an emoji, or a `+` or `#` at its end (C++, C#): never a quote, a backslash or a sign that
 * PostgreSQL reads as a command.
 */
final class SearchText
{
    /**
     * The number of these rules. A change of a rule that changes a stored word adds 1: `search:build` then writes the words again
     */
    public const int VERSION = 1;

    public const int MAX_QUESTION = 100;

    public const int MAX_QUESTION_WORDS = 10;

    /**
     * The signs of a text that count: twice the longest text that a member can write. The rest of a very long text is not read. One sign
     * can become many small letters (U+3316 is six), so the limit holds before and after this change: it is what the words of one text can
     * take in the memory of the server
     */
    public const int MAX_SIGNS = 100_000;

    /**
     * The signs of a word that count
     */
    private const int MAX_WORD = 64;

    /**
     * A chain of words with hyphens is also one word up to this number of parts: "e-mail", not "a-b-c-d-e-f"
     */
    private const int MAX_JOINED_PARTS = 5;

    /**
     * PostgreSQL keeps fewer than 256 places for one word (and counts a place after 16,383 as 16,383): it gets no more than these
     */
    private const int MAX_PLACES = 255;

    /**
     * The accents and the vowel signs that do not count: Latin, Greek and Cyrillic, Hebrew, Arabic; and the soft hyphen
     */
    private const string MARKS = '/[\x{00AD}\x{0300}-\x{036F}\x{0591}-\x{05BD}\x{05BF}\x{05C1}\x{05C2}\x{05C4}\x{05C5}\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{0640}]+/u';

    /**
     * The other forms of the apostrophe. The accent of a keyboard goes first: Unicode takes it for a space with an accent
     */
    private const array APOSTROPHES = ['´' => "'", '`' => "'", 'ʻ' => "'", '‘' => "'", '’' => "'", 'ʼ' => "'"];

    /**
     * The letters that have no separate accent in Unicode, and the hyphen of Unicode
     */
    private const array LETTERS = ['ø' => 'o', 'ł' => 'l', 'đ' => 'd', 'ð' => 'd', 'þ' => 'th', 'æ' => 'ae', 'œ' => 'oe', 'ı' => 'i', 'ħ' => 'h', 'ß' => 'ss', '‐' => '-'];

    /**
     * The scripts that put no space between two words
     */
    private const string NO_SPACES = '\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}ー';

    /**
     * A flag, an emoji with its joiners, or a run of letters and digits, with ++ or # at the end
     */
    private const string WORD = '/(?<emoji>[\x{1F1E6}-\x{1F1FF}]{2}|(?![0-9#*©®™])\p{Extended_Pictographic}(?:[\x{FE0F}\x{1F3FB}-\x{1F3FF}]|\x{200D}\p{Extended_Pictographic})*+)|[\p{L}\p{N}\p{M}]+(?:\+\+|#(?![\p{L}\p{N}]))?/u';

    /**
     * The form and the color of the skin of an emoji: they do not count
     */
    private const string EMOJI_FORMS = '/[\x{FE0F}\x{1F3FB}-\x{1F3FF}]+/u';

    /**
     * The short words beside an apostrophe, which nobody asks for: l'idée and qu'il before it, it's and we're after it
     */
    private const array BEFORE_APOSTROPHE = ['l', 'd', 'j', 'm', 't', 's', 'n', 'c', 'qu'];

    private const array AFTER_APOSTROPHE = ['s', 't', 'd', 'm', 're', 'll', 've'];

    /**
     * The attributes of a mark of HTML: a value in quotes can hold a `>`
     */
    private const string ATTRIBUTES = '(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+';

    /**
     * The marks that end a line or a cell, and a picture: the words on their two sides are two words
     */
    private const string BREAKS = 'p|h[1-6]|li|ul|ol|dl|dt|dd|td|th|tr|table|caption|thead|tbody|tfoot|pre|blockquote|div|figure|figcaption|details|summary|section|br|hr|img|iframe|video|audio|input';

    /**
     * The text that a reader reads: the words of the stored HTML with its code, without the address of a link and the description
     * of a picture. A mark inside a word does not end it: "week<b>ly</b>" is one word
     */
    public static function ofHtml(string $html): string
    {
        $text = preg_replace(['~</?(?:'.self::BREAKS.')\b'.self::ATTRIBUTES.'>~i', '~</?[a-z!]'.self::ATTRIBUTES.'>~i'], [' ', ''], $html) ?? '';

        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
    }

    /**
     * A text without its capitals and its accents: "Søren" and "Straße" are "soren" and "strasse"
     */
    public static function fold(string $text): string
    {
        $text = self::normalize(strtr(mb_substr(mb_scrub($text, 'UTF-8'), 0, self::MAX_SIGNS), self::APOSTROPHES), Normalizer::FORM_KD);
        $text = mb_convert_case(preg_replace(self::MARKS, '', $text) ?? '', MB_CASE_FOLD, 'UTF-8');

        return mb_substr(self::normalize(strtr($text, self::LETTERS), Normalizer::FORM_C), 0, self::MAX_SIGNS);
    }

    private static function normalize(string $text, int $form): string
    {
        $normalized = Normalizer::normalize($text, $form);

        return is_string($normalized) ? $normalized : '';
    }

    /**
     * The value of a `tsvector` for a title and the HTML of its text: each word with its places, and each word of the title once
     * more, with `^` before it
     */
    public static function vector(string $title, string $html): string
    {
        $titleWords = self::words($title);
        $lexemes = self::lexemes([$titleWords, self::read(self::fold(self::ofHtml($html)))]);
        foreach (array_unique(array_column($titleWords, 'word')) as $word) {
            $lexemes[] = "'^{$word}'";
        }

        return implode(' ', $lexemes);
    }

    /**
     * The value of a `tsvector` for a person (`users.name_words`): the words of the username and of the name
     */
    public static function nameVector(string $username, string $name): string
    {
        return implode(' ', self::lexemes([self::words($username, true), self::words($name, true)]));
    }

    /**
     * What a person types in a list of names, as the text of a `tsquery`: every word of it starts a word of the name or of the
     * username, in any order. It helps while a person types, so one letter is enough, an "s" at the end stays, the short word
     * beside an apostrophe counts ("d'angelo" is not "angelo"), and quotes mean nothing. Null: there is no word in it
     */
    public static function nameQuestion(string $question): ?string
    {
        $pieces = [];
        foreach (self::split(mb_substr(trim(mb_scrub($question, 'UTF-8')), 0, self::MAX_QUESTION)) as $piece) {
            $asked = self::piece(self::words($piece, true), static fn (string $word): string => "'{$word}':*");
            if ($asked !== null) {
                $pieces[] = $asked['wide'];
            }
        }

        return $pieces === [] ? null : implode('&', array_slice($pieces, 0, self::MAX_QUESTION_WORDS));
    }

    /**
     * A question, as the texts of three `tsquery`. `wide`: what a result must have. `exact`: the same, without a word that is only
     * the start of a longer one. `title`: the words of `wide` in the title, to ask together with `wide`. `isCut`: only the first
     * words count. Null: there is no word in it, so there is nothing to search
     *
     * @return array{wide: string, exact: string, title: string, isCut: bool}|null
     */
    public static function question(string $question): ?array
    {
        $question = trim(mb_scrub($question, 'UTF-8'));
        $isCut = mb_strlen($question) > self::MAX_QUESTION;
        $question = strtr(mb_substr($question, 0, self::MAX_QUESTION), ['“' => '"', '”' => '"', '„' => '"', '«' => '"', '»' => '"']);

        $asked = [];
        $left = self::MAX_QUESTION_WORDS;
        // Each second part is between two quotes. A quote that nobody closed goes to the end
        foreach (explode('"', $question) as $number => $part) {
            $isPhrase = $number % 2 === 1;
            foreach ($isPhrase ? [$part] : self::split($part) as $piece) {
                $words = self::words($piece);
                $count = count(array_filter($words, static fn (array $one): bool => $one['as'] === 'word'));
                if ($count > $left) {
                    $isCut = true;
                    $words = self::first($words, $left);
                }
                $left -= min($count, $left);
                $asked[] = self::piece($words, $isPhrase ? self::whole(...) : self::start(...), $isPhrase);
            }
        }
        $asked = array_filter($asked);

        return $asked === [] ? null : [
            'wide' => implode('&', array_column($asked, 'wide')),
            'exact' => implode('&', array_column($asked, 'exact')),
            'title' => implode('&', array_column($asked, 'title')),
            'isCut' => $isCut,
        ];
    }

    /**
     * What a question asks for, to show it in a text (SearchExtract): each part of `wide` is one word, or some words at fixed distances.
     * `isStart`: the word can go on. `step`: how far it is after the word before it
     *
     * @return list<non-empty-list<array{word: string, isStart: bool, step: int}>>
     */
    public static function parts(string $wide): array
    {
        preg_match_all("/'[^']+'(?::\\*)?(?:<\\d+>'[^']+'(?::\\*)?)*/", $wide, $found);
        $parts = [];
        foreach ($found[0] as $part) {
            preg_match_all("/(?:<(\\d+)>)?'([^']+)'(:\\*)?/", $part, $words, PREG_SET_ORDER);
            $parts[] = array_map(static fn (array $one): array => ['word' => $one[2], 'isStart' => isset($one[3]), 'step' => (int) $one[1]], $words);
        }

        /** @var list<non-empty-list<array{word: string, isStart: bool, step: int}>> */
        return $parts;
    }

    /**
     * The words of a text, for one that is short or a question
     *
     * @return list<array{word: string, place: int, as: 'word'|'short'|'joined'|'end', at: int, to: int}>
     */
    private static function words(string $text, bool $isName = false): array
    {
        return iterator_to_array(self::read(self::fold($text), $isName), false);
    }

    /**
     * The words of a text without capitals and accents (`fold()`), each with its place. `at` and `to`: its first byte in this text, and
     * the one after its last. They come one by one, so a long text never has all of them in the memory. `as`:
     * - `word`;
     * - `short`: a short word beside an apostrophe, which a question leaves out. A name has none: the "D" of "D'Angelo" is a part of
     *   the name;
     * - `joined`: the parts of "e-mail" as one word, at the first place and at the last place of them, so a phrase finds it on both
     *   sides;
     * - `end`: the last sign of a run without spaces, which starts no pair.
     *
     * @return Generator<int, array{word: string, place: int, as: 'word'|'short'|'joined'|'end', at: int, to: int}>
     */
    public static function read(string $folded, bool $isName = false): Generator
    {
        $place = 0;
        $before = '';
        $chain = [];
        foreach (self::tokens($folded) as ['text' => $text, 'isEmoji' => $isEmoji, 'tie' => $after, 'at' => $at, 'to' => $to]) {
            if ($isEmoji) {
                // An emoji of many parts has no end of its own, and PostgreSQL takes a word of 2,046 bytes at most
                yield self::word(mb_substr($text, 0, self::MAX_WORD), ++$place, 'word', $at, $to);
                $before = '';

                continue;
            }

            $isShort = ! $isName && (($after === "'" && in_array($text, self::BEFORE_APOSTROPHE, true)) || ($before === "'" && in_array($text, self::AFTER_APOSTROPHE, true)));
            if ($before === '') {
                $chain = [];
            }
            $start = $place + 1;
            foreach (self::signs($text) as [$word, $isEnd, $from, $length]) {
                yield self::word($word, ++$place, $isEnd ? 'end' : ($isShort ? 'short' : 'word'), $at + $from, $at + $from + $length);
            }
            if (! $isShort) {
                $chain[] = ['text' => $text, 'start' => $start, 'at' => $at];
            }
            if ($after === '' && count($chain) > 1 && count($chain) <= self::MAX_JOINED_PARTS) {
                $joined = mb_substr(implode('', array_column($chain, 'text')), 0, self::MAX_WORD);
                yield self::word($joined, $chain[0]['start'], 'joined', $chain[0]['at'], $to);
                yield self::word($joined, $place, 'joined', $chain[0]['at'], $to);
            }
            $before = $after;
        }
    }

    /**
     * @param  'word'|'short'|'joined'|'end'  $as
     * @return array{word: string, place: int, as: 'word'|'short'|'joined'|'end', at: int, to: int}
     */
    private static function word(string $word, int $place, string $as, int $at, int $to): array
    {
        return ['word' => $word, 'place' => $place, 'as' => $as, 'at' => $at, 'to' => $to];
    }

    /**
     * The runs of letters and the emoji of a folded text, one by one. `tie`: the hyphen or the apostrophe that holds a run to the next
     * one, or nothing
     *
     * @return Generator<int, array{text: string, isEmoji: bool, tie: ''|'-'|"'", at: int, to: int}>
     */
    private static function tokens(string $text): Generator
    {
        $match = self::tokenFrom($text, 0);
        while ($match !== null) {
            ['run' => $run, 'at' => $at, 'isEmoji' => $isEmoji] = $match;
            $end = $at + strlen($run);
            $next = self::tokenFrom($text, $end);
            $isBesideNext = ! $isEmoji && $next !== null && $next['at'] === $end + 1 && ! $next['isEmoji'];
            yield [
                'text' => $isEmoji ? (string) preg_replace(self::EMOJI_FORMS, '', $run) : $run,
                'isEmoji' => $isEmoji,
                'at' => $at,
                'to' => $end,
                'tie' => match (true) {
                    ! $isBesideNext => '',
                    $text[$end] === '-' => '-',
                    $text[$end] === "'" => "'",
                    default => '',
                },
            ];
            $match = $next;
        }
    }

    /**
     * @return array{run: string, at: int, isEmoji: bool}|null
     */
    private static function tokenFrom(string $text, int $offset): ?array
    {
        if (preg_match(self::WORD, $text, $match, PREG_OFFSET_CAPTURE, $offset) !== 1) {
            return null;
        }

        return ['run' => $match[0][0], 'at' => $match[0][1], 'isEmoji' => ($match['emoji'][0] ?? '') !== ''];
    }

    /**
     * The words of one run. A script without spaces is cut in pairs, and its last sign counts alone too: 知識管理 is 知識, 識管,
     * 管理 and 理. The second value says that a word is this last sign; then its first byte in the run, and its length
     *
     * @return Generator<int, array{string, bool, int, int}>
     */
    private static function signs(string $run): Generator
    {
        $at = 0;
        $parts = preg_split('/(['.self::NO_SPACES.']['.self::NO_SPACES.'\p{M}]*)/u', $run, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        foreach ($parts === false ? [] : $parts as $part) {
            if (! self::hasNoSpaces($part)) {
                yield [mb_substr($part, 0, self::MAX_WORD), false, $at, strlen($part)];
                $at += strlen($part);

                continue;
            }
            $signs = mb_str_split($part);
            $last = count($signs) - 1;
            foreach ($signs as $number => $sign) {
                $word = $sign.($signs[$number + 1] ?? '');
                yield [$word, $number === $last && $number > 0, $at, strlen($word)];
                $at += strlen($sign);
            }
        }
    }

    /**
     * The words with their places, as PostgreSQL reads them. The parts are one after the other with a free place between them, so a
     * phrase never goes from the title to the text
     *
     * @param  list<iterable<array{word: string, place: int, as: string, at: int, to: int}>>  $parts
     * @return list<string>
     */
    private static function lexemes(array $parts): array
    {
        $places = [];
        $shift = 0;
        foreach ($parts as $words) {
            $last = -1;
            foreach ($words as $one) {
                $last = max($last, $one['place']);
                // The database reads the first places only
                if (count($places[$one['word']] ?? []) <= self::MAX_PLACES) {
                    $places[$one['word']][] = $one['place'] + $shift;
                }
            }
            $shift += $last + 1;
        }

        $lexemes = [];
        foreach ($places as $word => $at) {
            $lexemes[] = "'{$word}':".implode(',', array_slice(array_unique($at), 0, self::MAX_PLACES));
        }

        return $lexemes;
    }

    /**
     * One piece of a question: its words side by side, or all of them as one word. Null: it has no word
     *
     * @param  list<array{word: string, place: int, as: string, at: int, to: int}>  $words
     * @param  Closure(string): string  $last  Writes the last word of the piece: whole, or as the start of a longer one
     * @param  bool  $isPhrase  Between quotes: every word counts, the short ones too
     * @return array{wide: string, exact: string, title: string}|null
     */
    private static function piece(array $words, Closure $last, bool $isPhrase = false): ?array
    {
        $as = static fn (string ...$kinds): array => array_values(array_filter($words, static fn (array $one): bool => in_array($one['as'], $kinds, true)));
        $parts = $isPhrase ? $as('word', 'short') : $as('word');
        if ($parts === []) {
            // Only a short word is there: "l'"
            $parts = $as('short');
        }
        if ($parts === []) {
            return null;
        }
        // All the parts as one word, only when it holds each of them: in "jean-paul.sartre", "jeanpaul" says nothing of "sartre"
        $joined = $isPhrase ? [] : $as('joined');
        $holdsAll = $joined !== [] && $joined[0]['place'] <= $parts[0]['place'] && $joined[1]['place'] >= $parts[count($parts) - 1]['place'];
        $joined = $holdsAll ? $joined[0]['word'] : null;

        return [
            'wide' => self::orJoined(self::sideBySide($parts, $last), $joined, $last),
            'exact' => self::orJoined(self::sideBySide($parts, self::whole(...)), $joined, self::whole(...)),
            'title' => self::inTitle(self::orJoined(self::sideBySide($parts, $last, false), $joined, $last)),
        ];
    }

    /**
     * The words one after the other, at the distance that they have in the question, or only all of them
     *
     * @param  non-empty-list<array{word: string, place: int, as: string, at: int, to: int}>  $words
     * @param  Closure(string): string  $last
     */
    private static function sideBySide(array $words, Closure $last, bool $withPlaces = true): string
    {
        $end = count($words) - 1;
        $query = '';
        foreach ($words as $number => $one) {
            if ($number > 0) {
                $query .= $withPlaces ? '<'.($one['place'] - $words[$number - 1]['place']).'>' : '&';
            }
            $query .= $number === $end ? $last($one['word']) : self::whole($one['word']);
        }

        return "({$query})";
    }

    /**
     * @param  Closure(string): string  $last
     */
    private static function orJoined(string $query, ?string $joined, Closure $last): string
    {
        return $joined === null ? $query : "({$query}|{$last($joined)})";
    }

    /**
     * The same words in the title: `vector()` writes each one with a `^` before it, and without a place
     */
    private static function inTitle(string $query): string
    {
        return (string) preg_replace("/'([^']+)'/", "'^$1'", $query);
    }

    /**
     * The first words of a piece that is too long. A word that joins them all would ask for the others too
     *
     * @param  list<array{word: string, place: int, as: 'word'|'short'|'joined'|'end', at: int, to: int}>  $words
     * @return list<array{word: string, place: int, as: 'word'|'short'|'joined'|'end', at: int, to: int}>
     */
    private static function first(array $words, int $count): array
    {
        return array_values(array_filter($words, static fn (array $one): bool => $one['place'] <= $count && $one['as'] !== 'joined'));
    }

    private static function whole(string $word): string
    {
        return "'{$word}'";
    }

    /**
     * The word and each word that starts with it, from two signs on: one letter would find nearly every text. One sign of a script
     * without spaces is a word. The "s" at the end of a word of four letters or more goes, so "notes" finds "note" too
     */
    private static function start(string $word): string
    {
        if (mb_strlen($word) < 2 && ! self::hasNoSpaces($word)) {
            return self::whole($word);
        }

        return "'".(preg_match('/^[a-z]{2,}[a-rt-z]s$/', $word) === 1 ? substr($word, 0, -1) : $word)."':*";
    }

    private static function hasNoSpaces(string $word): bool
    {
        return preg_match('/^['.self::NO_SPACES.']/u', $word) === 1;
    }

    /**
     * @return list<string>
     */
    private static function split(string $question): array
    {
        $pieces = preg_split('/\s+/u', $question, -1, PREG_SPLIT_NO_EMPTY);

        return $pieces === false ? [] : $pieces;
    }
}
