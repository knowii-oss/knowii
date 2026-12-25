<?php

/*
 * The numbers of the mails "Against the law" (#1394, ADR 0081): each name that an operator finds in `.env.example` is the
 * name that `config/mail.php` reads, with the same default. The files are read as text, never the environment.
 */

test('config/mail.php reads each number of the mails "Against the law" of .env.example, with its default', function () {
    $root = dirname(__DIR__, 2);
    preg_match_all('/^(MAIL_ILLEGAL_REPORTS_\w+)=(\d+)$/m', (string) file_get_contents($root.'/.env.example'), $example);
    preg_match_all("/'(per_\w+)' => env\('(MAIL_ILLEGAL_REPORTS_\w+)', (\d+)\)/", (string) file_get_contents($root.'/config/mail.php'), $config);

    expect(array_combine($example[1], $example[2]))->toBe(array_combine($config[2], $config[3]))
        ->and(array_combine($config[1], $config[2]))->toBe([
            'per_account_per_day' => 'MAIL_ILLEGAL_REPORTS_PER_ACCOUNT_PER_DAY',
            'per_instance_per_day' => 'MAIL_ILLEGAL_REPORTS_PER_INSTANCE_PER_DAY',
        ]);
});
