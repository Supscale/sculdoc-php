<?php

declare(strict_types=1);

namespace Sculdoc\Client\Exception;

use Sculdoc\Client\Issue;

/**
 * Any non-2xx answer of the API; the subclasses type the statuses a caller handles differently.
 *
 * `getCode()` returns the HTTP status, like `$status`.
 */
class ApiException extends SculdocException
{
	/**
	 * @param int $status HTTP status
	 * @param string $errorCode Stable machine code, e.g. `data.invalid` (catalogue in the API reference); `http.<status>`
	 *     when the answer has no error body
	 * @param string $errorMessage English message, meant for logs
	 * @param list<Issue> $issues Validation issues, each with its JSON path
	 * @param string|null $requestId Id of the request, to quote to support
	 */
	public function __construct(
		public readonly int $status,
		public readonly string $errorCode,
		public readonly string $errorMessage,
		public readonly array $issues = [],
		public readonly ?string $requestId = null,
	) {
		$details = '';
		foreach ($issues as $issue) {
			$details .= "\n  {$issue->path}: {$issue->message}";
		}
		parent::__construct("{$errorCode} ({$status}): {$errorMessage}{$details}", $status);
	}
}
