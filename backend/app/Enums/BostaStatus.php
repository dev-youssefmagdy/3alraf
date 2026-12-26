<?php

namespace App\Enums;

/** How sending an order to Bosta ended. UNKNOWN = the request went out and no clear answer came back, so the delivery may exist. */
enum BostaStatus: string
{
    case SENDING = 'sending';
    case SENT = 'sent';
    case FAILED = 'failed';
    case UNKNOWN = 'unknown';
}
