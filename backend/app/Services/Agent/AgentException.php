<?php

namespace App\Services\Agent;

use RuntimeException;

class AgentException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'agent_error',
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function unavailable(string $why): self
    {
        return new self('Better Nginx agent is not reachable: ' . $why, 'agent_unavailable');
    }
}
