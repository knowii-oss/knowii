<?php

use App\Support\Markdown;

/*
 * An image in a text is an uploaded image or an image of an http(s) address (ADR 0013): the renderer shows an image only
 * when its address is http, https or a path. Any other address (a `data:` address too) shows the alternative text of the
 * image, inside a sentence and in a gallery.
 */

const IMAGE_DATA_ADDRESS = 'data:image/png;base64,iVBORw0KGgo=';

test('an image with a data: address alone in its paragraph shows its alternative text, not an image', function () {
    $html = Markdown::render('![x]('.IMAGE_DATA_ADDRESS.')');

    expect($html)->not->toContain('<img')
        ->and($html)->not->toContain('data:')
        ->and($html)->not->toContain('image-gallery')
        ->and($html)->toContain('x');
});

test('an image with a data: address inside a sentence shows its alternative text, not an image', function () {
    $html = Markdown::render('Look at ![a tiny dot]('.IMAGE_DATA_ADDRESS.') here.');

    expect($html)->toBe('<p>Look at a tiny dot here.</p>');
});

test('in a gallery, an image with a data: address shows its alternative text and the other images stay', function () {
    $html = Markdown::render("![The harbour](/storage/uploads/abc/2026/11/harbour.webp)\n![A dot](".IMAGE_DATA_ADDRESS.")\n![The beach](https://example.com/beach.webp)");

    expect($html)->toContain('data-image-count="2"')
        ->and(substr_count($html, '<img '))->toBe(2)
        ->and($html)->toContain('<img src="/storage/uploads/abc/2026/11/harbour.webp"')
        ->and($html)->toContain('<img src="https://example.com/beach.webp"')
        ->and($html)->toContain('A dot')
        ->and($html)->not->toContain('data:');
});

test('the alternative text of an image that is not shown is escaped', function () {
    $html = Markdown::render('Before ![A "quoted" <b>alt</b> & more]('.IMAGE_DATA_ADDRESS.') after.');

    expect($html)->toContain('A &quot;quoted&quot; &lt;b&gt;alt&lt;/b&gt; &amp; more')
        ->and($html)->not->toContain('<b>')
        ->and($html)->not->toContain('<img');
});

test('an image of an http or https address, or of a path, is an image', function (string $address) {
    expect(Markdown::render("Look at ![it]({$address}) here."))->toContain('<img src="'.$address.'" alt="it" />')
        ->and(Markdown::render("![it]({$address})"))->toContain('<img src="'.$address.'"');
})->with([
    'https' => 'https://example.com/a.webp',
    'http' => 'http://example.com/a.webp',
    'an absolute path' => '/storage/uploads/abc/a.webp',
    'a relative path' => 'images/a.webp',
    'capital letters in the scheme' => 'HTTPS://example.com/a.webp',
]);

test('an image of any other address shows its alternative text', function (string $address) {
    foreach (["Look at ![the text]({$address}) here.", "![the text]({$address})"] as $markdown) {
        $html = Markdown::render($markdown);
        expect($html)->not->toContain('<img')
            ->and($html)->toContain('the text');
    }
})->with([
    'data, a PNG' => IMAGE_DATA_ADDRESS,
    'data, a GIF' => 'data:image/gif;base64,R0lGODlhAQABAAAAACw=',
    'data, in capital letters' => 'DATA:image/png;base64,iVBORw0KGgo=',
    'blob' => 'blob:https://example.com/0f8c',
    'javascript' => 'javascript:alert(1)',
    'file' => 'file:///etc/passwd',
    'ftp' => 'ftp://example.com/a.webp',
]);

test('a gallery of images that are all refused shows their alternative texts and no empty grid', function () {
    $html = Markdown::render('![One]('.IMAGE_DATA_ADDRESS.")\n![Two](javascript:alert(1))");

    expect($html)->not->toContain('image-gallery')
        ->and($html)->not->toContain('<img')
        ->and($html)->toContain('One')
        ->and($html)->toContain('Two');
});
