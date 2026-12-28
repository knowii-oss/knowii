<?php

use App\Constants;
use App\Support\Rooms\RoomWebhook;
use Tests\TestCase;

/*
 * The messages that a real media server wrote while the contract test ran (#1931): tools/test/rooms.sh keeps them, and gives them in
 * ROOMS_TEST_MESSAGES. Without them the test is skipped. The cases of a wrong message are in tests/Feature/RoomWebhookTest.php.
 */

uses(TestCase::class);

test('the messages of a real media server have a signature of the application, for their own text only', function () {
    $kept = (string) base64_decode((string) getenv('ROOMS_TEST_MESSAGES'), true);
    if ($kept === '') {
        test()->markTestSkipped('No messages: run bash tools/test/rooms.sh');
    }
    config()->set('rooms.api_key', (string) getenv('ROOMS_TEST_API_KEY'));
    config()->set('rooms.api_secret', (string) getenv('ROOMS_TEST_API_SECRET'));

    // The script keeps the end of a long list: the first one can be a part of a message
    $kept = (string) strstr($kept, 'POST /webhooks/rooms ');
    $seen = [];
    while (preg_match('~^POST (\S+) HTTP/1\.1\r\n(.*?)\r\n\r\n~s', $kept, $head) === 1) {
        preg_match('/^Content-Length: (\d+)$/mi', str_replace("\r", '', $head[2]), $length);
        preg_match('/^Authorization: (\S+)$/mi', str_replace("\r", '', $head[2]), $signature);
        $body = substr($kept, strlen($head[0]), (int) $length[1]);
        $kept = substr($kept, strlen($head[0]) + (int) $length[1]);

        // Not the message itself in a failure: it holds values of the media server
        expect($head[1])->toBe('/webhooks/rooms')
            ->and(RoomWebhook::isSigned($signature[1], $body))->toBeTrue()
            ->and(RoomWebhook::isSigned($signature[1], $body.' '))->toBeFalse()
            ->and(strlen($body))->toBeLessThan(Constants::ROOMS_WEBHOOK_MAX_BODY_BYTES);
        $message = json_decode($body, true);
        expect(is_string($message['room']['name'] ?? null))->toBeTrue();
        $seen[] = $message['event'];
    }

    expect($seen)->toContain('participant_joined')
        ->and($seen)->toContain('room_finished')
        ->and(array_diff($seen, ['participant_joined', 'participant_left', 'participant_connection_aborted', 'room_finished']))->toBe([]);
});
