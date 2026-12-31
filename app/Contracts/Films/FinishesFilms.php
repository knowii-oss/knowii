<?php

namespace App\Contracts\Films;

interface FinishesFilms
{
    /**
     * Store each film that the film maker has made
     *
     * @return ?int How many were stored. Null: another run is at work
     */
    public function finish(): ?int;
}
