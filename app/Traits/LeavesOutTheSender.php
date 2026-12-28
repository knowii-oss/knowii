<?php

namespace App\Traits;

use Illuminate\Support\Facades\Broadcast;

/**
 * For a live update with InteractsWithSockets: the page that made the change does not get it back. It sent the id of its live
 * connection in the `X-Socket-ID` header of its request (the API client). A request without a live connection, or a value that is
 * not the id of one, leaves no page out
 */
trait LeavesOutTheSender
{
    private function leaveOutTheSender(): static
    {
        $socket = Broadcast::socket();
        $this->socket = is_string($socket) && preg_match('/\A\d+\.\d+\z/', $socket) === 1 ? $socket : null;

        return $this;
    }
}
