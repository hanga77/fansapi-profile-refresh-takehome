<?php

namespace App\Upstream;

final class InvalidPayload extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
