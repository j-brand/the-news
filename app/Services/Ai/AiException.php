<?php

namespace App\Services\Ai;

use RuntimeException;
use Throwable;

/**
 * A Claude call that gave no usable answer. With `$spent` the API answered
 * (and billed) but the answer was cut off, refused or not valid JSON; asking
 * again with the same input would most likely fail the same way.
 */
class AiException extends RuntimeException
{
    public function __construct(string $message, ?Throwable $previous = null, public readonly ?AiResult $spent = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
