<?php

declare(strict_types=1);

namespace Sculdoc\Client\Exception;

/**
 * A webhook delivery whose signature or timestamp does not check out.
 */
class WebhookSignatureException extends SculdocException
{
}
