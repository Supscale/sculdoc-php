<?php

declare(strict_types=1);

namespace Sculdoc\Client;

use Psr\Http\Message\ResponseInterface;
use Sculdoc\Client\Exception\ApiException;
use Sculdoc\Client\Exception\AuthenticationException;
use Sculdoc\Client\Exception\BadRequestException;
use Sculdoc\Client\Exception\ConflictException;
use Sculdoc\Client\Exception\GoneException;
use Sculdoc\Client\Exception\NotFoundException;
use Sculdoc\Client\Exception\PermissionDeniedException;
use Sculdoc\Client\Exception\RateLimitException;
use Sculdoc\Client\Exception\ValidationException;
use Sculdoc\Client\Generated\Model\Render;
use Sculdoc\Client\Generated\ObjectSerializer;

/**
 * Typed exception of a non-2xx answer of the API.
 *
 * @internal
 */
final class ApiErrors
{
	private const BY_STATUS = [
		400 => BadRequestException::class,
		401 => AuthenticationException::class,
		403 => PermissionDeniedException::class,
		404 => NotFoundException::class,
		409 => ConflictException::class,
		410 => GoneException::class,
		422 => ValidationException::class,
	];

	/**
	 * Body of an error answer: `{ "error": { "code", "message", "issues", "retryAfter" }, "requestId" }`, and the
	 * `render` beside the error of `document.not_retained`.
	 */
	public static function fromResponse(ResponseInterface $response): ApiException
	{
		$status = $response->getStatusCode();
		$code = "http.{$status}";
		$message = "HTTP {$status}";
		$issues = [];
		$requestId = null;
		$retryAfter = null;
		$body = (string) $response->getBody();
		$parsed = json_decode($body, true);
		$error = is_array($parsed) ? ($parsed['error'] ?? null) : null;
		if (is_array($parsed) && is_array($error) && is_string($error['code'] ?? null) && is_string($error['message'] ?? null)) {
			$code = $error['code'];
			$message = $error['message'];
			foreach (is_array($error['issues'] ?? null) ? $error['issues'] : [] as $issue) {
				if (is_array($issue)) {
					$issues[] = new Issue(
						is_string($issue['path'] ?? null) ? $issue['path'] : '$',
						is_string($issue['message'] ?? null) ? $issue['message'] : '',
						is_string($issue['code'] ?? null) ? $issue['code'] : null,
					);
				}
			}
			$requestId = is_string($parsed['requestId'] ?? null) ? $parsed['requestId'] : null;
			$retryAfter = is_int($error['retryAfter'] ?? null) ? $error['retryAfter'] : null;
		}
		if ($status === 429) {
			$header = $response->getHeaderLine('Retry-After');
			if ($retryAfter === null && ctype_digit($header) && (int) $header > 0) {
				$retryAfter = (int) $header;
			}

			return new RateLimitException($status, $code, $message, $issues, $requestId, $retryAfter);
		}
		if ($status === 410) {
			return new GoneException($status, $code, $message, $issues, $requestId, self::render($body));
		}
		$class = self::BY_STATUS[$status] ?? ApiException::class;

		return new $class($status, $code, $message, $issues, $requestId);
	}

	/**
	 * The render beside the error of `document.not_retained`, if it reads as one.
	 */
	private static function render(string $body): ?Render
	{
		try {
			$parsed = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}
		$raw = $parsed instanceof \stdClass ? ($parsed->render ?? null) : null;
		if (!$raw instanceof \stdClass) {
			return null;
		}
		try {
			$render = ObjectSerializer::deserialize($raw, Render::class);
		} catch (\InvalidArgumentException | \TypeError) {
			return null;
		}

		return $render instanceof Render ? $render : null;
	}
}
