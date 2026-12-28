<?php

namespace App\Http\Controllers\Webhooks;

use App\Constants;
use App\Http\Controllers\Controller;
use App\Support\Rooms\RoomWebhook;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The webhook of the media server (#1931, ADR 0092). Public, with no session, no CSRF token and no token ability (the proof is the
 * signature of the call), and limited per IP address. The media server calls it inside the Docker network.
 *
 * - 404 on an instance without live rooms, by the middleware of the feature;
 * - 413 with an empty body for a body over Constants::ROOMS_WEBHOOK_MAX_BODY_BYTES, before any check;
 * - 401 with an empty body for any call that is not valid: no detail;
 * - 200 with an empty body for a valid call, also for a room that has no open session.
 */
class RoomWebhookController extends Controller
{
    final public function store(Request $request): Response
    {
        $body = $request->getContent();
        if (strlen($body) > Constants::ROOMS_WEBHOOK_MAX_BODY_BYTES) {
            return response('', Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        if (! RoomWebhook::isSigned((string) $request->headers->get('Authorization'), $body)) {
            return response('', Response::HTTP_UNAUTHORIZED);
        }
        RoomWebhook::lookAgain($body);

        return response('');
    }
}
