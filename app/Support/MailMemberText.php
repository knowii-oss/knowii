<?php

namespace App\Support;

/**
 * The text of a member in an email (#1393, design 5.6 point 4): plain text with its paragraphs, whole or cut at the end of a
 * word. It reads the stored HTML of App\Support\Markdown, where a "<" always starts a tag of the renderer (see
 * ContentPreview), and makes no query. An email never holds that HTML: a link is its words, a picture and a video are left
 * out, and the caller escapes the text.
 */
final readonly class MailMemberText
{
    /**
     * The galleries and the videos: the renderer never puts a `div` in one
     */
    private const string MEDIA = '~<div class="(?:image-gallery|video-embed) .*?</div>~s';

    private const array BLOCKS = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'ul', 'ol', 'li', 'pre', 'table', 'tr', 'hr', 'div'];

    /**
     * @param  list<string>  $paragraphs  a paragraph can hold line breaks
     * @param  bool  $hasImage  a text without words has an image
     * @param  bool  $hasVideo  a text without words has a video
     */
    private function __construct(public array $paragraphs, public bool $hasImage, public bool $hasVideo) {}

    /**
     * @param  int  $length  the longest text, in characters, all paragraphs together
     */
    public static function ofHtml(string $html, int $length): self
    {
        $paragraphs = [];
        $left = $length;
        foreach (self::read($html) as $paragraph) {
            $text = PlainText::cutAtWord($paragraph, $left);
            $paragraphs[] = $text;
            if ($text !== $paragraph) {
                break;
            }
            $left -= mb_strlen($text);
            if ($left <= 0) {
                break;
            }
        }

        return new self($paragraphs, $paragraphs === [] && str_contains($html, '<img '), $paragraphs === [] && str_contains($html, '<div class="video-embed '));
    }

    /**
     * @return list<string>
     */
    private static function read(string $html): array
    {
        $pieces = preg_split('~(<[^>]*>)~', preg_replace(self::MEDIA, '', $html) ?? '', -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $paragraphs = [];
        $lines = [''];
        $isCode = false;
        // The number of the next item of each open list; 0 for a list without numbers
        $lists = [];

        foreach ($pieces === false ? [] : $pieces as $piece) {
            if ($piece[0] !== '<') {
                $words = html_entity_decode($piece, ENT_QUOTES | ENT_HTML5);
                if ($isCode) {
                    $code = explode("\n", PlainText::lines($words));
                    $lines[array_key_last($lines)] .= array_shift($code);
                    array_push($lines, ...$code);
                } else {
                    $lines[array_key_last($lines)] .= $words;
                }

                continue;
            }
            if (preg_match('~^<(/?)([a-z0-9]+)~', $piece, $tag) !== 1) {
                continue;
            }
            [, $slash, $name] = $tag;
            $isOpening = $slash === '';

            if ($name === 'br') {
                $lines[] = '';
            } elseif ($name === 'td' || $name === 'th') {
                // The words of two cells never join
                $lines[array_key_last($lines)] .= ' ';
            } elseif ($name === 'input') {
                $lines[array_key_last($lines)] .= str_contains($piece, 'checked') ? '[x] ' : '[ ] ';
            } elseif (in_array($name, self::BLOCKS, true)) {
                // The first paragraph of a list item stays on the line of its mark
                if (! ($name === 'p' && $isOpening && preg_match('~^(?:- |\d+\. )$~', implode("\n", $lines)) === 1)) {
                    self::close($lines, $isCode, $paragraphs);
                    $lines = [''];
                }
                if ($name === 'pre') {
                    $isCode = $isOpening;
                } elseif ($name === 'ul' || $name === 'ol') {
                    $isOpening ? $lists[] = $name === 'ol' ? (preg_match('~ start="(\d+)"~', $piece, $start) === 1 ? (int) $start[1] : 1) : 0 : array_pop($lists);
                } elseif ($name === 'li' && $isOpening) {
                    $last = array_key_last($lists);
                    $lines = [$last === null || $lists[$last] === 0 ? '- ' : ($lists[$last]++).'. '];
                }
            }
        }
        self::close($lines, $isCode, $paragraphs);

        return $paragraphs;
    }

    /**
     * Ends the paragraph that is open. A line of words is one clean line; a line of code keeps its spaces
     *
     * @param  non-empty-list<string>  $lines
     * @param  list<string>  $paragraphs
     */
    private static function close(array $lines, bool $isCode, array &$paragraphs): void
    {
        $text = $isCode
            ? rtrim(implode("\n", $lines))
            : trim(implode("\n", array_map(static fn (string $line): string => PlainText::oneLine($line) ?? '', $lines)));
        if (trim($text) !== '' && $text !== '-') {
            $paragraphs[] = $text;
        }
    }
}
