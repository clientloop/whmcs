<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs;

enum PaymentVerdict: string
{
    case Paid = 'paid';
    case Pending = 'pending';
    case Canceled = 'canceled';
    /** The payment is not the one this install expected. Never apply it. */
    case Mismatch = 'mismatch';
}
