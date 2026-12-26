<?php

namespace App\Services\Social;

use RuntimeException;

/** A platform refused a call, or an account is not usable. The message is safe to show (never contains a token); the code is the HTTP status. */
class SocialException extends RuntimeException
{
    /** Meta's own error code; 1 and 2 (unknown / temporary error) come with any HTTP status. */
    public ?int $graphCode = null;

    /** The platform clearly said no. After any other error it may have done what it was asked. */
    public function isRefusal(): bool
    {
        return $this->getCode() < 500 && ! in_array($this->graphCode, [1, 2], true);
    }
}
