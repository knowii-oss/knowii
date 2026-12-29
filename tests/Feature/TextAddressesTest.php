<?php

use App\Support\Files\TextAddresses;
use App\Support\Markdown;
use Illuminate\Support\Facades\DB;

/*
 * The rule that gives a text the addresses of the instance (#1945, ADR 0098). PHP runs it for a new text, and PostgreSQL for the
 * stored ones: each form goes through both.
 */

const TEXT_IMAGE = 'uploads/tz4a98xxat96iws9zmbrgj3a/2026/12/pfh0haxfpzowht3oi213cqos';

beforeEach(function () {
    config()->set('app.url', 'https://knowii.example.com');
});

function textInDatabase(string $text, string $from, string $to): string
{
    return (string) DB::scalar("select regexp_replace(?::text, ?, ?, 'g')", [$text, TextAddresses::pattern($from), TextAddresses::replacement($to, '\\')]);
}

/**
 * The text with real addresses: `@` is an address with the host of the case, `H@` is one that always has a host
 */
function textWith(string $text, string $host, string $folder): string
{
    return strtr($text, ['H@' => ($host === '' ? 'https://knowii.example.com' : $host)."/{$folder}/".TEXT_IMAGE, '@' => "{$host}/{$folder}/".TEXT_IMAGE]);
}

dataset('forms of a text', [
    'a gallery' => ["Our trip\n\n![One](@1.webp)\n![Two](@2.webp \"A title\")\n![Three](<@3.webp>)"],
    'a sentence' => ['See ![x](@4.webp) here, and [the file](@4.webp).'],
    'a linked image' => ['[![x](@5.webp)](@5.webp)'],
    'a bare address' => ['Look at H@6.webp now, or **H@7.webp**'],
    'an address in <>' => ['<H@6.webp>'],
    'a reference' => ["![x][pic]\n\n[pic]: @7.webp"],
    'a reference without a space' => ["![x][pic]\n\n[pic]:@7.webp"],
    'code' => ["`@8.webp`\n\n```\n@8.webp\n```"],
    'code with signs' => ["```\n<img src=\"@8.webp\"> '@8.webp' <@8.webp>&@8.webp;@8.webp\n```"],
    'a smaller version' => ['![x](@1-640.webp)'],
    'a table' => ["| a | b |\n| - | - |\n| ![x](@1.webp) |@2.webp|"],
    'a list' => ["- @1.webp\n- [ ] ![x](@2.webp)\n\n> ![x](@3.webp)"],
    'an address at the start' => ['@1.webp'],
    'an address as the words of a link' => ['[@1.webp](@1.webp) ![@2.webp](@2.webp)'],
    'a comma after it' => ['@1.webp,@2.webp'],
    'letters of every language' => ['Été 🌻 ![été](@1.webp) 日本 ![x](@2.webp)'],
]);

dataset('hosts of an address', ['a path' => [''], 'with the host' => ['https://knowii.example.com'], 'with http' => ['http://knowii.example.com']]);

test('an address of before becomes the address of now, in PHP and in the database, and the way back is exact', function (string $text, string $host) {
    [$before, $now] = [textWith($text, $host, 'storage'), textWith($text, $host, 'files')];

    expect(TextAddresses::renew($before))->toBe($now)
        ->and(textInDatabase($before, TextAddresses::BEFORE, TextAddresses::NOW))->toBe($now)
        ->and(textInDatabase($now, TextAddresses::NOW, TextAddresses::BEFORE))->toBe($before)
        // Again changes nothing
        ->and(TextAddresses::renew($now))->toBe($now)
        ->and(textInDatabase($now, TextAddresses::BEFORE, TextAddresses::NOW))->toBe($now);
})->with('forms of a text')->with('hosts of an address');

test('the stored HTML gets the addresses that a new rendering of the text gives', function (string $text, string $host) {
    // Rendered with a folder that no rule knows, so the HTML is the one of before
    $before = str_replace('/older/', '/storage/', Markdown::render(textWith($text, $host, 'older')));
    $now = Markdown::render(textWith($text, $host, 'files'));

    expect($before)->toContain('/storage/')
        ->and(textInDatabase($before, TextAddresses::BEFORE, TextAddresses::NOW))->toBe($now)
        ->and(textInDatabase($now, TextAddresses::NOW, TextAddresses::BEFORE))->toBe($before)
        ->and(Markdown::render(textWith($text, $host, 'storage')))->toBe($now);
})->with('forms of a text')->with('hosts of an address');

test('the smaller versions in the HTML of an image change with it', function () {
    $html = '<img src="/storage/uploads/c/2026/12/a.webp" srcset="/storage/uploads/c/2026/12/a-640.webp 640w, https://knowii.example.com/storage/uploads/c/2026/12/a.webp 2000w" />';

    expect(textInDatabase($html, TextAddresses::BEFORE, TextAddresses::NOW))->toBe('<img src="/files/uploads/c/2026/12/a.webp" srcset="/files/uploads/c/2026/12/a-640.webp 640w, https://knowii.example.com/files/uploads/c/2026/12/a.webp 2000w" />');
});

test('every other address stays', function (string $text) {
    expect(TextAddresses::renew($text))->toBe($text)
        ->and(textInDatabase($text, TextAddresses::BEFORE, TextAddresses::NOW))->toBe($text);
})->with([
    'another site' => ['![x](https://example.com/storage/uploads/a/2026/12/b.webp) https://example.com/storage/uploads/a/2026/12/b.webp'],
    'without a scheme' => ['![x](//example.com/storage/uploads/a/2026/12/b.webp)'],
    'a longer host' => ['https://knowii.example.com.evil.test/storage/uploads/a/2026/12/b.webp https://knowii.example.community/storage/uploads/a/2026/12/b.webp'],
    'a host with another sign' => ['https://knowii-example.com/storage/uploads/a/2026/12/b.webp https://knowiiXexample.com/storage/uploads/a/2026/12/b.webp'],
    'another port' => ['https://knowii.example.com:8080/storage/uploads/a/2026/12/b.webp'],
    'another folder' => ['[x](https://knowii.example.com/storage/legal/a.pdf) /storage/resources/a.webp /storage/avatars/a/b.webp /storage/uploads.webp'],
    'inside a path' => ['my/storage/uploads/a/2026/12/b.webp https://knowii.example.com/c/storage/uploads/a/2026/12/b.webp'],
    'no address' => ['The storage of the uploads'],
    'in the query of another site' => ['[x](https://example.com/view?file=/storage/uploads/a/2026/12/b.webp)'],
    'words about a folder' => ['Put it in `/storage/uploads/`, then open `/storage/uploads/logo.png` or `/storage/uploads/2026/12/logo.png`'],
    'words about a folder of the articles' => ['`/storage/community-resources/abc/1.webp`'],
    'after a space of another language' => ["\u{3000}/storage/uploads/a/2026/12/b.webp \u{2003}/storage/uploads/a/2026/12/b.webp"],
]);

test('an instance with a port has its own addresses only', function () {
    config()->set('app.url', 'http://localhost:4200/');

    expect(TextAddresses::renew('http://localhost:4200/storage/uploads/a/2026/12/b http://localhost/storage/uploads/a/2026/12/b'))->toBe('http://localhost:4200/files/uploads/a/2026/12/b http://localhost/storage/uploads/a/2026/12/b')
        ->and(TextAddresses::withHost('![x](/files/uploads/a/2026/12/b.webp)'))->toBe('![x](http://localhost:4200/files/uploads/a/2026/12/b.webp)');
});

test('without an address of the instance, a path still changes and an address with a host stays', function () {
    config()->set('app.url', null);

    expect(TextAddresses::renew('/storage/uploads/a/2026/12/b https://example.com/storage/uploads/a/2026/12/b'))->toBe('/files/uploads/a/2026/12/b https://example.com/storage/uploads/a/2026/12/b')
        ->and(textInDatabase('/storage/uploads/a/2026/12/b https:///storage/uploads/a/2026/12/b', TextAddresses::BEFORE, TextAddresses::NOW))->toBe('/files/uploads/a/2026/12/b https:///storage/uploads/a/2026/12/b');
});

test('outside the pages an address has its host', function (string $text, string $host) {
    expect(TextAddresses::withHost(textWith($text, $host, 'files')))->toBe(textWith($text, $host === '' ? 'https://knowii.example.com' : $host, 'files'));
})->with('forms of a text')->with('hosts of an address');

test('a text that is not UTF-8 changes too, and nothing is lost', function () {
    expect(TextAddresses::renew("\xFF /storage/uploads/a/2026/12/b"))->toBe("\xFF /files/uploads/a/2026/12/b");
});
