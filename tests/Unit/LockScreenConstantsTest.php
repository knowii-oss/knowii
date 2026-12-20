<?php

use App\Constants;

/*
 * The limits of a lock screen (#1421, ADR 0082) are written twice: in App\Constants for the server and in constants.ts for
 * the editor. The two must hold the same numbers, or the editor takes a value that the server refuses.
 */

/**
 * The number of a constant of constants.ts: a whole number, or a product of whole numbers (`10 * 1024 * 1024`)
 */
function lockScreenConstantOfClient(string $name): ?int
{
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/libs/common/src/lib/constants.ts');
    if (preg_match('/^export const '.preg_quote($name, '/').' = ([0-9_ *]+);$/m', $source, $m) !== 1) {
        return null;
    }

    return (int) array_product(array_map(static fn (string $factor): int => (int) str_replace('_', '', trim($factor)), explode('*', $m[1])));
}

test('the editor and the server hold the same limits of a lock screen', function (string $client, int $server) {
    expect(lockScreenConstantOfClient($client))->toBe($server, $client);
})->with([
    'the title' => ['MAX_LENGTH_LOCK_SCREEN_TITLE', Constants::MAX_LENGTH_LOCK_SCREEN_TITLE],
    'the text' => ['MAX_LENGTH_LOCK_SCREEN_BODY', Constants::MAX_LENGTH_LOCK_SCREEN_BODY],
    'the image description' => ['MAX_LENGTH_LOCK_SCREEN_IMAGE_ALT', Constants::MAX_LENGTH_LOCK_SCREEN_IMAGE_ALT],
    'the number of ways in' => ['MAX_LOCK_SCREEN_WAYS_IN', Constants::MAX_LOCK_SCREEN_WAYS_IN],
    'the name of a way in' => ['MAX_LENGTH_WAY_IN_NAME', Constants::MAX_LENGTH_WAY_IN_NAME],
    'the short text of a way in' => ['MAX_LENGTH_WAY_IN_TEXT', Constants::MAX_LENGTH_WAY_IN_TEXT],
    'the link of a way in' => ['MAX_LENGTH_SPACE_URL', Constants::MAX_LENGTH_SPACE_URL],
    'the size of an image' => ['MAX_UPLOAD_SIZE_BYTES', Constants::MAX_UPLOAD_SIZE_KILOBYTES * 1024],
]);
