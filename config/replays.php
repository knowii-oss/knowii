<?php

use App\Support\Films\FilmResponse;

/*
 * The stored films of the replays (#1937, ADR 0096, SELF_HOSTING.md, "Films of replays").
 */

return [
    // Who sends the bytes of a film, after the application asked the right: "web-server" (Caddy or nginx, with their part of the
    // configuration; the production image sets it), or empty: PHP itself, in short parts
    'sent_by' => FilmResponse::sentBy(env('REPLAYS_SENT_BY')),
];
