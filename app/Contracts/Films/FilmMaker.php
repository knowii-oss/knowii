<?php

namespace App\Contracts\Films;

use App\Exceptions\FilmMakerException;
use App\Exceptions\FilmMakerRejectedException;
use App\Support\Films\FilmMakerHealth;
use App\Support\Films\FilmOrder;
use App\Support\Films\FilmState;
use InvalidArgumentException;

/**
 * What the application asks of the film maker (#1939, ADR 0094). The order says who is in the film, file by file. The film maker decides
 * who is seen when, and has no rights of its own. The page documentation/architecture/film-maker.md has every answer.
 *
 * Every state names the sum of the order that it is about: an answer about another order is never taken for this one.
 *
 * Every call throws FilmMakerException when it gets no answer or a refusal. No call is tried again here. Two implementations:
 * App\Support\Films\HttpFilmMaker, and Tests\Fakes\FakeFilmMaker in memory. The same test runs against both
 * (tests/Unit/FilmMakerContractTest.php).
 */
interface FilmMaker
{
    /**
     * Make this film. The same order again changes nothing and gives the state. Another order for the same film ends the work on the first
     * one, and deletes each piece that the new one does not need
     *
     * @param  string  $film  The name of the film and of its folder
     *
     * @throws FilmMakerRejectedException Busy: it makes the film `film`. Space: its disk is too full. File: a file of the order is not there
     * @throws FilmMakerException|InvalidArgumentException
     */
    public function make(string $film, FilmOrder $order): FilmState;

    /**
     * The state, or null when the film maker does not know the film: it never got an order for it, it was stopped, or the film maker started
     * again while it made it
     *
     * @throws FilmMakerException|InvalidArgumentException
     */
    public function state(string $film): ?FilmState;

    /**
     * After this call nothing works on the film, and nothing writes in its folder. The pieces stay for the next order. A film that is done
     * stays too
     *
     * @throws FilmMakerException|InvalidArgumentException
     */
    public function stop(string $film): void;

    /**
     * @throws FilmMakerException
     */
    public function health(): FilmMakerHealth;
}
