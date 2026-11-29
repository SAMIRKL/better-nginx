<?php

namespace App\Services\Nginx\Parser;

use RuntimeException;

class SyntaxError extends RuntimeException
{
    public function __construct(string $message, public int $errLine, public int $errColumn)
    {
        parent::__construct($message);
    }
}
