<?php

namespace App\Support;

use App\Support\Films\FilmMakerCheck;
use App\Support\Films\FilmsCheck;
use App\Support\Films\FilmSettings;
use App\Support\Rooms\RecorderCheck;
use Throwable;

/**
 * The check `media` of `app:health` (#1937, #1938, #1939): the films, the recorder and the film maker. Each part runs on an instance that has it, and a problem
 * of one never hides the one of the other.
 */
final class MediaCheck
{
    public const string NOTHING_TO_CHECK = 'This instance stores no film and has no recordings. Nothing was checked.';

    public static function applies(): bool
    {
        return FilmsCheck::applies() || RecorderCheck::applies();
    }

    /**
     * Every problem in one line, or null
     */
    public static function problem(): ?string
    {
        $problems = [
            ...(FilmsCheck::applies() ? self::ask(static fn (): array => app(FilmsCheck::class)->problems()) : []),
            ...(RecorderCheck::applies() ? self::ask(static fn (): array => app(RecorderCheck::class)->problems()) : []),
            ...(RecorderCheck::applies() && FilmSettings::areSet() ? self::ask(static fn (): array => app(FilmMakerCheck::class)->problems()) : []),
        ];

        $last = array_pop($problems);
        $before = array_map(static fn (string $problem): string => (str_ends_with($problem, '?') ? $problem : rtrim($problem, '.').'.').' Also: ', $problems);

        return $last === null ? null : implode('', $before).$last;
    }

    /**
     * @param  callable(): list<string>  $problems
     * @return list<string>
     */
    private static function ask(callable $problems): array
    {
        try {
            return $problems();
        } catch (Throwable $exception) {
            return [$exception->getMessage()];
        }
    }
}
