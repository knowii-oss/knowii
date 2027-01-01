<?php

use App\Support\Rooms\RecordingNotice;
use Tests\TestCase;

uses(TestCase::class);

/*
 * The notice before a yes to a recording (#1939, ADR 0095). A yes counts for the words that the person read, so other words need another
 * version: change NUMBER in RecordingNotice, and then the two values here.
 */

test('other words of the notice have another version', function () {
    config()->set('retention.recording_parts_days', 30);
    $words = RecordingNotice::words();
    unset($words['version']);

    expect([RecordingNotice::version(), hash('sha256', json_encode($words, JSON_THROW_ON_ERROR))])->toBe([
        '2-30',
        '41ebf695062b98668fb44d1581a0df8054400e3f00f8ed0093658d7f0d99e114',
    ]);
});

test('the version says how long the raw files stay, because the notice promises it', function () {
    config()->set('retention.recording_parts_days', 14);

    expect(RecordingNotice::version())->toBe('2-14')
        ->and(RecordingNotice::words()['texts'][1])->toContain('The raw files go after 14 days at most.');
    config()->set('retention.recording_parts_days', 1);
    expect(RecordingNotice::words()['texts'][1])->toContain('after 1 day at most.');
});
