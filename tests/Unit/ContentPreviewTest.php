<?php

use App\Constants;
use App\Support\ContentPreview;
use App\Support\Markdown;
use App\Support\PlainText;
use Tests\TestCase;

// The renderer reads the configuration (app.url)
uses(TestCase::class);

/**
 * The preview of a text that a member writes, from the HTML that the application stores
 */
function previewOf(string $markdown): ContentPreview
{
    return ContentPreview::ofHtml(Markdown::render($markdown, imageSizes: false), Constants::POST_EXCERPT_LENGTH);
}

/**
 * An `<img>` as the renderer writes it: with a size for an upload of the instance, and with `srcset` when it has smaller versions
 */
function previewImage(string $src, string $more = '', string $alt = ''): string
{
    return '<img src="'.$src.'" alt="'.$alt.'" loading="lazy" decoding="async"'.$more.' />';
}

it('keeps the words of a text, in order, on one line', function (string $markdown, string $excerpt) {
    expect(previewOf($markdown)->excerpt)->toBe($excerpt);
})->with([
    'signs that a person types' => ['I <3 notes, and a < b but c > d. Call foo_bar() in C#. "Yes" & no', 'I <3 notes, and a < b but c > d. Call foo_bar() in C#. "Yes" & no'],
    'headings' => ["## 1. Light\n\nPlants need **light**.\n\n## 2. Pots\n\nBig _ones_.", '1. Light Plants need light. 2. Pots Big ones.'],
    'a word with a bold part' => ['un**believ**able', 'unbelievable'],
    'a line break' => ["One\nTwo  \nThree", 'One Two Three'],
    'a quote' => ["> He said this\n\nI agree", 'He said this I agree'],
    'lists and check boxes' => ["Bring:\n\n1. a hat\n2. water\n\n- [x] done\n- [ ] not done\n  - a part", 'Bring: a hat water done not done a part'],
    'a table' => ["| Plant | Water |\n|---|---|\n| Basil | Daily |", 'Plant Water Basil Daily'],
    'code in a sentence' => ['Run `npm run dev` now', 'Run npm run dev now'],
    'a code block next to a text' => ["Try this:\n\n```php\n\$a = 1;\n```\n\nIt works.", 'Try this: It works.'],
    'an indented code block next to a text' => ["Try this:\n\n    secret = 1\n\nIt works.", 'Try this: It works.'],
    'only a code block' => ["```\nnpm run dev\nnpm test\n```", 'npm run dev npm test'],
    'a link' => ['Read [the guide](https://example.com/guide "Title") first', 'Read the guide first'],
    'a mention and a typed word' => ['Thanks @ada and :smile: 🌱', 'Thanks @ada and :smile: 🌱'],
    'a typed escaped sign' => ['Write &amp;lt; for a sign', 'Write &lt; for a sign'],
    'typed HTML' => ['Hi <script>alert(1)</script> there', 'Hi <script>alert(1)</script> there'],
    'typed HTML of a gallery and of a code block' => ['See <div class="image-gallery"> and <pre> here', 'See <div class="image-gallery"> and <pre> here'],
    'invisible characters and direction characters' => ["A\u{202E}B\u{200B}C\u{00A0}\u{00A0}D", 'ABC D'],
    'an address in a sentence' => ['See https://www.youtube.com/watch?v=dQw4w9WgXcQ for more', 'See https://www.youtube.com/watch?v=dQw4w9WgXcQ for more'],
    'a picture in a sentence' => ["My trip:\n![IMG_1](/storage/a.webp)\nIt was good", 'My trip: It was good'],
    'pictures next to a text' => ["Before\n\n![IMG_1](/storage/a.webp)\n![IMG_2](/storage/b.webp)\n\nAfter", 'Before After'],
    'a video next to a text' => ["Before\n\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ\n\nAfter", 'Before After'],
    'nothing' => ['', ''],
]);

it('has no excerpt for a text of pictures or videos only, and says how many there are', function (string $markdown, int $images, int $videos) {
    $preview = previewOf($markdown);

    expect($preview->excerpt)->toBe('')
        ->and($preview->imagesCount)->toBe($images)
        ->and($preview->videosCount)->toBe($videos);
})->with([
    'one picture' => ['![One](/storage/a.webp)', 1, 0],
    'six pictures: the grid shows four' => [implode("\n", array_fill(0, 6, '![One](/storage/a.webp)')), 6, 0],
    'one video' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', 0, 1],
    'two videos and a picture' => ["https://vimeo.com/76979871\n\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ\n\n![One](/storage/a.webp)", 1, 2],
    'a picture and a code block' => ["![One](/storage/a.webp)\n\n```\nnpm run dev\n```", 1, 0],
    'a video and a code block' => ["https://vimeo.com/76979871\n\n```\nnpm run dev\n```", 0, 1],
]);

it('counts the pictures and the videos that the text shows, wherever they are', function () {
    $text = str_repeat('A long text. ', 100);
    $preview = previewOf("Press ![the gear](/storage/a.webp) now.\n\n{$text}\n\n![One](/storage/a.webp)\n![Two](/storage/b.webp)\n\nhttps://vimeo.com/76979871\n\nTyped: <img src=x> and <div class=\"video-embed \">");

    expect($preview->imagesCount)->toBe(3)
        ->and($preview->videosCount)->toBe(1);
});

it('gives the smallest version of the first picture, when it is an upload of the instance', function (string $html, ?string $thumbnail) {
    expect(ContentPreview::ofHtml($html, Constants::POST_EXCERPT_LENGTH)->thumbnailUrl)->toBe($thumbnail);
})->with([
    'an upload with smaller versions' => [
        '<p>'.previewImage('/storage/a.webp', ' width="2000" height="1000" srcset="/storage/a-640.webp 640w, /storage/a-1280.webp 1280w, /storage/a.webp 2000w" sizes="100vw"').'</p>',
        '/storage/a-640.webp',
    ],
    'a small upload' => ['<p>'.previewImage('/storage/a.webp', ' width="300" height="200"').'</p>', '/storage/a.webp'],
    'two uploads' => ['<p>'.previewImage('/storage/b.webp', ' width="300" height="200"').' '.previewImage('/storage/c.webp', ' width="300" height="200"').'</p>', '/storage/b.webp'],
    'an upload after a picture of another site' => ['<p>'.previewImage('https://example.com/x.png').' '.previewImage('/storage/b.webp', ' width="300" height="200"').'</p>', null],
    'a picture of another site' => ['<p>'.previewImage('https://example.com/x.png').'</p>', null],
    'a picture of another site whose alternative text looks like a size' => ['<p>'.previewImage('https://example.com/x.png', alt: ' width=&quot;300&quot; srcset=&quot;/y 1w').'</p>', null],
    'an address with an escaped character' => ['<p>'.previewImage('https://files.example.com/a.webp?x=1&amp;y=2', ' width="300" height="200"').'</p>', 'https://files.example.com/a.webp?x=1&y=2'],
    'no picture' => ['<p>Hello width="300"</p>', null],
]);

it('cuts a long text at the length, and leaves a shorter one whole', function () {
    $exact = str_repeat('é', Constants::POST_EXCERPT_LENGTH);

    expect(previewOf($exact)->excerpt)->toBe($exact)
        ->and(previewOf($exact.'é')->excerpt)->toBe(str_repeat('é', Constants::POST_EXCERPT_LENGTH - 1).'…')
        // No space before the sign
        ->and(previewOf(str_repeat('a', Constants::POST_EXCERPT_LENGTH - 2).' and more')->excerpt)->toBe(str_repeat('a', Constants::POST_EXCERPT_LENGTH - 2).'…');
});

it('never cuts a visible sign that has several characters', function (string $sign) {
    // The sign starts at the character 199, the last one before the "…"
    $before = str_repeat('a', Constants::POST_EXCERPT_LENGTH - 2);
    $size = mb_strlen($sign);

    expect($size)->toBeGreaterThan(1)
        ->and(previewOf($before.$sign.' and more')->excerpt)->toBe($before.'…')
        // A plain text has the same cut
        ->and(PlainText::cut($before.$sign.' and more', Constants::POST_EXCERPT_LENGTH))->toBe($before.'…')
        // A sign that has its place stays whole
        ->and(previewOf(substr($before, $size - 1).$sign.' and more')->excerpt)->toBe(substr($before, $size - 1).$sign.'…');
})->with([
    'a family emoji' => ["\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}"],
    'the flag of Belgium' => ["\u{1F1E7}\u{1F1EA}"],
    'an "e" with a combining accent' => ["e\u{0301}"],
]);

it('gives the same excerpt for a very long paragraph as for its beginning', function (string $word) {
    // Long words of several bytes and escaped characters: the reading goes piece by piece, and never cuts one of them
    $whole = previewOf(str_repeat($word, 4000))->excerpt;
    $beginning = previewOf(str_repeat($word, 300))->excerpt;

    expect($whole)->toBe($beginning)
        ->and(mb_strlen($whole))->toBeGreaterThan(Constants::POST_EXCERPT_LENGTH - 5);
})->with(['escaped' => ['&"<x '], 'accents' => ['éà ü'], 'emoji' => ['🌱🌿 '], 'tags' => ['**a** _b_ ']]);

it('finds the words that come after a very long part without words', function () {
    // Longer than one piece of the reading, with characters that show nothing or that are written with several signs
    expect(ContentPreview::ofHtml('<p>'.str_repeat("\u{200B}", 2000).'Hello &amp; welcome</p>', 200)->excerpt)->toBe('Hello & welcome')
        ->and(ContentPreview::ofHtml('<p>'.str_repeat('a', 2045).'&amp;b</p>', 5000)->excerpt)->toBe(str_repeat('a', 2045).'&b')
        ->and(ContentPreview::ofHtml('<p>'.str_repeat('a', 2047).'éb</p>', 5000)->excerpt)->toBe(str_repeat('a', 2047).'éb')
        // The end of the first piece is inside the "é": a half character does not count, so the reading goes on to the "c"
        ->and(ContentPreview::ofHtml('a'.str_repeat("\u{200B}", 682).'éb<em>c</em>', 3)->excerpt)->toBe('aé…');
});

it('stops the reading when the excerpt is known', function (string $html) {
    // The first call loads the classes
    $preview = ContentPreview::ofHtml($html, Constants::POST_EXCERPT_LENGTH);

    // The lowest of five measures: other work of the process can add memory to one of them
    $used = [];
    for ($i = 0; $i < 5; $i++) {
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();
        ContentPreview::ofHtml($html, Constants::POST_EXCERPT_LENGTH);
        $used[] = memory_get_peak_usage() - $before;
    }

    // One piece of text needs about 11 kB; a reading that goes on to its limit of bytes needs 25 kB or more
    expect(mb_strlen($preview->excerpt))->toBe(Constants::POST_EXCERPT_LENGTH)
        ->and(min($used))->toBeLessThan(20_000);
})->with([
    'one paragraph' => [fn () => '<p>'.str_repeat('word ', 800_000).'</p>'],
    'many paragraphs' => [fn () => str_repeat("<p>Some words of a paragraph</p>\n", 125_000)],
]);

it('stops the reading after a number of tags, also when it found no words', function (string $empty) {
    // A tag around each character of an excerpt is inside the limit
    expect(previewOf(str_repeat("- {$empty}\n", 100)."\nWords")->excerpt)->toBe('Words')
        ->and(previewOf(str_repeat('**a** ', 200))->excerpt)->toBe(rtrim(str_repeat('a ', 100)).'…')
        ->and(previewOf(str_repeat("- {$empty}\n", 1000)."\nWords")->excerpt)->toBe('');
})->with(['empty list items' => [''], 'characters that show nothing' => ["\u{200B}"]]);

it('finds the words after a large table that is empty or nearly empty', function (string $markdown, string $excerpt) {
    expect(previewOf($markdown)->excerpt)->toBe($excerpt);
})->with([
    'an empty table with many rows' => [fn () => "| | |\n|---|---|\n".str_repeat("| | |\n", 5000)."\nWords after", 'Words after'],
    'an empty table with many columns' => [fn () => str_repeat('| ', 5000)."|\n".str_repeat('|---', 5000)."|\n\nWords after", 'Words after'],
    'an empty table with aligned columns' => [fn () => "| | |\n|:--|--:|\n".str_repeat("| | |\n", 1000)."\nWords after", 'Words after'],
    'one word in the last row' => [fn () => "| | |\n|---|---|\n".str_repeat("| | |\n", 1000)."| | last |\n\nWords after", 'last Words after'],
    'two words in cells next to each other' => ["|a|b|\n|---|---|\n|c|d|", 'a b c d'],
]);

it('stops the reading after a number of bytes of text, with or without tags', function (string $part) {
    // Parts of 24 bytes that give no word. The words after 7,200 bytes are read, the words after 9,600 bytes are not
    expect(ContentPreview::ofHtml(str_repeat($part, 300).'Words', 200)->excerpt)->toBe('Words')
        ->and(ContentPreview::ofHtml(str_repeat($part, 400).'Words', 200)->excerpt)->toBe('')
        // The same limit for the code of a text that has only code
        ->and(ContentPreview::ofHtml('<pre>'.str_repeat($part, 300).'Words</pre>', 200)->excerpt)->toBe('Words')
        ->and(ContentPreview::ofHtml('<pre>'.str_repeat($part, 400).'Words</pre>', 200)->excerpt)->toBe('');
})->with([
    'one piece' => [str_repeat("\u{200B}", 8)],
    'spaces' => [str_repeat(' ', 24)],
    'with tags' => ['<p>'.str_repeat("\u{200B}", 8).'</p>'],
]);

it('says what a text without words holds: "Picture" with the alternative text of its first picture, else one word', function (string $markdown, string $summary) {
    $preview = previewOf($markdown);

    expect($preview->summary)->toBe($summary);
})->with([
    'words: the excerpt' => ["Hello\n\n![The garden](/storage/a.webp)", 'Hello'],
    'a picture with an alternative text' => ['![The "old" garden & a < b](/storage/a.webp)', 'Picture: The "old" garden & a < b'],
    'a picture of another site' => ['![The garden](https://example.com/a.png)', 'Picture: The garden'],
    'a picture without an alternative text' => ['![](/storage/a.webp)', 'Picture'],
    'an alternative text that shows nothing' => ["![\u{200B}](/storage/a.webp)", 'Picture'],
    'two pictures: the first one' => ["![One](/storage/a.webp)\n![Two](/storage/b.webp)", 'Picture: One'],
    'a picture and a code block' => ["![](/storage/a.webp)\n\n```\nnpm test\n```", 'Picture'],
    'a video' => ['https://vimeo.com/76979871', 'Video'],
    'only code' => ["```\nnpm test\n```", 'npm test'],
    'code without a visible sign' => ["```\n\u{200B}\n```", 'Code'],
    'a line' => ['---', ''],
    'nothing' => ['', ''],
]);

it('cuts the words for a picture as an excerpt', function () {
    expect(previewOf('!['.str_repeat('a', 300).'](/storage/a.webp)')->summary)->toBe('Picture: '.str_repeat('a', Constants::POST_EXCERPT_LENGTH - 10).'…');
});

it('is empty for the marker of a deleted text', function () {
    expect(ContentPreview::empty())->toEqual(ContentPreview::ofHtml('', Constants::POST_EXCERPT_LENGTH))
        ->and(ContentPreview::empty()->excerpt)->toBe('')
        ->and(ContentPreview::empty()->thumbnailUrl)->toBeNull();
});

it('reads a Markdown text that has no stored HTML, with its code blocks', function () {
    expect(ContentPreview::ofMarkdown("Hi\n\n```\nnpm test\n```\n\nBye", 200)->summary)->toBe('Hi npm test Bye')
        ->and(ContentPreview::ofMarkdown('![The garden](/storage/a.webp)', 200)->summary)->toBe('Picture: The garden');

    expect(ContentPreview::ofMarkdown("# Hello\n\nA **bold** [link](https://example.com), a < b in foo_bar() and C#", 200)->excerpt)->toBe('Hello A bold link, a < b in foo_bar() and C#')
        ->and(ContentPreview::ofMarkdown(str_repeat('a', 201), 200)->excerpt)->toBe(str_repeat('a', 199).'…')
        ->and(ContentPreview::ofMarkdown(str_repeat('a', 200), 200)->excerpt)->toBe(str_repeat('a', 200))
        ->and(ContentPreview::ofMarkdown('', 200)->excerpt)->toBe('')
        // No player here: the address of a video is a part of the text
        ->and(ContentPreview::ofMarkdown('https://vimeo.com/76979871', 200)->excerpt)->toBe('https://vimeo.com/76979871')
        // The words after the first 5,000 characters are not read
        ->and(ContentPreview::ofMarkdown(str_repeat(' ', 4990)."\n\nHi", 200)->excerpt)->toBe('Hi')
        ->and(ContentPreview::ofMarkdown(str_repeat(' ', 5000)."\n\nHi", 200)->excerpt)->toBe('');
});
