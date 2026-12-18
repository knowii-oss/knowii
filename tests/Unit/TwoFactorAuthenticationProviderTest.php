<?php

use App\Support\TwoFactorAuthenticationProvider;
use Laravel\Fortify\TwoFactorAuthenticationProvider as FortifyTwoFactorAuthenticationProvider;

/*
 * App\Support\TwoFactorAuthenticationProvider::verify() follows the verify() of Fortify step by step, and a failure of the
 * cache ends the request. This test holds the checksum of the body of the verify() of Fortify that it follows.
 *
 * When it fails, an update of laravel/fortify changed that method. Read the new body in
 * vendor/laravel/fortify/src/TwoFactorAuthenticationProvider.php, bring the verify() of the application in line with it
 * (every step of Fortify, and still no catch around the read and the write of the cache), run
 * tests/Feature/TwoFactorCodeCheckTest.php, then write the new checksum here.
 */

// laravel/fortify 1.45.0
const FORTIFY_VERIFY_CHECKSUM = 'e8081a911e4d628956d09f1b5cc2cbf35d57c648a954760de403e585eb0be30b';

test('the check of a code of the application follows the verify() of Fortify', function () {
    $method = new ReflectionMethod(FortifyTwoFactorAuthenticationProvider::class, 'verify');
    $file = file((string) $method->getFileName());
    expect($file)->toBeArray();
    $body = implode('', array_slice((array) $file, (int) $method->getStartLine() - 1, (int) $method->getEndLine() - (int) $method->getStartLine() + 1));

    expect(hash('sha256', $body))->toBe(FORTIFY_VERIFY_CHECKSUM);
});

test('the application overrides verify(), and only verify()', function () {
    $class = new ReflectionClass(TwoFactorAuthenticationProvider::class);
    $own = array_values(array_map(
        static fn (ReflectionMethod $method): string => $method->getName(),
        array_filter($class->getMethods(), static fn (ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() === TwoFactorAuthenticationProvider::class),
    ));

    expect($class->isSubclassOf(FortifyTwoFactorAuthenticationProvider::class))->toBeTrue()
        ->and($own)->toBe(['verify']);
});
