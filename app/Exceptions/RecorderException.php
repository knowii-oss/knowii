<?php

namespace App\Exceptions;

use Exception;

/**
 * The recorder did not do what the application asked (#1938, ADR 0094). The message never holds the secret, a place or the text of an
 * answer.
 */
abstract class RecorderException extends Exception {}
