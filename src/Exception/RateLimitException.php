<?php

declare(strict_types=1);

namespace Sculdoc\Client\Exception;

use Sculdoc\Client\Issue;

/**
 * 429: rate limit of the key or quota of the organization.
 */
class RateLimitException extends ApiException
{
	/**
	 * @param list<Issue> $issues
	 * @param int|null $retryAfter Seconds before the same request may succeed; null when waiting does not help (e.g.
	 *     storage full) or the API does not tell
	 */
	public function __construct(
		int $status,
		string $errorCode,
		string $errorMessage,
		array $issues = [],
		?string $requestId = null,
		public readonly ?int $retryAfter = null,
	) {
		parent::__construct($status, $errorCode, $errorMessage, $issues, $requestId);
	}
}
