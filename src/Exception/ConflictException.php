<?php

declare(strict_types=1);

namespace Sculdoc\Client\Exception;

/**
 * 409: conflict with the current state (idempotency key reused with another request, concurrent publication…).
 */
class ConflictException extends ApiException
{
}
