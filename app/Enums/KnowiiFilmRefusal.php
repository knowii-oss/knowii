<?php

namespace App\Enums;

/**
 * Why the film maker did not take an order (#1939). The values are its words
 */
enum KnowiiFilmRefusal: string
{
    /**
     * It makes another film now
     */
    case Busy = 'busy';
    /**
     * The disk of the server is too full
     */
    case Space = 'space';
    /**
     * A file of the order is not on the disk
     */
    case File = 'file';
    /**
     * A value that it does not accept, or a word of a newer film maker
     */
    case Other = 'other';
}
