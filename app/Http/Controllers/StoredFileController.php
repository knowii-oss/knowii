<?php

namespace App\Http\Controllers;

use App\Support\Files\FileAddress;
use App\Support\Files\StoredFiles;
use App\Support\Files\TextAddresses;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A stored image that the web server did not find in `public/files` (#1945, ADR 0098): it is on another disk of this server, or
 * the link is missing. Who has the address gets the image, as from the web server. Outside the group `web`: no session, no cookie.
 */
class StoredFileController extends Controller
{
    /**
     * One address has one content, so a browser keeps an image for 30 days, and a proxy for one day
     *
     * WARNING: aligned with docker/production/Caddyfile and SELF_HOSTING.md
     */
    public const string KEEP = 'public, max-age=2592000, s-maxage=86400';

    public function show(Request $request, string $path): Response
    {
        $place = StoredFiles::find($path);
        $file = $place === null ? null : StoredFiles::onThisServer($place);
        if ($file === null) {
            return self::noFile();
        }

        $response = new BinaryFileResponse($file, 200, ['Content-Type' => StoredFiles::type($path), 'Cache-Control' => self::KEEP]);
        $response->setEtag(dechex((int) filemtime($file)).'-'.dechex((int) filesize($file)));
        // The browser has this file already: a 304 without a body
        $response->isNotModified($request);

        return $response;
    }

    /**
     * An address of before ADR 0098 (`/storage/...`) leads to the one of now, for good (ADR 0100). It can be in every text that a person
     * wrote, and in another site. The target is `/files/` and the path of an image, and nothing of the request besides
     *
     * @param  string  $path  The whole path of the address, from `storage/` on
     */
    public function before(string $path): Response
    {
        $path = Str::after($path, TextAddresses::BEFORE.'/');

        return StoredFiles::isAddress($path)
            ? response('', 301, ['Location' => FileAddress::of($path), 'Cache-Control' => self::KEEP])
            : self::noFile();
    }

    private static function noFile(): Response
    {
        return response("This file does not exist.\n", 404, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
