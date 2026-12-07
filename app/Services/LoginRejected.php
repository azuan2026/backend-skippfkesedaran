<?php

namespace App\Services;

use RuntimeException;

class LoginRejected extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
