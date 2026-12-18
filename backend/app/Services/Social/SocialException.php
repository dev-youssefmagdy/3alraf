<?php

namespace App\Services\Social;

use RuntimeException;

/** A platform refused a call, or an account is not usable. The message is safe to show (never contains a token). */
class SocialException extends RuntimeException {}
