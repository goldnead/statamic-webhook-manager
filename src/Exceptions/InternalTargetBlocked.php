<?php

namespace Goldnead\WebhookManager\Exceptions;

use RuntimeException;

class InternalTargetBlocked extends RuntimeException
{
    public function __construct(string $host)
    {
        parent::__construct(
            "Blocked: {$host} is an internal address. Set WEBHOOK_MANAGER_ALLOW_INTERNAL_TARGETS=true to allow internal targets."
        );
    }
}
