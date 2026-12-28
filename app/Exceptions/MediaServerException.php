<?php

namespace App\Exceptions;

use Exception;

/**
 * The media server did not do what the application asked (#1930, ADR 0092). A caller that tries again catches this class: the
 * removal of a person is tried until the media server answers. The message never holds a secret, a place or the text of an answer.
 */
abstract class MediaServerException extends Exception {}
