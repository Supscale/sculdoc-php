<?php

declare(strict_types=1);

namespace Sculdoc\Client;

/**
 * A validation issue: the JSON path of the value at fault and an English message.
 */
final readonly class Issue
{
	/**
	 * @param string $path JSON path of the value at fault, e.g. `$.customer.name`
	 * @param string $message English description of the issue, for logs
	 * @param string|null $code Stable code of the issue, when the API gives one
	 */
	public function __construct(
		public string $path,
		public string $message,
		public ?string $code = null,
	) {
	}
}
