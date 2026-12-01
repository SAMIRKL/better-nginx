<?php

namespace App\Services\Certificates;

/**
 * Refused or failed for a reason the admin can act on (domain doesn't point
 * here, certificate in use...). The message is shown as is.
 */
class CertificateException extends \RuntimeException
{
    public function __construct(string $message, public readonly array $log = [])
    {
        parent::__construct($message);
    }
}
