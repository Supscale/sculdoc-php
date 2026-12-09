<?php

declare(strict_types=1);

namespace Sculdoc\Client;

/**
 * A verified event of a webhook delivery or a job callback.
 */
final readonly class WebhookEvent
{
	/**
	 * @param string $id Id of the event; dedupe on it, a delivery may be retried
	 * @param string $type `job.completed`, `job.failed`, `job.lost`, `version.published`, `version.deprecated`,
	 *     `import.completed`, `import.failed`, `library.version.published`, `conformance.failed`; Sculdoc Sign:
	 *     `envelope.sent`, `envelope.viewed`, `recipient.signed`, `recipient.declined`, `envelope.completed`,
	 *     `envelope.expired`, `envelope.canceled`; seal mandates: `seal_mandate.activated`, `seal_mandate.canceled`,
	 *     `seal_mandate.revoked`, `seal_mandate.expired`
	 * @param string $createdAt When the event occurred (ISO 8601)
	 * @param string $organizationId Organization the event belongs to
	 * @param array<string, mixed> $data Payload of the event, depending on its type
	 */
	public function __construct(
		public string $id,
		public string $type,
		public string $createdAt,
		public string $organizationId,
		public array $data,
	) {
	}

	/**
	 * Whether the event is one of Sculdoc Sign (`envelope.*`, `recipient.*`), whose payload {@see signData()} reads.
	 */
	public function isSignEvent(): bool
	{
		return str_starts_with($this->type, 'envelope.') || str_starts_with($this->type, 'recipient.');
	}

	/**
	 * The payload of an event of Sculdoc Sign, typed.
	 *
	 * @throws \LogicException The event is not one of Sculdoc Sign ({@see isSignEvent()})
	 */
	public function signData(): SignWebhookData
	{
		if (!$this->isSignEvent()) {
			throw new \LogicException("{$this->type} is not an event of Sculdoc Sign");
		}

		return SignWebhookData::fromArray($this->data);
	}
}
