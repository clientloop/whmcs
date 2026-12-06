<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs;

enum AttemptOutcome: string
{
    /** No usable answer: the charge may or may not have been taken. */
    case Unknown = 'unknown';
    /** ClientLoop took the charge and returned a payment. */
    case Accepted = 'accepted';
    /** ClientLoop answered that the charge was refused. */
    case Refused = 'refused';
    /** The request was rejected before anything was charged. */
    case Failed = 'failed';
    /** An accepted charge whose payment was later canceled. */
    case Canceled = 'canceled';
}
