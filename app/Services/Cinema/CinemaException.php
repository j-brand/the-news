<?php

namespace App\Services\Cinema;

use RuntimeException;

/**
 * A source (the cinema's website, Wikidata, KinoCheck) did not answer or not
 * as expected; what is stored stays.
 */
class CinemaException extends RuntimeException {}
