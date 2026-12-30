<?php

use App\Models\Community;
use App\Support\Markdown;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

// The renderer reads the configuration (app.url)
uses(TestCase::class);

it('renders Markdown with GitHub extensions', function () {
    $html = Markdown::render("# Title\n\n**bold** ~~gone~~\n\n| a | b |\n| - | - |\n| 1 | 2 |\n\n- [x] done");

    expect($html)->toContain('<h2>Title</h2>', '<strong>bold</strong>', '<del>gone</del>', '<table>', 'type="checkbox"');
});

it('moves the headings one level down when the text has a heading of level 1, because the page has its own title (#1889)', function (string $markdown, string $html) {
    expect(Markdown::render($markdown))->toBe($html)
        ->and(Markdown::renderWithMentions($markdown, new Community)->html)->toBe($html);
})->with([
    'a title and a part' => ["# A\n\n## B", "<h2>A</h2>\n<h3>B</h3>"],
    'a title after a part' => ["## B\n\n# A", "<h3>B</h3>\n<h2>A</h2>"],
    'the other way to write a title' => ["A\n===\n\nB\n---", "<h2>A</h2>\n<h3>B</h3>"],
    'a title in a quote' => ["> # A\n\n## B", "<blockquote>\n<h2>A</h2>\n</blockquote>\n<h3>B</h3>"],
    'a title in a list' => ["- # A\n\n## B", "<ul>\n<li>\n<h2>A</h2>\n</li>\n</ul>\n<h3>B</h3>"],
    'the lowest levels' => ["# A\n\n##### B\n\n###### C", "<h2>A</h2>\n<h6>B</h6>\n<h6>C</h6>"],
    'no heading of level 1' => ["## B\n\n### C", "<h2>B</h2>\n<h3>C</h3>"],
    'no heading' => ['#hashtag', '<p>#hashtag</p>'],
]);

it('keeps the headings of a text that holds the title of its page, for that text only (#1889)', function () {
    expect(Markdown::render("# A\n\n## B", lowersHeadings: false))->toBe("<h1>A</h1>\n<h2>B</h2>")
        ->and(Markdown::lowersHeadings())->toBeTrue()
        ->and(Markdown::render('# A'))->toBe('<h2>A</h2>');
});

it('keeps the headings for the legal pages alone (#1889)', function () {
    $files = array_filter(
        array_map(static fn (SplFileInfo $file): string => $file->getPathname(), File::allFiles(app_path())),
        static fn (string $file): bool => str_contains((string) file_get_contents($file), 'lowersHeadings: '),
    );

    expect(array_map(basename(...), array_values($files)))->toBe(['LegalPages.php']);
});

// What the field shows on two lines, people read on two lines (#1581). The first HTML is for a text that a person typed, the second
// one for a text whose lines a program cut
it('makes a new line of a single Enter, and of nothing else', function (string $markdown, string $typed, ?string $cut = null) {
    expect(Markdown::render($markdown, imageSizes: false))->toBe($typed)
        ->and(Markdown::renderWithMentions($markdown, new Community)->html)->toBe($typed)
        ->and(Markdown::render($markdown, imageSizes: false, newLines: false))->toBe($cut ?? $typed);
})->with([
    'two lines' => ["Sow the seeds\nWater them", "<p>Sow the seeds<br />\nWater them</p>", "<p>Sow the seeds\nWater them</p>"],
    'two lines of a computer with Windows' => ["Sow\r\nWater", "<p>Sow<br />\nWater</p>", "<p>Sow\nWater</p>"],
    'an empty line: two paragraphs' => ["Sow the seeds\n\nWater them", "<p>Sow the seeds</p>\n<p>Water them</p>"],
    'a new line in the older way, with two spaces' => ["Sow  \nWater", "<p>Sow<br />\nWater</p>"],
    'a new line in the older way, with a backslash' => ["Sow\\\nWater", "<p>Sow<br />\nWater</p>"],
    'a list' => ["- milk\n- bread", "<ul>\n<li>milk</li>\n<li>bread</li>\n</ul>"],
    'a list after a line' => ["To buy:\n- milk", "<p>To buy:</p>\n<ul>\n<li>milk</li>\n</ul>"],
    'an item over two lines' => [
        "- milk\n  from the farm\n- bread",
        "<ul>\n<li>milk<br />\nfrom the farm</li>\n<li>bread</li>\n</ul>",
        "<ul>\n<li>milk\nfrom the farm</li>\n<li>bread</li>\n</ul>",
    ],
    'an item in an item, and a quote in an item' => [
        "- a\n  - b\n    more\n  > c\n  > d",
        "<ul>\n<li>a\n<ul>\n<li>b<br />\nmore</li>\n</ul>\n<blockquote>\n<p>c<br />\nd</p>\n</blockquote>\n</li>\n</ul>",
        "<ul>\n<li>a\n<ul>\n<li>b\nmore</li>\n</ul>\n<blockquote>\n<p>c\nd</p>\n</blockquote>\n</li>\n</ul>",
    ],
    'tags at the end of a line and at the start of one' => [
        "x <b>y</b>\n<br>z",
        "<p>x &lt;b&gt;y&lt;/b&gt;<br />\n&lt;br&gt;z</p>",
        "<p>x &lt;b&gt;y&lt;/b&gt;\n&lt;br&gt;z</p>",
    ],
    'a list with numbers' => ["1. milk\n2. bread", "<ol>\n<li>milk</li>\n<li>bread</li>\n</ol>"],
    'a list of tasks' => [
        "- [x] milk\n- [ ] bread",
        "<ul>\n<li><input aria-label=\"Done\" checked=\"\" disabled=\"\" type=\"checkbox\"> milk</li>\n<li><input aria-label=\"Done\" disabled=\"\" type=\"checkbox\"> bread</li>\n</ul>",
    ],
    'a quote' => ["> one\n> two", "<blockquote>\n<p>one<br />\ntwo</p>\n</blockquote>", "<blockquote>\n<p>one\ntwo</p>\n</blockquote>"],
    'a block of code' => ["```\none\ntwo\n```", "<pre><code>one\ntwo\n</code></pre>"],
    'code in a line' => ['Run `one two` now', '<p>Run <code>one two</code> now</p>'],
    'code in a line that ends in it' => ["Run `one\ntwo` now", '<p>Run <code>one two</code> now</p>'],
    'a table' => [
        "| a | b |\n| - | - |\n| 1 | 2 |",
        "<table>\n<thead>\n<tr>\n<th>a</th>\n<th>b</th>\n</tr>\n</thead>\n<tbody>\n<tr>\n<td>1</td>\n<td>2</td>\n</tr>\n</tbody>\n</table>",
    ],
    'a heading and its text' => ["## Beds\nTwo of them", "<h2>Beds</h2>\n<p>Two of them</p>"],
    'a link whose words are on two lines' => [
        "[our\nsite](/c/atlas)",
        "<p><a href=\"/c/atlas\">our<br />\nsite</a></p>",
        "<p><a href=\"/c/atlas\">our\nsite</a></p>",
    ],
    'a link whose address is on the next line' => ["[our site](\n/c/atlas)", '<p><a href="/c/atlas">our site</a></p>'],
    'strong words on two lines' => ["**one\ntwo**", "<p><strong>one<br />\ntwo</strong></p>", "<p><strong>one\ntwo</strong></p>"],
    'an image whose words are on two lines, in a line of text' => [
        "See ![our\nsite](/a.png) here",
        "<p>See <img src=\"/a.png\" alt=\"our\nsite\" /> here</p>",
    ],
    // An image has its own line already
    'a line under an image' => ["![bee](/a.png)\nTwo of them", "<p><img src=\"/a.png\" alt=\"bee\" />\nTwo of them</p>"],
    'a line under an image with a space after it' => [
        "![bee](/a.png) \nTwo of them",
        "<p><img src=\"/a.png\" alt=\"bee\" />\nTwo of them</p>",
    ],
    'a line under an image that is a link' => [
        "[![bee](/a.png)](/c)\nTwo of them",
        "<p><a href=\"/c\"><img src=\"/a.png\" alt=\"bee\" /></a>\nTwo of them</p>",
    ],
    'a line, then two images' => [
        "Bees:\n![one](/a.png)\n![two](/b.png)",
        "<p>Bees:<br />\n<img src=\"/a.png\" alt=\"one\" />\n<img src=\"/b.png\" alt=\"two\" /></p>",
        "<p>Bees:\n<img src=\"/a.png\" alt=\"one\" />\n<img src=\"/b.png\" alt=\"two\" /></p>",
    ],
]);

it('keeps a gallery and a video of lines that follow each other (#1581)', function () {
    // One image per line is a gallery: no line end shows in it
    $images = "![one](/a.png)\n![two](/b.png)";
    expect(Markdown::render($images, imageSizes: false))->toContain('data-image-count="2"')->not->toContain('<br')
        ->and(Markdown::render("Look:\n\n".$images, imageSizes: false))->toContain('data-image-count="2"')->not->toContain('<br')
        ->and(Markdown::render("Before\n\nhttps://youtu.be/dQw4w9WgXcQ\n\nAfter"))->toContain('video-embed')->not->toContain('<br')
        // A video that shares its paragraph stays a link, on its own line
        ->and(Markdown::render("Before\nhttps://youtu.be/dQw4w9WgXcQ"))->toStartWith("<p>Before<br />\n<a ")->not->toContain('video-embed');
});

it('gives the rule of the lines back after a text that has another one (#1581)', function () {
    expect(Markdown::render("a\nb", newLines: false))->toBe("<p>a\nb</p>")
        ->and(Markdown::newLinesStay())->toBeTrue()
        ->and(Markdown::render("a\nb"))->toBe("<p>a<br />\nb</p>");
});

it('joins the lines of a captured article and of a legal page, and of no other text (#1581)', function () {
    $files = array_filter(
        array_map(static fn (SplFileInfo $file): string => $file->getPathname(), File::allFiles(app_path())),
        // With its name, or as the fifth argument
        static fn (string $file): bool => preg_match(
            '/newLines: |Markdown::render\([^;]*?(?:,\s*(?:true|false)){4}/',
            (string) file_get_contents($file),
        ) === 1,
    );

    expect(array_values(array_map(basename(...), $files)))->toEqualCanonicalizing(['CommunityResourceController.php', 'LegalPages.php']);
});

it('escapes raw HTML instead of passing it through', function (string $markdown) {
    $html = Markdown::render($markdown);

    expect($html)->not->toContain('<script')->not->toContain('<img src=x onerror')->not->toContain('<iframe')->not->toContain('<style');
})->with([
    'script' => ['<script>alert(1)</script>'],
    'event handler' => ['<img src=x onerror=alert(1)>'],
    'iframe' => ['<iframe src="https://evil.example"></iframe>'],
    'style' => ['<style>body{display:none}</style>'],
]);

it('removes unsafe links', function (string $markdown) {
    // The text of the link stays, and nothing opens the address
    expect(Markdown::render($markdown))->not->toContain('href');
})->with([
    'javascript link' => ['[click](javascript:alert(1))'],
    'vbscript link' => ['[click](vbscript:msgbox(1))'],
    'javascript autolink' => ['<javascript:alert(1)>'],
]);

it('opens links to other sites in a new tab without referrer', function () {
    $html = Markdown::render('[Knowii](https://example.com)');

    expect($html)->toContain('target="_blank"', 'nofollow', 'noopener', 'noreferrer');
});

it('opens the links of the address of the instance in the same tab, also after the address changes', function () {
    $link = static fn (string $host): string => Markdown::render("[Rules](https://{$host}/rules)");

    foreach (['one.example.com' => 'two.example.com', 'two.example.com' => 'one.example.com'] as $own => $other) {
        config()->set('app.url', "https://{$own}");

        expect($link($own))->toContain("<a href=\"https://{$own}/rules\">Rules</a>")
            ->and($link($other))->toContain('target="_blank"', 'nofollow', 'noopener', 'noreferrer');
    }

    // An instance without an address has no links of its own
    config()->set('app.url', null);
    expect($link('two.example.com'))->toContain('target="_blank"')
        ->and($link('one.example.com'))->toContain('target="_blank"');
});
