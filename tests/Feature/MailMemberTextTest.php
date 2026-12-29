<?php

use App\Support\MailMemberText;
use App\Support\Markdown;
use App\Support\PlainText;

/*
 * The text of a member in an email (#1393): its paragraphs as plain text, whole or cut at the end of a word.
 */

test('a text keeps its paragraphs, its line breaks, its lists and its code (#1393)', function () {
    $markdown = "# A title\n\nFirst **bold** line\nsame line  \nnext line & <b>x</b>\n\n> a quote\n\n- one\n- two\n  1. deep\n\n3. three\n4. four\n\n```\nif (a)\n  b();\n```\n\n[the page](https://example.com/x)\n\n| a | b |\n|---|---|\n| c | d |";

    expect(MailMemberText::ofHtml(Markdown::render($markdown), 1500)->paragraphs)->toBe([
        'A title', "First bold line\nsame line\nnext line & <b>x</b>", 'a quote', '- one', '- two', '1. deep', '3. three', '4. four', "if (a)\n  b();", 'the page', 'a b', 'c d',
    ]);
});

test('the pictures and the videos are left out, and a text with nothing else says which one it has (#1393)', function () {
    $image = '![The harbour](https://example.com/a.png)';
    $video = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
    $read = fn (string $markdown): array => (array) MailMemberText::ofHtml(Markdown::render($markdown, imageSizes: false), 1500);

    expect($read("Look\n\n{$image}\n\n{$video}\n\nEnd"))->toBe(['paragraphs' => ['Look', 'End'], 'hasImage' => false, 'hasVideo' => false])
        ->and($read($image))->toBe(['paragraphs' => [], 'hasImage' => true, 'hasVideo' => false])
        ->and($read($video))->toBe(['paragraphs' => [], 'hasImage' => false, 'hasVideo' => true]);
});

test('a long text is cut at the end of a word, all its paragraphs together (#1393)', function () {
    $html = '<p>'.trim(str_repeat('harbour ', 100)).'</p><p>'.trim(str_repeat('water ', 200)).'</p><p>never here</p>';

    $paragraphs = MailMemberText::ofHtml($html, 1500)->paragraphs;

    expect(count($paragraphs))->toBe(2)
        ->and($paragraphs[1])->toEndWith('water…')
        ->and(mb_strlen(implode('', $paragraphs)))->toBeLessThanOrEqual(1500)->toBeGreaterThan(1490);
});

test('a cut never ends inside a word, but for one long word (#1393)', function () {
    expect(PlainText::cutAtWord('one two three', 13))->toBe('one two three')
        ->and(PlainText::cutAtWord('one two three', 10))->toBe('one two…')
        ->and(PlainText::cutAtWord('one two three', 8))->toBe('one two…')
        ->and(PlainText::cutAtWord(str_repeat('x', 30), 10))->toBe(str_repeat('x', 9).'…');
});
