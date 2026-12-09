<?php

declare(strict_types=1);

namespace Sculdoc\Client\Tests;

use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * PSR-18 client of the tests: answers each "METHOD path" with its handler and records the requests.
 */
final class FakeHttpClient implements ClientInterface
{
	/** @var list<RequestInterface> */
	public array $requests = [];

	/**
	 * @param array<string, \Closure(RequestInterface=): ResponseInterface> $routes
	 */
	public function __construct(private array $routes)
	{
	}

	public function sendRequest(RequestInterface $request): ResponseInterface
	{
		$this->requests[] = $request;
		$key = $request->getMethod() . ' ' . $request->getUri()->getPath();
		$handler = $this->routes[$key] ?? null;
		if ($handler === null) {
			return new Response(418, [], "unexpected request {$key}");
		}

		return $handler($request);
	}

	/**
	 * @param array<mixed>|object $body
	 * @param array<string, string> $headers
	 *
	 * @return \Closure(RequestInterface=): ResponseInterface
	 */
	public static function json(int $status, array|object $body, array $headers = []): \Closure
	{
		return static fn (?RequestInterface $request = null): ResponseInterface => new Response(
			$status,
			['Content-Type' => 'application/json'] + $headers,
			json_encode($body, JSON_THROW_ON_ERROR),
		);
	}

	/**
	 * @return array<mixed>
	 */
	public function body(int $index): array
	{
		$request = $this->requests[$index];
		$request->getBody()->rewind();
		$decoded = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
		self::assertArray($decoded);

		return $decoded;
	}

	/**
	 * @phpstan-assert array<mixed> $value
	 */
	private static function assertArray(mixed $value): void
	{
		if (!is_array($value)) {
			throw new \UnexpectedValueException('not a JSON object');
		}
	}
}
