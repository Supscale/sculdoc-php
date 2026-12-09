<?php

declare(strict_types=1);

namespace Sculdoc\Client\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sculdoc\Client\Exception\WebhookSignatureException;
use Sculdoc\Client\Webhooks;

final class WebhooksTest extends TestCase
{
	private const SECRET = 'whsec_test';
	private const NOW = 1_800_000_000;
	private const BODY = '{"id":"evt_1","type":"job.completed","createdAt":"2026-11-28T10:00:00.000Z","organizationId":"org_1","data":{"jobId":"job_1"}}';

	private static function sign(string $secret, int $t, string $body): string
	{
		return "t={$t},v1=" . hash_hmac('sha256', "{$t}.{$body}", $secret);
	}

	public function testASignedDeliveryReturnsItsEvent(): void
	{
		$event = Webhooks::verify(self::SECRET, self::sign(self::SECRET, self::NOW, self::BODY), self::BODY, now: self::NOW);
		self::assertSame('evt_1', $event->id);
		self::assertSame('job.completed', $event->type);
		self::assertSame('org_1', $event->organizationId);
		self::assertSame(['jobId' => 'job_1'], $event->data);
	}

	public function testASignEventHasItsTypedPayload(): void
	{
		$body = '{"id":"evt_2","type":"envelope.completed","createdAt":"2026-12-01T10:00:00.000Z","organizationId":"org_1",'
			. '"data":{"envelopeId":"env_1","title":"Service agreement","status":"completed","finalSha256":"aa","proofSha256":"bb"}}';
		$event = Webhooks::verify(self::SECRET, self::sign(self::SECRET, self::NOW, $body), $body, now: self::NOW);
		self::assertTrue($event->isSignEvent());
		$data = $event->signData();
		self::assertSame('env_1', $data->envelopeId);
		self::assertSame('Service agreement', $data->title);
		self::assertSame('completed', $data->status);
		self::assertSame('aa', $data->finalSha256);
		self::assertSame('bb', $data->proofSha256);
		self::assertNull($data->recipientId);
		self::assertNull($data->reason);
		$job = Webhooks::verify(self::SECRET, self::sign(self::SECRET, self::NOW, self::BODY), self::BODY, now: self::NOW);
		self::assertFalse($job->isSignEvent());
		$this->expectException(\LogicException::class);
		$job->signData();
	}

	/**
	 * @return iterable<string, array{string|null, string}>
	 */
	public static function forgeries(): iterable
	{
		$tampered = str_replace('job_1', 'job_2', self::BODY);
		yield 'tampered body' => [self::sign(self::SECRET, self::NOW, self::BODY), $tampered];
		yield 'another secret' => [self::sign('whsec_other', self::NOW, self::BODY), self::BODY];
		yield 'old timestamp' => [self::sign(self::SECRET, self::NOW - 301, self::BODY), self::BODY];
		yield 'future timestamp' => [self::sign(self::SECRET, self::NOW + 301, self::BODY), self::BODY];
		yield 'malformed header' => ['v1=abc', self::BODY];
		yield 'no header' => [null, self::BODY];
		yield 'not an envelope' => [self::sign(self::SECRET, self::NOW, '[1]'), '[1]'];
	}

	#[DataProvider('forgeries')]
	public function testForgeriesAndReplaysAreRefused(?string $header, string $body): void
	{
		$this->expectException(WebhookSignatureException::class);
		Webhooks::verify(self::SECRET, $header, $body, now: self::NOW);
	}
}
