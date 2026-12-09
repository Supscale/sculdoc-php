<?php

declare(strict_types=1);

namespace Sculdoc\Client\Exception;

use Sculdoc\Client\Generated\Model\Render;
use Sculdoc\Client\Issue;

/**
 * 410: archived version, document deleted by the retention policy (`document.expired`), or not kept as its caller
 * asked (`document.not_retained`).
 */
class GoneException extends ApiException
{
	/**
	 * @param list<Issue> $issues
	 * @param Render|null $render `document.not_retained`: the render, with its manifest and the SHA-256 of the PDF;
	 *     null otherwise
	 */
	public function __construct(
		int $status,
		string $errorCode,
		string $errorMessage,
		array $issues = [],
		?string $requestId = null,
		public readonly ?Render $render = null,
	) {
		parent::__construct($status, $errorCode, $errorMessage, $issues, $requestId);
	}
}
