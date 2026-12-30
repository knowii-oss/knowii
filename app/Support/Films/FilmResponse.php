<?php

namespace App\Support\Films;

use App\Constants;
use App\Exceptions\StorageUnavailableException;
use App\Models\Replay;
use App\Support\Files\FilePlaces;
use App\Support\PlainText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * One request for a stored film (#1937, ADR 0096). The caller asked the right, for this request: a player asks for a film part by
 * part, so a right that ends stops the film at its next part.
 *
 * Who sends the bytes is the setting `REPLAYS_SENT_BY`. `web-server`: the answer has no body and names the film to the web
 * server in front, so a long film holds no PHP process. Empty: PHP sends a part itself (FilmPart).
 *
 * The path comes from the row and from nothing else, and it must have the form of the paths that the writers make.
 */
final class FilmResponse
{
    public const string SENT_BY_WEB_SERVER = 'web-server';

    /** What the web server reads. WARNING: aligned with docker/production/Caddyfile and SELF_HOSTING.md */
    public const string HEADER = 'X-Accel-Redirect';

    /** The address of the folder of the films for the web server alone. WARNING: aligned as HEADER */
    public const string ADDRESS = '/_films/';

    /** The same for the folder of the added places (#1943): /_places/<place>/films/<community>/<name>.mp4. WARNING: aligned as HEADER */
    public const string ADDRESS_OF_PLACES = '/_places/';

    /** WARNING: aligned as HEADER */
    public const string FILE_PATTERN = '/\A[A-Za-z0-9]{1,80}\.mp4\z/';

    private const string TYPE = 'video/mp4';

    /**
     * The value of `REPLAYS_SENT_BY`. A wrong one stops the start: with it, no film would play
     */
    public static function sentBy(string|bool|null $value): ?string
    {
        return match ($value) {
            null, '' => null,
            self::SENT_BY_WEB_SERVER => self::SENT_BY_WEB_SERVER,
            default => throw new InvalidArgumentException('REPLAYS_SENT_BY is "'.self::SENT_BY_WEB_SERVER.'" or empty.'),
        };
    }

    /**
     * The words for the operator, or null: an instance in production that stores a film lets its web server send it
     */
    public static function problem(): ?string
    {
        return app()->isProduction() && config('replays.sent_by') === null && Replay::query()->whereNotNull('path')->exists()
            ? 'set REPLAYS_SENT_BY='.self::SENT_BY_WEB_SERVER.', with the locations /_films/ and /_places/ in the web server (SELF_HOSTING.md, "Films of replays")'
            : null;
    }

    /**
     * Which film this is, as one short text in its address: the parts of two films never mix in one player. Null: no film
     */
    public static function version(?Replay $film): ?string
    {
        return $film?->path === null ? null : substr(hash('sha256', $film->path), 0, 16);
    }

    public static function isVersion(Replay $film, string $version): bool
    {
        return hash_equals((string) self::version($film), $version);
    }

    /**
     * @param  ?string  $downloadAs  The name of the file for a download. Null: to play it
     */
    public static function of(Request $request, Replay $film, ?string $downloadAs = null): Response
    {
        $file = self::file($film);
        if ($file === null) {
            // The row says that there is a film. The operator reads which one, the person reads that there is none
            Log::error('A stored film cannot be sent', ['replay' => $film->cuid, 'disk' => $film->disk, 'path' => $film->path]);
            abort(404);
        }
        [$address, $path] = $file;
        $headers = [
            'Content-Type' => self::TYPE,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Accept-Ranges' => 'bytes',
            ...($downloadAs === null ? [] : ['Content-Disposition' => self::attachment($downloadAs)]),
        ];

        return config('replays.sent_by') === self::SENT_BY_WEB_SERVER && $address !== null
            // The proxy in front of the web server passes the film on, and writes it to no temporary file
            ? response('', 200, [...$headers, self::HEADER => $address, 'X-Accel-Buffering' => 'no'])
            : new FilmPart($path, $headers);
    }

    /**
     * The address of the film for the web server, and its real path. Null: another form of path, another place than this server, no
     * file, a file that the application cannot read, or a file that is not in the folder of the films. The web server follows a link,
     * so the film behind one has no address
     *
     * @return array{?string, string}|null
     *
     * @throws StorageUnavailableException
     */
    private static function file(Replay $film): ?array
    {
        // films/<cuid of the community>/<letters and digits>.mp4
        $parts = explode('/', (string) $film->path);
        if (count($parts) !== 3 || $parts[0] !== MediaDisk::FILMS || preg_match(Constants::CUID_PATTERN, $parts[1]) !== 1 || preg_match(self::FILE_PATTERN, $parts[2]) !== 1) {
            return null;
        }
        // A place that is closed answers for itself: "no film" is said only when it is true
        $stored = FilePlaces::readablePath((string) $film->disk, (string) $film->path);
        if ($stored === null) {
            return null;
        }
        // The folder of the films of today can be a link of the operator. On an added place no part of the path is one
        $isAdded = FilePlaces::isAdded((string) $film->disk);
        $above = FilePlaces::pathOnThisServer((string) $film->disk, $isAdded ? '' : MediaDisk::FILMS);
        [$folder, $path] = [$above === null ? false : realpath($above), realpath($stored)];

        return match (true) {
            $folder !== false && $path === implode(DIRECTORY_SEPARATOR, [$folder, ...($isAdded ? $parts : [$parts[1], $parts[2]])]) => [self::addressOf((string) $film->disk, $parts[1].'/'.$parts[2]), $path],
            // It is there, behind a link
            $isAdded => throw FilePlaces::notGiven((string) $film->disk, (string) $film->path),
            default => null,
        };
    }

    /**
     * Null: a disk that the operator wrote into config/filesystems.php. The web server does not know its folder, so the application sends
     * the film
     */
    private static function addressOf(string $place, string $film): ?string
    {
        return match (true) {
            $place === MediaDisk::DISK => self::ADDRESS.$film,
            FilePlaces::isAdded($place) => self::ADDRESS_OF_PLACES.$place.'/'.MediaDisk::FILMS.'/'.$film,
            default => null,
        };
    }

    /**
     * One line of plain text without a sign of a path, and a name in plain letters for an old browser
     */
    private static function attachment(string $title): string
    {
        $name = Str::squish((string) preg_replace('#[/\\\\"%]+#u', ' ', PlainText::oneLine($title) ?? ''));
        $plain = Str::squish((string) preg_replace('#[^\x20-\x7E]|[/\\\\"%]#', '', Str::ascii($name)));

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, ($name === '' ? 'film' : mb_substr($name, 0, 150)).'.mp4', ($plain === '' ? 'film' : substr($plain, 0, 150)).'.mp4');
    }
}
