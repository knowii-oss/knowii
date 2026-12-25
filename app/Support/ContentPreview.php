<?php

namespace App\Support;

/**
 * What a list, a notification or a calendar file shows of a text that a member wrote (#1593): the first words as plain text, the number of pictures and
 * videos, and the address of one small picture. It reads the stored HTML and makes no query.
 *
 * The HTML comes from App\Support\Markdown (ADR 0013), which escapes every "<", ">" and quote that a member types, in the
 * text and in the attributes. So a "<" always starts a tag of the renderer, and a ">" always ends it. Never pass HTML
 * from another source.
 *
 * The excerpt keeps the words of the headings, paragraphs, quotes, lists and tables, in order. It leaves out the
 * pictures with their alternative text, the videos with their address, and the code blocks. A text with nothing else
 * than code blocks gives their code. A mention is its text, for every reader (ADR 0044).
 *
 * A list of posts shows the excerpt next to the counts and the small picture. A reader that shows words only (a
 * notification, "Catch up", a moderation case, a calendar file) takes the summary: the excerpt, and for a text without words
 * "Picture: " with the alternative text of its first picture, else "Picture", "Video" or "Code".
 *
 * The work has a limit: the reading of the words stops when the excerpt is known, after MAX_BYTES of text, and after
 * MAX_STEPS tags and pieces of text. The counts search the whole HTML for a fixed text, without reading it.
 */
final readonly class ContentPreview
{
    /**
     * The start of the elements that the excerpt leaves out, and their end. The renderer never puts a `div` in a gallery or
     * in a video
     */
    private const array LEFT_OUT = [
        '<div class="image-gallery ' => '</div>',
        '<div class="video-embed ' => '</div>',
        self::CODE_BLOCK => '</pre>',
    ];

    private const string CODE_BLOCK = '<pre>';

    /**
     * The words of a long text are read by pieces of this size at most
     */
    private const int PIECE_BYTES = 2048;

    /**
     * The reading starts no new piece of text after this many bytes of text. The spaces and the characters that show
     * nothing count too. An excerpt of 200 characters needs far less, also when each character is an escaped sign
     */
    private const int MAX_BYTES = 8000;

    /**
     * The reading goes over this many tags and pieces of text at most. An element that the excerpt leaves out is one of
     * them, and so are the tags of a table that follow each other. A text of words needs far less for an excerpt; a text of
     * thousands of empty lines gets a shorter one, or none
     */
    private const int MAX_STEPS = 1000;

    /**
     * The tags of a table that follow each other, with the line breaks between them: a large table without words is one step
     */
    private const string TABLE_TAGS = '~\G(?:</?(?:table|thead|tbody|tr|th|td)(?: [^>]*+)?>\s*+)++~';

    /**
     * ofMarkdown() renders this many characters of the source at most: far more than an excerpt needs
     */
    private const int MAX_MARKDOWN = 5000;

    private function __construct(
        public string $excerpt,
        public string $summary,
        public int $imagesCount,
        public int $videosCount,
        public ?string $thumbnailUrl,
    ) {}

    /**
     * @param  int  $length  The longest excerpt, in characters
     */
    public static function ofHtml(string $html, int $length): self
    {
        return self::read($html, $length, false);
    }

    /**
     * @param  bool  $withCode  Whether the excerpt keeps the code blocks next to a text
     */
    private static function read(string $html, int $length, bool $withCode): self
    {
        $images = substr_count($html, '<img ');
        $videos = substr_count($html, '<div class="video-embed ');

        $excerpt = self::words($html, $length, $withCode);
        if ($excerpt === '' && $images === 0 && $videos === 0 && str_contains($html, self::CODE_BLOCK)) {
            $excerpt = self::words($html, $length, true);
        }

        $summary = match (true) {
            $excerpt !== '' => $excerpt,
            $images > 0 => self::pictureWords($html, $length),
            $videos > 0 => 'Video',
            str_contains($html, self::CODE_BLOCK) => 'Code',
            default => '',
        };

        return new self($excerpt, $summary, $images, $videos, $images === 0 ? null : self::thumbnail($html));
    }

    /**
     * The words for a text that holds only pictures: "Picture: " and the alternative text of the first one, so that nobody
     * reads it as typed words. "Picture" alone when it has none, or one that shows nothing
     */
    private static function pictureWords(string $html, int $length): string
    {
        $text = '';
        if (preg_match('/<img [^>]*>/', $html, $image) === 1 && preg_match('/ alt="([^"]*)"/', $image[0], $alternative) === 1) {
            $text = PlainText::oneLine(html_entity_decode($alternative[1], ENT_QUOTES | ENT_HTML5)) ?? '';
        }

        return $text === '' ? 'Picture' : PlainText::cut('Picture: '.$text, $length);
    }

    /**
     * The preview of a Markdown text that has no stored HTML: the copy of a moderation case. It renders the beginning of
     * the text, with no query. A video link stays a link, so the excerpt has its address. The team decides about the whole
     * text, so the excerpt keeps the code blocks too.
     *
     * @param  int  $length  The longest excerpt, in characters
     */
    public static function ofMarkdown(string $markdown, int $length): self
    {
        return self::read(Markdown::render(mb_substr($markdown, 0, self::MAX_MARKDOWN), imageSizes: false, videos: false), $length, true);
    }

    /**
     * The preview of a deleted text
     */
    public static function empty(): self
    {
        return new self('', '', 0, 0, null);
    }

    private static function words(string $html, int $length, bool $withCode): string
    {
        $text = '';
        // At least this many characters of the excerpt are in the text
        $known = 0;
        // The bytes of text that were read, without the tags
        $read = 0;
        $offset = 0;
        $end = strlen($html);

        for ($step = 0; $step < self::MAX_STEPS && $read < self::MAX_BYTES && $offset < $end && $known <= $length; $step++) {
            if ($html[$offset] === '<') {
                if (preg_match(self::TABLE_TAGS, $html, $tags, 0, $offset) === 1) {
                    // The words of two cells never join
                    $text .= ' ';
                    $offset += strlen($tags[0]);

                    continue;
                }
                $offset = self::afterTag($html, $offset, $withCode);

                continue;
            }

            $piece = self::piece($html, $offset);
            $offset += strlen($piece);
            $read += strlen($piece);

            if (trim($piece) === '') {
                // The line break between two blocks
                $text .= ' ';

                continue;
            }

            $piece = html_entity_decode($piece, ENT_QUOTES | ENT_HTML5);
            $text .= $piece;
            $known += mb_strlen(PlainText::oneLine($piece) ?? '');
        }

        return PlainText::cut(PlainText::oneLine($text) ?? '', $length);
    }

    /**
     * The position after the tag that starts here, or after the whole element when the excerpt leaves it out
     */
    private static function afterTag(string $html, int $offset, bool $withCode): int
    {
        $closing = '>';
        foreach (self::LEFT_OUT as $start => $elementEnd) {
            if (substr_compare($html, $start, $offset, strlen($start)) === 0 && ! ($withCode && $start === self::CODE_BLOCK)) {
                $closing = $elementEnd;
            }
        }

        $position = strpos($html, $closing, $offset);

        return $position === false ? strlen($html) : $position + strlen($closing);
    }

    /**
     * The text from here to the next tag, PIECE_BYTES at most, without a part of a character or of an escaped sign at its end
     */
    private static function piece(string $html, int $offset): string
    {
        $size = strcspn($html, '<', $offset, self::PIECE_BYTES);
        if ($size < self::PIECE_BYTES) {
            return substr($html, $offset, $size);
        }

        // With the bytes of the next character, so that the cut sees where the last one ends
        $piece = mb_strcut(substr($html, $offset, $size + 4), 0, $size, 'UTF-8');
        // The renderer writes "&" only as the start of an escaped sign, which is a few bytes long
        $sign = strrpos($piece, '&');

        return $sign === false || $sign === 0 || str_contains(substr($piece, $sign), ';') ? $piece : substr($piece, 0, $sign);
    }

    /**
     * The address of the smallest version of the first picture, when it is an upload of the instance. The renderer gives a
     * size to an upload only (ADR 0040): a picture of another site has none, and the Content Security Policy refuses it
     * unless the operator adds its host. A text that starts with such a picture has a count and no small picture.
     */
    private static function thumbnail(string $html): ?string
    {
        if (preg_match('/<img [^>]*>/', $html, $image) !== 1 || ! str_contains($image[0], ' width="')) {
            return null;
        }

        // The `srcset` starts with the smallest version (StoredImage). An upload that is small has none
        if (preg_match('/ srcset="([^" ]+) /', $image[0], $address) !== 1 && preg_match('/ src="([^"]+)"/', $image[0], $address) !== 1) {
            return null;
        }

        return html_entity_decode($address[1], ENT_QUOTES | ENT_HTML5);
    }
}
