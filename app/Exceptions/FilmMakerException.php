<?php

namespace App\Exceptions;

use Exception;

/**
 * The film maker did not do what the application asked (#1939). The message never holds the secret, a name or the text of an answer.
 */
abstract class FilmMakerException extends Exception {}
