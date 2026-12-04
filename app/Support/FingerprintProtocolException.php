<?php

namespace App\Support;

use RuntimeException;

final class FingerprintProtocolException extends RuntimeException
{
    public function __construct(public readonly string $phase, public readonly string $reason, string $detail)
    {
        parent::__construct('ZK '.$phase.': '.$detail);
    }
}
