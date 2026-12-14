<?php

namespace App\Exceptions;

class IdempotencyConflictException extends WalletException
{
    public function __construct(
        string $message = 'This Idempotency-Key was already used with different parameters.'
    ) {
        parent::__construct($message);
    }
}
