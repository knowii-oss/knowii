<?php

use App\Constants;

test('the hint under a new password says the length that the server asks for', function () {
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/libs/common/src/lib/constants.ts');

    expect($source)->toContain('export const MIN_LENGTH_USER_PASSWORD = '.Constants::MIN_LENGTH_USER_PASSWORD.';');
});
