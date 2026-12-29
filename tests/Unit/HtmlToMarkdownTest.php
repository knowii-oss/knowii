<?php

namespace Tests\Unit;

use App\Support\Markdown;
use App\Traits\HtmlToMarkdown;
use Tests\TestCase;

uses(TestCase::class);

class HtmlToMarkdownTest
{
    use HtmlToMarkdown;
}

beforeEach(function () {
    $this->converter = new HtmlToMarkdownTest;
});

test('removes scripts and styles', function () {
    $html = '<script>alert("Hello");</script><style>.class{color:red;}</style><p>Content</p>';
    $expected = 'Content';

    $result = $this->converter->convertHtmlToMarkdown($html);

    expect($result)->toBe($expected);
});

test('handles empty input', function () {
    $html = '';
    $expected = '';

    $result = $this->converter->convertHtmlToMarkdown($html);

    expect($result)->toBe($expected);
});

test('handles input with only whitespace', function () {
    $html = "  \n  \t  ";
    $expected = '';

    $result = $this->converter->convertHtmlToMarkdown($html);

    expect($result)->toBe($expected);
});

test('gives code as Markdown where our reader shows it as code', function (string $html, string $markdown, string $shown) {
    $result = $this->converter->convertHtmlToMarkdown($html);

    expect($result)->toBe($markdown)->and(Markdown::render($result))->toContain($shown)->not->toContain('&lt;code');
})->with([
    'beside a ~' => ['<p>About ~<code>50 px</code> wide</p>', 'About ~`50 px` wide', '<code>50 px</code>'],
    'with ]( in a link' => ['<p>See <a href="https://example.com/a">the <code>[a](b)</code> form</a></p>', 'See [the `[a](b)` form](https://example.com/a)', '<code>[a](b)</code>'],
    'with backticks in it' => ['<p>About ~<code>a``b`</code></p>', 'About ~``` a``b` ```', '<code>a``b`</code>'],
    'with a script in it' => ['<p>About ~<code>&lt;script&gt;alert("a")&lt;/script&gt;</code></p>', 'About ~`<script>alert("a")</script>`', '<code>&lt;script&gt;alert(&quot;a&quot;)&lt;/script&gt;</code>'],
    'two of them' => ['<p>Both ~<code>one</code> and ~<code>two</code></p>', 'Both ~`one` and ~`two`', '<code>two</code>'],
]);

test('leaves the code of an article as the package gives it where our reader would not show it as code', function () {
    // The backticks of the first code would end at the ones of its neighbour. The other code of the article reads as code
    $html = '<p>So ~<code>a</code><code>b</code></p><p>About ~<code>c</code></p>';
    $result = $this->converter->convertHtmlToMarkdown($html);

    expect($result)->toBe("So ~<code>a</code>`b`\n\nAbout ~`c`");
});

test('keeps an article that holds the marks of the converter', function () {
    $result = $this->converter->convertHtmlToMarkdown('<p>⸎⁂0⁂⸎ and ~<code>a</code></p>');

    expect($result)->toContain('⸎⁂0⁂⸎');
});

test('never makes HTML of the code of an article', function () {
    $result = $this->converter->convertHtmlToMarkdown('<p><a href="https://example.com">~<code>](x)&lt;img src=x onerror=alert(1)&gt;</code></a></p>');

    expect(Markdown::render($result))->not->toContain('<img');
});
