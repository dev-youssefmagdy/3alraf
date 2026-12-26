<?php

namespace App\Exceptions;

use RuntimeException;

/** A call to Bosta did not succeed. The message is for the admin's screen: Bosta's own words or ours, never the key or the request. */
class BostaException extends RuntimeException
{
    /** @param bool $refused Bosta answered with a clear no, so nothing was created; false = the result is not known */
    public function __construct(string $message, public readonly bool $refused)
    {
        parent::__construct($message);
    }
}
