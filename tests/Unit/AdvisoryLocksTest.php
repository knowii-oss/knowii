<?php

use App\Support\AdvisoryLocks;

/*
 * The first keys of the advisory locks are in one class, and each one is another number (#1932)
 */

test('each advisory lock has a number of its own, and no other class writes one', function () {
    $locks = new ReflectionClass(AdvisoryLocks::class)->getConstants();
    expect($locks)->not->toBeEmpty()->and(array_unique($locks))->toHaveCount(count($locks));

    $callers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app', FilesystemIterator::SKIP_DOTS)) as $file) {
        $code = $file->getExtension() === 'php' ? php_strip_whitespace($file->getPathname()) : '';
        if (preg_match('/pg_\w*advisory\w*/', $code) !== 1) {
            continue;
        }
        $callers[] = $file->getBasename('.php');
        // The number is a value of the statement, or it is in the text of a constant
        expect(preg_match_all('/pg_\w*advisory\w*\(/', $code))->toBe(preg_match_all('/pg_\w*advisory\w*\(\'\.AdvisoryLocks::[A-Z_]+\.\', /', $code) + preg_match_all('/pg_\w*advisory\w*\(\?, \?\)[^;]*?\[(?:AdvisoryLocks::[A-Z_]+|self::LOCK_\w+),/', $code), $file->getFilename())
            ->and(preg_match('/const int LOCK_\w+ = (?!AdvisoryLocks::)/', str_replace(['const int LOCK_SECONDS', 'const int LOCK_WAIT_SECONDS'], '', $code)))->toBe(0, $file->getFilename());
    }
    sort($callers);
    expect($callers)->toBe(['ArticleImages', 'BuildSearch', 'CheckPlace', 'FinishFilms', 'ImportAudience', 'InvitationMailCaps', 'NewLines', 'RoomSlots']);
});
