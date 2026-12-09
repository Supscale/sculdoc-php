<?php

declare(strict_types=1);

namespace Sculdoc\Client;

/**
 * Payload of the events of Sculdoc Sign (`envelope.*`, `recipient.*`): the envelope, and the recipient (`recipient.*`,
 * `envelope.viewed`), the reason (`recipient.declined`, `envelope.canceled`) or the digests (`envelope.completed`).
 * Read it with {@see WebhookEvent::signData()}.
 */
final readonly class SignWebhookData
{
	/**
	 * @param string $envelopeId Id of the envelope
	 * @param string $title Title of the envelope
	 * @param string $status State of the envelope after the event: `sent`, `completed`, `declined`, `expired` or
	 *     `canceled`
	 * @param string|null $recipientId Recipient of the event (`recipient.*`, `envelope.viewed`)
	 * @param string|null $email E-mail address of that recipient
	 * @param string|null $reason Reason of a refusal or a cancelation (`recipient.declined`, `envelope.canceled`)
	 * @param string|null $finalSha256 SHA-256 of the final document (`envelope.completed`)
	 * @param string|null $proofSha256 SHA-256 of the evidence file (`envelope.completed`)
	 */
	public function __construct(
		public string $envelopeId,
		public string $title,
		public string $status,
		public ?string $recipientId = null,
		public ?string $email = null,
		public ?string $reason = null,
		public ?string $finalSha256 = null,
		public ?string $proofSha256 = null,
	) {
	}

	/**
	 * The payload of a Sign event; a field absent or of another type is empty (the required ones) or null.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		$string = static fn (string $key): ?string => is_string($data[$key] ?? null) ? $data[$key] : null;

		return new self(
			$string('envelopeId') ?? '',
			$string('title') ?? '',
			$string('status') ?? '',
			$string('recipientId'),
			$string('email'),
			$string('reason'),
			$string('finalSha256'),
			$string('proofSha256'),
		);
	}
}
