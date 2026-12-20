<?php

use App\Constants;
use Visus\Cuid2\Cuid2;

/*
 * The pattern of a cuid (#1398): one definition, `Constants::CUID_PATTERN`. A rule that takes a cuid as input reads the
 * constant, so the rules cannot drift apart.
 */

/**
 * The character class of a cuid as a pattern writes it: lower case letters and digits, in either order, with the digits
 * as a range or as `\d` (one or two backslashes, as a PHP string holds it)
 */
const CUID_CLASS = '\[(?:a-z0-9|0-9a-z|a-z\\\\{1,2}d|\\\\{1,2}da-z)\]';

/**
 * Whether a text of code defines a constant CUID_PATTERN or writes the pattern of a cuid itself, whatever its bounds: a
 * letter, with or without a count, then lower case letters and digits (`[a-z][a-z0-9]{23}`, `[a-z]{1}[0-9a-z]+`, ...),
 * or lower case letters and digits with a count, also in a group (`[a-z0-9]{24}`, `[a-z\d]{20,32}`,
 * `(?:[a-z0-9]){24}`, `[a-z0-9]{'.self::LENGTH.'}`). A class without a count (`[a-z0-9]+`) reads a part of a path or of
 * a name, not a cuid.
 */
function writesACuidPattern(string $code): bool
{
    return preg_match('/const\s+(?:string\s+)?CUID_PATTERN\b/', $code) === 1
        || preg_match('/\[a-z\](?:\{\d+(?:,\d*)?\})?'.CUID_CLASS.'/', $code) === 1
        || preg_match('/(?:\(\?:)?'.CUID_CLASS.'\)?\{/', $code) === 1;
}

/**
 * The PHP files of the application (app/, routes/, bootstrap/, config/ and database/) that define a constant
 * CUID_PATTERN or write the pattern itself
 *
 * @return list<string>
 */
function cuidPatternDefinitions(): array
{
    $root = dirname(__DIR__, 2);
    $found = [];

    foreach (['app', 'routes', 'bootstrap', 'config', 'database'] as $folder) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$folder, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (str_starts_with($path, 'bootstrap/cache/')) {
                continue;
            }
            if (writesACuidPattern((string) file_get_contents($file->getPathname()))) {
                $found[] = $path;
            }
        }
    }

    sort($found);

    return $found;
}

test('a cuid that the models make matches the pattern, and a text that is not a cuid does not (#1398)', function () {
    for ($i = 0; $i < 20; $i++) {
        $cuid = (new Cuid2(24))->toString();
        expect(preg_match(Constants::CUID_PATTERN, $cuid))->toBe(1, $cuid);
    }

    foreach (['', 'a', 'Abcdef', '9abcdef', 'abc-def', 'abc def', str_repeat('a', 33), "abcdef\n"] as $text) {
        expect(preg_match(Constants::CUID_PATTERN, $text))->toBe(0, var_export($text, true));
    }
});

test('the search finds the pattern of a cuid in each form that code writes it (#1398)', function (string $code) {
    expect(writesACuidPattern($code))->toBeTrue();
})->with([
    'the constant' => ["public const string CUID_PATTERN = '/x/';"],
    'a constant without a type' => ["const CUID_PATTERN = '/x/';"],
    'the bounds of the constant' => ["'/\\A[a-z][a-z0-9]{1,31}\\z/'"],
    'a fixed length' => ["'/^[a-z][a-z0-9]{23}$/'"],
    'no upper bound' => ["'/^[a-z][a-z0-9]{2,}$/'"],
    'one or more' => ["'/^[a-z][a-z0-9]+$/'"],
    'the digits first' => ["'/^[a-z][0-9a-z]*$/'"],
    'the digits as \\d' => ["'/^[a-z][a-z\\d]{24}$/'"],
    'the digits as \\d in a string with escapes' => ['"/^[a-z][a-z\\\\d]{24}$/"'],
    'the digits as \\d first' => ["'/^[\\da-z]{24}$/'"],
    'letters and digits with a length' => ["'/^[a-z0-9]{24}$/'"],
    'letters and digits with bounds' => ["'/^[0-9a-z]{20,32}$/'"],
    'a length from a constant' => ["'[a-z0-9]{'.self::LENGTH.'}'"],
    'a constraint of a route' => ["->where('member', '[a-z0-9]{24}')"],
    'a validation rule' => ["'regex:/^[a-z][a-z0-9]{23}$/'"],
    'a count on the letter' => ["'/^[a-z]{1}[a-z0-9]+$/'"],
    'bounds on the letter' => ["'/^[a-z]{1,1}[a-z0-9]{23}$/'"],
    'a class in a group with a count' => ["'/^(?:[a-z0-9]){24}$/'"],
    'a check constraint of a migration' => ["DB::statement(\"ALTER TABLE x ADD CONSTRAINT y CHECK (cuid ~ '^[a-z][a-z0-9]{23}$')\");"],
]);

test('the search leaves the patterns that are not a cuid (#1398)', function (string $code) {
    expect(writesACuidPattern($code))->toBeFalse();
})->with([
    'a read of the constant' => ['preg_match(Constants::CUID_PATTERN, $value)'],
    'a slug' => ["'/\\A[a-z0-9-]+\\z/'"],
    'slugs with dots' => ["'/\\A[a-z0-9-]+(?:\\.[a-z0-9-]+)*\\z/'"],
    'a path of an upload' => ["'#uploads/[a-z0-9]+/\\d{4}/\\d{2}/([a-z0-9]+)(?:-\\d+)?\\.(?:webp|png)#i'"],
    'the extension of a file' => ["'/\\.([a-z0-9]+)\$/i'"],
    'a token of letters of both cases' => ["'[A-Za-z0-9]{'.self::TOKEN_LENGTH.'}'"],
]);

test('the pattern of a cuid has one definition, in Constants (#1398)', function () {
    expect(cuidPatternDefinitions())->toBe(['app/Constants.php']);
});
