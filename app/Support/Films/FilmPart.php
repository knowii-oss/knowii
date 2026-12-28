<?php

namespace App\Support\Films;

use App\Support\ByteSizes;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * A film that PHP sends itself (#1937): on a computer of a developer, in the tests, and on an instance whose web server does not.
 *
 * A player asks for "from here to the end", and one PHP process would send until then. The answer to a range can be shorter
 * (RFC 9110, 15.3.7): this one has 2 MB at most, and the player asks for the next part. A request without a range is a download:
 * it gets the whole film.
 */
final class FilmPart extends BinaryFileResponse
{
    public const int MAX_BYTES = 2 * ByteSizes::MB;

    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(string $path, array $headers)
    {
        parent::__construct($path, 200, $headers, public: false);
    }

    public function prepare(Request $request): static
    {
        $size = (int) $this->getFile()->getSize();
        if ($size > 0 && preg_match('/^bytes=(\d*)-(\d*)$/i', (string) $request->headers->get('Range'), $range) === 1 && $range[1].$range[2] !== '') {
            // "-500" is the last 500 bytes
            $start = $range[1] === '' ? max(0, $size - (int) $range[2]) : (int) $range[1];
            $end = $range[1] === '' || $range[2] === '' ? $size - 1 : (int) $range[2];
            if ($end - $start >= self::MAX_BYTES) {
                $request = $request->duplicate();
                $request->headers->set('Range', 'bytes='.$start.'-'.($start + self::MAX_BYTES - 1));
            }
        }

        return parent::prepare($request);
    }
}
