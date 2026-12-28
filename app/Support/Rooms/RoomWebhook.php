<?php

namespace App\Support\Rooms;

use App\Jobs\CheckRoomPlaces;
use App\Models\RoomSession;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use stdClass;
use Throwable;

/**
 * A message of the media server (#1931, ADR 0092): somebody came or went, or a room ended. It says one thing only: look at this
 * session again. Our server then asks the media server, so a message that comes late, twice or never gives the same rows.
 *
 * The media server signs with the key and the secret of the application: a token that holds the hash of the body. Both are checked
 * before the body is read. Nothing of a message goes to a log, a job or an error.
 */
final class RoomWebhook
{
    /**
     * The media server and the application can be on two machines
     */
    private const int LEEWAY_SECONDS = 60;

    /**
     * Whether the media server of this instance wrote this body
     */
    public static function isSigned(string $signature, string $body): bool
    {
        $leeway = JWT::$leeway;
        $timestamp = JWT::$timestamp;
        try {
            JWT::$leeway = self::LEEWAY_SECONDS;
            JWT::$timestamp = now()->getTimestamp();
            $claims = JWT::decode($signature, new Key(config()->string('rooms.api_secret'), 'HS256'));
        } catch (Throwable) {
            return false;
        } finally {
            JWT::$leeway = $leeway;
            JWT::$timestamp = $timestamp;
        }

        // A place is signed with the same secret: it has no hash, and it always ends
        return ($claims->iss ?? null) === config()->string('rooms.api_key')
            && is_numeric($claims->exp ?? null)
            && is_string($claims->sha256 ?? null)
            && hash_equals(base64_encode(hash('sha256', $body, true)), $claims->sha256);
    }

    /**
     * Look again at the open session of the room that the message names. One value of it is read
     */
    public static function lookAgain(string $body): void
    {
        $message = json_decode($body);
        $room = $message instanceof stdClass && ($message->room ?? null) instanceof stdClass ? ($message->room->name ?? null) : null;
        $session = is_string($room) && mb_check_encoding($room, 'UTF-8') && ! str_contains($room, chr(0))
            ? RoomSession::query()->open()->where('room_name', $room)->first()
            : null;
        if ($session !== null) {
            CheckRoomPlaces::dispatch($session->cuid);
        }
    }
}
