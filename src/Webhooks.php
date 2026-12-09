<?php

declare(strict_types=1);

namespace Sculdoc\Client;

use Sculdoc\Client\Exception\WebhookSignatureException;

/**
 * Verification of webhook deliveries and job callbacks.
 *
 * Each delivery is a POST of a JSON envelope signed with HMAC-SHA256 over `<timestamp>.<raw body>`, in the header
 * `X-Sculdoc-Signature: t=<unix seconds>,v1=<hex>`. Check the signature on the raw body, before any JSON parsing,
 * refuse old timestamps (replays) and dedupe on the event id: deliveries may be retried.
 */
final class Webhooks
{
	/** Name of the header carrying the signature of a delivery. */
	public const SIGNATURE_HEADER = 'X-Sculdoc-Signature';

	/**
	 * Verifies a delivery and returns its event.
	 *
	 * @param string $secret The `whsec_…` secret of the subscription, or the callback secret of the organization for
	 *     the `callbackUrl` of a job
	 * @param string|null $signatureHeader Value of the `X-Sculdoc-Signature` header
	 * @param string $body The raw body, as received (e.g. `file_get_contents('php://input')`)
	 * @param int $tolerance Largest accepted gap between the timestamp of the signature and now, in seconds
	 * @param int|null $now Current time in unix seconds (tests)
	 *
	 * @throws WebhookSignatureException Malformed header, timestamp out of tolerance, signature mismatch or body that
	 *     is not an event envelope
	 */
	public static function verify(
		string $secret,
		?string $signatureHeader,
		string $body,
		int $tolerance = 300,
		?int $now = null,
	): WebhookEvent {
		$fields = [];
		foreach (explode(',', $signatureHeader ?? '') as $part) {
			$pair = explode('=', $part, 2);
			if (count($pair) === 2) {
				$fields[trim($pair[0])] = trim($pair[1]);
			}
		}
		$t = $fields['t'] ?? '';
		$v1 = strtolower($fields['v1'] ?? '');
		if (!ctype_digit($t) || $v1 === '') {
			throw new WebhookSignatureException('malformed signature header');
		}
		if (abs(($now ?? time()) - (int) $t) > $tolerance) {
			throw new WebhookSignatureException('timestamp out of tolerance');
		}
		// hash_equals compares in constant time
		if (!hash_equals(hash_hmac('sha256', "{$t}.{$body}", $secret), $v1)) {
			throw new WebhookSignatureException('signature mismatch');
		}
		try {
			$envelope = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new WebhookSignatureException('the body is not JSON', 0, $e);
		}
		if (!is_array($envelope) || !isset($envelope['id']) || !is_string($envelope['id'])) {
			throw new WebhookSignatureException('the body is not an event envelope');
		}
		$string = static fn (string $key): string => is_string($envelope[$key] ?? null) ? $envelope[$key] : '';
		$data = $envelope['data'] ?? [];
		/** @var array<string, mixed> $data */
		$data = is_array($data) ? $data : [];

		return new WebhookEvent($envelope['id'], $string('type'), $string('createdAt'), $string('organizationId'), $data);
	}
}
