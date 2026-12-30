<?php

namespace App\Exceptions;

use Exception;

/**
 * The recorder did not do what a person asked (#1939): the message says it to them. The answer is 503
 */
final class RecordingException extends Exception {}
