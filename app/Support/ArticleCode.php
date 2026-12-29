<?php

namespace App\Support;

use League\HTMLToMarkdown\Converter\CodeConverter;
use League\HTMLToMarkdown\ElementInterface;

/**
 * The short code of a captured article. In some places the package gives it as HTML (`<code>`), for the Markdown readers that take the
 * backticks for something else: beside a `~`, or with `](` in a link. Our reader shows HTML as text (ADR 0013), so this gives the code
 * back as Markdown where our reader reads it as code, and only there.
 */
final class ArticleCode extends CodeConverter
{
    // A mark holds the place of a code until the whole text is there. It is punctuation, as a backtick is: what stands beside it is read
    // the same way
    private const string START = '⸎⁂';

    private const string END = '⁂⸎';

    /**
     * More places than this one by one: the others stay as the package gives them
     */
    private const int MAX_READINGS = 20;

    /**
     * @var list<string> The HTML of each code, by the number of its mark
     */
    private array $codes = [];

    /**
     * @param  bool  $isOn  False for an article that holds a mark itself
     */
    public function __construct(private readonly bool $isOn) {}

    public static function for(string $html): self
    {
        return new self(! str_contains($html, self::START) && ! str_contains($html, self::END));
    }

    public function convert(ElementInterface $element): string
    {
        $markdown = parent::convert($element);
        if (! $this->isOn || preg_match('~^( ?)(<code>[^<]*</code>)$~', $markdown, $parts) !== 1) {
            return $markdown;
        }
        $this->codes[] = $parts[2];

        return $parts[1].self::mark(count($this->codes) - 1);
    }

    /**
     * The article with its codes in the place of the marks
     */
    public function finish(string $markdown): string
    {
        if ($this->codes === []) {
            return $markdown;
        }
        $spans = array_map(static fn (string $html): string => self::span(self::textOf($html)), $this->codes);
        $good = $this->isCodeIn($markdown, $spans) ? $spans : [];
        if ($good === []) {
            foreach (array_slice($spans, 0, self::MAX_READINGS, true) as $number => $span) {
                if ($this->isCodeIn($markdown, [$number => $span] + $good)) {
                    $good[$number] = $span;
                }
            }
        }

        return self::fill($markdown, $good + $this->codes);
    }

    /**
     * Whether our reader shows each of these spans as its code, and the rest of the article as before
     *
     * @param  array<int, string>  $spans
     */
    private function isCodeIn(string $markdown, array $spans): bool
    {
        $shown = array_map(static fn (string $html): string => '<code>'.htmlspecialchars(self::textOf($html), ENT_COMPAT).'</code>', array_intersect_key($this->codes, $spans));

        return self::read(self::fill($markdown, $spans)) === self::fill(self::read($markdown), $shown);
    }

    private static function read(string $markdown): string
    {
        return Markdown::render($markdown, imageSizes: false);
    }

    /**
     * @param  array<int, string>  $texts
     */
    private static function fill(string $text, array $texts): string
    {
        return strtr($text, array_combine(array_map(self::mark(...), array_keys($texts)), $texts));
    }

    private static function mark(int $number): string
    {
        return self::START.$number.self::END;
    }

    private static function textOf(string $html): string
    {
        return html_entity_decode(substr($html, strlen('<code>'), -strlen('</code>')), ENT_QUOTES | ENT_HTML5);
    }

    /**
     * More backticks than the code has in a row, and a space at the ends where the code would touch them
     */
    private static function span(string $code): string
    {
        preg_match_all('/`+/', $code, $runs);
        $fence = str_repeat('`', max([0, ...array_map(strlen(...), $runs[0])]) + 1);
        $touches = str_starts_with($code, '`') || str_ends_with($code, '`') || (str_starts_with($code, ' ') && str_ends_with($code, ' ') && trim($code, ' ') !== '');
        $space = $touches ? ' ' : '';

        return $fence.$space.$code.$space.$fence;
    }
}
