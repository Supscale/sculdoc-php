<?php

declare(strict_types=1);

namespace Sculdoc\Client\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Sculdoc\Client\Exception\ConflictException;
use Sculdoc\Client\Generated\Model\SignEnvelopeStatus;
use Sculdoc\Client\Generated\Model\SignPreset;
use Sculdoc\Client\Generated\Model\SignRecipientInput;
use Sculdoc\Client\SculdocClient;

final class SignTest extends TestCase
{
	private static function client(FakeHttpClient $http): SculdocClient
	{
		$factory = new Psr17Factory();

		return new SculdocClient('https://api.test', 'sk_sign', $http, $factory, $factory, static function (): void {
		});
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function recipient(string $id, string $key): array
	{
		return [
			'id' => $id, 'key' => $key, 'name' => 'Ada Example', 'email' => 'ada@example.com', 'phone' => null,
			'role' => 'signer', 'routingOrder' => 1, 'level' => 'simple', 'verifications' => ['email_link'],
			'phoneSource' => null, 'status' => 'pending', 'sentAt' => null, 'viewedAt' => null, 'consentedAt' => null,
			'signedAt' => null, 'declinedAt' => null, 'declineReason' => null, 'identification' => null,
			'otpBlocked' => false, 'attestation' => null, 'appearance' => null, 'reassignedAt' => null,
			'nextReminderAt' => null,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function envelope(string $status = 'draft'): array
	{
		return [
			'id' => 'env_1', 'title' => 'Service agreement', 'message' => null, 'status' => $status,
			'signingOrder' => 'parallel', 'locale' => 'fr', 'expiresInDays' => 30, 'expiresAt' => null,
			'reminderDays' => [2, 5],
			'document' => ['originalSha256' => 'ab', 'preparedSha256' => null, 'finalSha256' => null, 'proofSha256' => null, 'pages' => 1, 'bytes' => 1024],
			'policyVersion' => '1.0', 'documentType' => null, 'documentCountry' => null, 'levelAcknowledged' => false,
			'createdBy' => ['type' => 'api_key', 'id' => 'key_1'], 'createdAt' => '2026-12-01T10:00:00.000Z',
			'sentAt' => null, 'completedAt' => null, 'declinedAt' => null, 'expiredAt' => null, 'canceledAt' => null,
			'cancelReason' => null, 'recipients' => [self::recipient('rcp_1', 'client')],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function placed(): array
	{
		return self::envelope() + [
			'fields' => [[
				'id' => 'fld_1', 'recipientId' => 'rcp_1', 'type' => 'signature', 'page' => 0,
				'box' => [10, 10, 200, 60], 'source' => 'anchor', 'name' => null,
			]],
			'placement' => ['pageSizes' => [], 'pdfFields' => [], 'anchors' => [], 'warnings' => []],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function verification(?string $verdict): array
	{
		return [
			'document' => ['sha256' => 'ab', 'bytes' => 1024, 'pages' => 1], 'verdict' => $verdict, 'trusted' => false,
			'level' => null, 'changesAfterLastSignature' => null, 'signatures' => [], 'record' => null,
			'mandate' => null,
		];
	}

	/**
	 * Parts of a multipart body by name: their headers (lowercase names) and their content.
	 *
	 * @return array<string, array{headers: array<string, string>, content: string}>
	 */
	private static function parts(RequestInterface $request): array
	{
		if (preg_match('/^multipart\/form-data; boundary=(.+)$/', $request->getHeaderLine('Content-Type'), $m) !== 1) {
			self::fail('not a multipart body');
		}
		$request->getBody()->rewind();
		$body = (string) $request->getBody();
		self::assertStringEndsWith("--{$m[1]}--\r\n", $body);
		$parts = [];
		foreach (array_slice(explode("--{$m[1]}", $body), 1, -1) as $raw) {
			[$head, $content] = explode("\r\n\r\n", substr($raw, 2), 2);
			$headers = [];
			foreach (explode("\r\n", $head) as $line) {
				[$name, $value] = explode(': ', $line, 2);
				$headers[strtolower($name)] = $value;
			}
			if (preg_match('/ name="([^"]+)"/', $headers['content-disposition'] ?? '', $n) !== 1) {
				self::fail('a part without a name');
			}
			$parts[$n[1]] = ['headers' => $headers, 'content' => substr($content, 0, -2)];
		}

		return $parts;
	}

	public function testCreateUploadsThePdfAndTheOptionsAsMultipart(): void
	{
		$http = new FakeHttpClient(['POST /v1/sign/envelopes' => FakeHttpClient::json(201, self::placed())]);
		$pdf = "%PDF-1.7\r\n\x00\xff binary";
		$draft = self::client($http)->sign()->create($pdf, 'service "agreement".pdf', [
			'title' => 'Service agreement',
			'documentType' => 'service-agreement',
			'message' => null,
			'recipients' => [
				['key' => 'client', 'name' => 'Ada Example', 'email' => 'ada@example.com', 'verifications' => ['email_link', 'email_code'], 'phone' => null],
				new SignRecipientInput(['key' => 'provider', 'name' => 'Grace Example', 'email' => 'grace@example.com', 'preset' => SignPreset::SIMPLE]),
			],
			'keepDocuments' => false,
		]);
		self::assertSame('env_1', $draft->getId());
		self::assertSame(SignEnvelopeStatus::DRAFT, $draft->getStatus());
		self::assertSame('anchor', $draft->getFields()[0]->getSource());
		$request = $http->requests[0];
		self::assertSame('https://api.test/v1/sign/envelopes', (string) $request->getUri());
		self::assertSame('sk_sign', $request->getHeaderLine('x-api-key'));
		self::assertSame('application/json', $request->getHeaderLine('Accept'));
		$parts = self::parts($request);
		self::assertSame(['envelope', 'document'], array_keys($parts));
		self::assertSame('form-data; name="envelope"', $parts['envelope']['headers']['content-disposition']);
		self::assertSame(
			[
				'title' => 'Service agreement',
				'documentType' => 'service-agreement',
				'recipients' => [
					['key' => 'client', 'name' => 'Ada Example', 'email' => 'ada@example.com', 'verifications' => ['email_link', 'email_code']],
					['key' => 'provider', 'name' => 'Grace Example', 'email' => 'grace@example.com', 'preset' => 'simple'],
				],
				'keepDocuments' => false,
			],
			json_decode($parts['envelope']['content'], true, 512, JSON_THROW_ON_ERROR),
		);
		self::assertSame(
			'form-data; name="document"; filename="service %22agreement%22.pdf"',
			$parts['document']['headers']['content-disposition'],
		);
		self::assertSame('application/pdf', $parts['document']['headers']['content-type']);
		self::assertSame($pdf, $parts['document']['content']);
	}

	public function testFromRenderSendsTheRenderIdAsJson(): void
	{
		$http = new FakeHttpClient(['POST /v1/sign/envelopes' => FakeHttpClient::json(201, ['status' => 'sent'] + self::placed())]);
		$sent = self::client($http)->sign()->fromRender('r_1', [
			'title' => 'certificate v1',
			'recipients' => [['key' => 'client', 'name' => 'Ada Example', 'email' => 'ada@example.com', 'preset' => 'simple']],
			'send' => true,
			'anchors' => [],
		]);
		self::assertSame(SignEnvelopeStatus::SENT, $sent->getStatus());
		self::assertSame('application/json', $http->requests[0]->getHeaderLine('Content-Type'));
		$http->requests[0]->getBody()->rewind();
		self::assertSame(
			'{"title":"certificate v1","recipients":[{"key":"client","name":"Ada Example","email":"ada@example.com","preset":"simple"}],"send":true,"anchors":{},"renderId":"r_1"}',
			(string) $http->requests[0]->getBody(),
		);
	}

	public function testRoutesOfAnEnvelope(): void
	{
		$http = new FakeHttpClient([
			'POST /v1/sign/envelopes/env%201/cancel' => FakeHttpClient::json(200, ['status' => 'canceled'] + self::envelope()),
			'POST /v1/sign/envelopes/env_1/cancel' => FakeHttpClient::json(200, ['status' => 'canceled'] + self::envelope()),
			'POST /v1/sign/envelopes/env_1/remind' => FakeHttpClient::json(200, ['reminded' => 2]),
			'GET /v1/sign/envelopes' => FakeHttpClient::json(200, ['items' => [self::envelope('sent')], 'nextCursor' => 'c2']),
			'GET /v1/sign/envelopes/env_1/document' => static fn () => new Response(200, ['Content-Type' => 'application/pdf'], "%PDF-1.7\x00"),
			'GET /v1/sign/envelopes/env_1/pages/2' => static fn () => new Response(200, ['Content-Type' => 'image/png'], "\x89PNG"),
			'POST /v1/sign/envelopes/env_1/recipients/rcp%2F1/otp/unblock' => FakeHttpClient::json(200, self::envelope('sent')),
			'POST /v1/sign/envelopes/env_1/recipients/rcp_1/signing-url' => FakeHttpClient::json(201, ['url' => 'https://sign.test/s/abc', 'expiresAt' => '2026-12-01T11:00:00.000Z']),
			'POST /v1/sign/envelopes/env_1/recipients/rcp_1/reassign' => FakeHttpClient::json(200, self::envelope('sent')),
			'POST /v1/sign/envelopes/env_1/send' => FakeHttpClient::json(200, self::envelope('sent')),
			'PUT /v1/sign/envelopes/env_1/fields' => FakeHttpClient::json(200, self::placed()),
			'DELETE /v1/sign/envelopes/env_1' => static fn () => new Response(204),
		]);
		$sign = self::client($http)->sign();
		self::assertSame(SignEnvelopeStatus::CANCELED, $sign->cancel('env 1', 'Example')->getStatus());
		self::assertSame(['reason' => 'Example'], $http->body(0));
		$sign->cancel('env_1');
		self::assertSame(['reason' => null], $http->body(1));
		self::assertSame(2, $sign->remind('env_1', ['rcp_1', 'rcp_2'])->getReminded());
		self::assertSame(['recipientIds' => ['rcp_1', 'rcp_2']], $http->body(2));
		$sign->remind('env_1');
		self::assertSame('', (string) $http->requests[3]->getBody());
		$page = $sign->list(status: 'sent', q: 'Ada Example', limit: 10);
		self::assertSame('c2', $page->getNextCursor());
		self::assertSame('status=sent&q=Ada%20Example&limit=10', $http->requests[4]->getUri()->getQuery());
		self::assertSame("%PDF-1.7\x00", $sign->document('env_1', 'prepared'));
		self::assertSame('version=prepared', $http->requests[5]->getUri()->getQuery());
		self::assertSame('application/pdf', $http->requests[5]->getHeaderLine('Accept'));
		$sign->document('env_1');
		self::assertSame('version=final', $http->requests[6]->getUri()->getQuery());
		self::assertSame("\x89PNG", $sign->page('env_1', 2, 600));
		self::assertSame('width=600', $http->requests[7]->getUri()->getQuery());
		self::assertSame('image/png', $http->requests[7]->getHeaderLine('Accept'));
		$sign->unblockOtp('env_1', 'rcp/1');
		self::assertSame('https://api.test/v1/sign/envelopes/env_1/recipients/rcp%2F1/otp/unblock', (string) $http->requests[8]->getUri());
		$link = $sign->signingUrl('env_1', 'rcp_1');
		self::assertSame('https://sign.test/s/abc', $link->getUrl());
		$sign->reassign('env_1', 'rcp_1', 'ada@example.org');
		self::assertSame(['email' => 'ada@example.org'], $http->body(10));
		$sign->send('env_1');
		$sign->setFields('env_1', ['fields' => [['recipient' => 'client', 'page' => 0, 'box' => [10, 10, 200, 60]]]]);
		self::assertSame(['fields' => [['recipient' => 'client', 'page' => 0, 'box' => [10, 10, 200, 60]]]], $http->body(12));
		$sign->delete('env_1');
		self::assertSame('DELETE', $http->requests[13]->getMethod());
	}

	public function testChangeADraftBeforeItIsSent(): void
	{
		$http = new FakeHttpClient(['PATCH /v1/sign/envelopes/env_1' => FakeHttpClient::json(200, self::placed())]);
		$sign = self::client($http)->sign();
		$sign->update('env_1', ['title' => 'Devis v2', 'recipients' => [['id' => 'rcp_1', 'name' => 'Ada', 'email' => 'ada@example.com']]]);
		self::assertSame('PATCH', $http->requests[0]->getMethod());
		self::assertSame('https://api.test/v1/sign/envelopes/env_1', (string) $http->requests[0]->getUri());
		self::assertSame(['title' => 'Devis v2', 'recipients' => [['id' => 'rcp_1', 'name' => 'Ada', 'email' => 'ada@example.com']]], $http->body(0));
	}

	public function testVerifyAPdfOrADigest(): void
	{
		$http = new FakeHttpClient(['POST /v1/sign/public/verify' => FakeHttpClient::json(200, self::verification('unsigned'))]);
		$sign = self::client($http)->sign();
		self::assertSame('unsigned', $sign->verify('%PDF-1.7')->getVerdict());
		$parts = self::parts($http->requests[0]);
		self::assertSame(['document'], array_keys($parts));
		self::assertSame('form-data; name="document"; filename="document.pdf"', $parts['document']['headers']['content-disposition']);
		self::assertSame('%PDF-1.7', $parts['document']['content']);
		$sign->verifyDigest('env_1', 'ab');
		self::assertSame('application/json', $http->requests[1]->getHeaderLine('Content-Type'));
		self::assertSame(['envelopeId' => 'env_1', 'sha256' => 'ab'], $http->body(1));
	}

	public function testASignErrorIsTyped(): void
	{
		$http = new FakeHttpClient([
			'POST /v1/sign/envelopes/env_1/send' => FakeHttpClient::json(409, [
				'error' => ['code' => 'sign.not_draft', 'message' => 'the envelope is not a draft'],
				'requestId' => 'req_9',
			]),
		]);
		try {
			self::client($http)->sign()->send('env_1');
			self::fail('a canceled envelope is not sent again');
		} catch (ConflictException $e) {
			self::assertSame(409, $e->status);
			self::assertSame('sign.not_draft', $e->errorCode);
			self::assertSame('req_9', $e->requestId);
		}
	}
}
