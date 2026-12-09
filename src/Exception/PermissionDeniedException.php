<?php

declare(strict_types=1);

namespace Sculdoc\Client\Exception;

/**
 * 403: the API key may not do this (access, folder scope, allowed IPs) or the plan does not include the feature.
 */
class PermissionDeniedException extends ApiException
{
}
