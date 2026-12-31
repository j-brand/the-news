<?php

namespace App\Services\Cinema;

use RuntimeException;

/**
 * A source (the cinema's website, Wikidata, KinoCheck, TMDB) did not answer or
 * not as expected; what is stored stays. The code is the HTTP status, if any.
 */
class CinemaException extends RuntimeException {}
