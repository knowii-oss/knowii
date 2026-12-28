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
