<?php

use App\Enums\KnowiiNotificationEmailPause;
use App\Enums\KnowiiNotificationEmailRhythm;

/*
 * The rhythms and the pauses of the notification email (#1393, ADR 0084) are written twice: in the enums of the server and
 * in constants.ts for the screens. The two lists are equal.
 */
test('the rhythms and the pauses of constants.ts are the ones of the server (#1393)', function (string $constant, array $values) {
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/libs/common/src/lib/constants.ts');

    expect($source)->toContain('export const '.$constant." = ['".implode("', '", $values)."'] as const;");
})->with([
    'the rhythms' => ['NOTIFICATION_EMAIL_RHYTHMS', KnowiiNotificationEmailRhythm::toStringArray()],
    'the pauses' => ['NOTIFICATION_EMAIL_PAUSES', KnowiiNotificationEmailPause::toStringArray()],
]);
