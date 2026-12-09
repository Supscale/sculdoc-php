<?php

declare(strict_types=1);

namespace Sculdoc\Client\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Sculdoc\Client\Exception\ApiException;
use Sculdoc\Client\Exception\GoneException;
use Sculdoc\Client\Exception\ImportFailedException;
use Sculdoc\Client\Exception\JobFailedException;
use Sculdoc\Client\Exception\JobTimeoutException;
use Sculdoc\Client\Exception\NotFoundException;
use Sculdoc\Client\Exception\RateLimitException;
use Sculdoc\Client\Exception\SculdocException;
use Sculdoc\Client\Exception\ValidationException;
use Sculdoc\Client\Generated\Model\Warning;
use Sculdoc\Client\SculdocClient;

final class ClientTest extends TestCase
{
	/** @var list<Warning> */
	private array $warnings = [];

	private function client(FakeHttpClient $http): SculdocClient
	{
		$factory = new Psr17Factory();

		return new SculdocClient(
			'https://api.test/',
			'sk_test',
			$http,
			$factory,
			$factory,
			function (Warning $w): void {
				$this->warnings[] = $w;
			},
		);
	}

	/**
	 * @param array<string, string>|null $error
	 *
	 * @return array<string, mixed>
	 */
	private static function job(string $status, ?array $error = null): array
	{
		return [
			'id' => 'job_1', 'status' => $status, 'queue' => 'light', 'templateId' => 'tpl_1', 'version' => 3,
			'profile' => 'standard', 'callerType' => 'api_key', 'callerId' => 'key_1', 'idempotencyKey' => null,
			'callbackUrl' => null, 'renderId' => null, 'error' => $error, 'output' => 'zip', 'progress' => null,
			'createdAt' => '2026-11-28T10:00:00.000Z', 'startedAt' => null, 'finishedAt' => null,
			'retention' => ['mode' => 'organization', 'days' => 30, 'until' => null, 'downloadedAt' => null],
			'addedLater' => 'a field of a newer API',
		];
	}

	public function testRenderStreamsThePdfWithWhatTheApiReported(): void
	{
		$http = new FakeHttpClient([
			'POST /v1/renders' => static fn () => new Response(200, [
				'Content-Type' => 'application/pdf',
				'X-Sculdoc-Render-Id' => 'r_1',
				'X-Sculdoc-Version-Resolved' => '3',
				'X-Sculdoc-Pages' => '2',
				'X-Sculdoc-Pdf-Sha256' => 'abc',
			], '%PDF-1.7'),
		]);
		$pdf = $this->client($http)->render(
			'invoice',
			3,
			['number' => 'INV-0042'],
			profile: 'archive',
			seal: true,
			idempotencyKey: 'INV-0042',
		);
		self::assertSame('r_1', $pdf->renderId);
		self::assertSame(3, $pdf->version);
		self::assertSame(2, $pdf->pages);
		self::assertSame('abc', $pdf->sha256);
		$path = tempnam(sys_get_temp_dir(), 'sculdoc');
		self::assertIsString($path);
		self::assertSame(8, $pdf->save($path));
		self::assertSame('%PDF-1.7', file_get_contents($path));
		unlink($path);
		$this->expectException(SculdocException::class);
		try {
			$pdf->getContents();
		} finally {
			$request = $http->requests[0];
			self::assertSame('https://api.test/v1/renders', (string) $request->getUri());
			self::assertSame('sk_test', $request->getHeaderLine('x-api-key'));
			self::assertSame('application/pdf', $request->getHeaderLine('Accept'));
			self::assertSame('INV-0042', $request->getHeaderLine('Idempotency-Key'));
			self::assertStringStartsWith('sculdoc-client-php/', $request->getHeaderLine('User-Agent'));
			$request->getBody()->rewind();
			self::assertSame(
				'{"template":"invoice","version":3,"data":{"number":"INV-0042"},"profile":"archive","seal":{}}',
				(string) $request->getBody(),
			);
		}
	}

	public function testLatestIsReportedAndAbsentFieldsStayAbsent(): void
	{
		$http = new FakeHttpClient([
			'POST /v1/renders' => static fn () => new Response(200, [
				'X-Sculdoc-Warning' => 'version.latest',
				'X-Sculdoc-Version-Resolved' => '4',
			], '%PDF'),
		]);
		$pdf = $this->client($http)->render('invoice', 'latest', sample: 'standard');
		self::assertSame('%PDF', $pdf->getContents());
		self::assertCount(1, $this->warnings);
		self::assertSame('version.latest', $this->warnings[0]->getCode());
		self::assertStringContainsString('resolved to 4', $this->warnings[0]->getMessage());
		self::assertSame(['template' => 'invoice', 'version' => 'latest', 'sample' => 'standard'], $http->body(0));
	}

	public function testRetentionIsSentAsGivenAndTheAppliedOneRead(): void
	{
		$http = new FakeHttpClient([
			'POST /v1/renders' => static fn () => new Response(200, [
				'Content-Type' => 'application/pdf',
				'X-Sculdoc-Render-Id' => 'r_2',
				'X-Sculdoc-Retention' => 'none',
			], '%PDF'),
			'POST /v1/jobs' => FakeHttpClient::json(202, self::job('queued') + ['warnings' => []]),
		]);
		$client = $this->client($http);
		self::assertSame('none', $client->render('certificate', 1, [], retention: 'none')->retention);
		$client->render('certificate', 1, [], retention: 30);
		$client->render('certificate', 1, [], retention: ['mode' => 'until_download']);
		$client->renderRequest(['template' => 'certificate', 'version' => 1, 'sample' => 'a', 'retention' => 7]);
		$client->render('certificate', 1, []);
		$client->submitJob(['template' => 'certificate', 'version' => 1, 'data' => [], 'retention' => 'until_download']);
		self::assertSame(['mode' => 'none'], $http->body(0)['retention']);
		self::assertSame(['mode' => 'days', 'days' => 30], $http->body(1)['retention']);
		self::assertSame(['mode' => 'until_download'], $http->body(2)['retention']);
		self::assertSame(['mode' => 'days', 'days' => 7], $http->body(3)['retention']);
		self::assertArrayNotHasKey('retention', $http->body(4));
		self::assertSame(['mode' => 'until_download'], $http->body(5)['retention']);
		$this->expectException(\InvalidArgumentException::class);
		$client->renderRequest(['template' => 'certificate', 'version' => 1, 'retention' => true]);
	}

	public function testRetentionIsNullWhenTheApiDoesNotReportIt(): void
	{
		$http = new FakeHttpClient(['POST /v1/renders' => static fn () => new Response(200, [], '%PDF')]);
		self::assertNull($this->client($http)->render('certificate', 1, [])->retention);
	}

	public function testADocumentNotRetainedExposesItsRender(): void
	{
		$render = [
			'id' => 'r_1', 'status' => 'succeeded', 'templateId' => 'tpl_1', 'templateSlug' => 'certificate',
			'version' => 1, 'jobId' => null, 'callerType' => 'api_key', 'callerId' => 'key_1', 'idempotencyKey' => 'k',
			'profile' => 'standard', 'pages' => 1, 'size' => 1024, 'pdfSha256' => 'ab', 'dataSha256' => 'cd',
			'durationMs' => 120, 'manifest' => ['engine' => 'typst'], 'error' => null, 'dataRetained' => false,
			'retention' => ['mode' => 'none', 'days' => null, 'until' => null, 'downloadedAt' => null],
			'documentStored' => false, 'expiredAt' => null, 'createdAt' => '2026-11-28T12:00:00.000Z',
		];
		$http = new FakeHttpClient([
			'GET /v1/documents/r_1' => FakeHttpClient::json(410, [
				'error' => ['code' => 'document.not_retained', 'message' => 'not kept', 'issues' => []],
				'requestId' => 'req_3',
				'render' => $render,
			]),
			'GET /v1/documents/r_2' => FakeHttpClient::json(410, [
				'error' => ['code' => 'document.expired', 'message' => 'deleted by the retention'],
			]),
		]);
		$client = $this->client($http);
		try {
			$client->getDocument('r_1');
			self::fail('the document is not kept');
		} catch (GoneException $e) {
			self::assertSame('document.not_retained', $e->errorCode);
			self::assertSame('req_3', $e->requestId);
			self::assertNotNull($e->render);
			self::assertSame('ab', $e->render->getPdfSha256());
			self::assertSame('none', $e->render->getRetention()->getMode());
			self::assertFalse($e->render->getDocumentStored());
		}
		try {
			$client->getDocument('r_2');
			self::fail('the document is deleted');
		} catch (GoneException $e) {
			self::assertSame('document.expired', $e->errorCode);
			self::assertNull($e->render);
		}
	}

	public function testJobsAreWaitedWithBackoff(): void
	{
		$polls = 0;
		$http = new FakeHttpClient([
			'POST /v1/jobs' => FakeHttpClient::json(202, self::job('queued') + ['warnings' => []]),
			'GET /v1/jobs/job_1' => static function () use (&$polls) {
				++$polls;

				return FakeHttpClient::json(200, self::job($polls === 3 ? 'succeeded' : 'running'))();
			},
		]);
		$job = $this->client($http)->runJob(
			[
				'template' => 'certificate',
				'version' => 1,
				'items' => [['data' => ['n' => 1], 'filename' => 'first.pdf'], ['sample' => 'standard', 'data' => null]],
				'output' => 'zip',
			],
			'batch-1',
			initialDelay: 0.001,
			maxDelay: 0.002,
		);
		self::assertSame('succeeded', $job->getStatus());
		self::assertSame(3, $polls);
		self::assertSame(
			[
				'template' => 'certificate',
				'version' => 1,
				'items' => [['data' => ['n' => 1], 'filename' => 'first.pdf'], ['sample' => 'standard']],
				'output' => 'zip',
			],
			$http->body(0),
		);
		self::assertSame('batch-1', $http->requests[0]->getHeaderLine('Idempotency-Key'));
	}

	public function testFailedAndEndlessJobs(): void
	{
		$failed = new FakeHttpClient([
			'GET /v1/jobs/job_1' => FakeHttpClient::json(200, self::job('failed', ['code' => 'render.timeout', 'message' => 'the render took too long'])),
		]);
		try {
			$this->client($failed)->waitForJob('job_1');
			self::fail('the job failed');
		} catch (JobFailedException $e) {
			self::assertStringContainsString('render.timeout', $e->getMessage());
			self::assertSame('render.timeout', $e->job->getError()?->getCode());
		}
		$endless = new FakeHttpClient(['GET /v1/jobs/job_1' => FakeHttpClient::json(200, self::job('running'))]);
		try {
			$this->client($endless)->waitForJob('job_1', timeout: 0.005, initialDelay: 0.001);
			self::fail('the wait should time out');
		} catch (JobTimeoutException $e) {
			self::assertSame('running', $e->job->getStatus());
		}
	}

	public function testErrorsAreTypedByStatus(): void
	{
		$http = new FakeHttpClient([
			'POST /v1/renders' => FakeHttpClient::json(422, [
				'error' => ['code' => 'data.invalid', 'message' => 'data refused', 'issues' => [['path' => '$.number', 'message' => 'required']]],
				'requestId' => 'req_1',
			]),
			'GET /v1/renders/missing' => FakeHttpClient::json(404, ['error' => ['code' => 'not_found', 'message' => 'no such render']]),
			'GET /v1/jobs/limited' => static fn () => new Response(429, ['Retry-After' => '7']),
			'GET /v1/jobs/quota' => FakeHttpClient::json(429, ['error' => ['code' => 'quota.key_renders_per_minute', 'message' => 'slow down', 'retryAfter' => 30]]),
			'GET /v1/jobs/broken' => static fn () => new Response(502),
		]);
		$client = $this->client($http);
		try {
			$client->render('invoice', 1, new \stdClass());
			self::fail('the data should be refused');
		} catch (ValidationException $e) {
			self::assertSame(422, $e->status);
			self::assertSame(422, $e->getCode());
			self::assertSame('data.invalid', $e->errorCode);
			self::assertSame('req_1', $e->requestId);
			self::assertSame('$.number', $e->issues[0]->path);
			self::assertStringContainsString('$.number: required', $e->getMessage());
		}
		$http->requests[0]->getBody()->rewind();
		self::assertStringContainsString('"data":{}', (string) $http->requests[0]->getBody());
		try {
			$client->getRender('missing');
			self::fail('the render is missing');
		} catch (NotFoundException $e) {
			self::assertSame('not_found', $e->errorCode);
		}
		foreach (['limited' => [7, 'http.429'], 'quota' => [30, 'quota.key_renders_per_minute']] as $id => [$seconds, $code]) {
			try {
				$client->getJob($id);
				self::fail('rate limited');
			} catch (RateLimitException $e) {
				self::assertSame($seconds, $e->retryAfter);
				self::assertSame($code, $e->errorCode);
			}
		}
		try {
			$client->getJob('broken');
			self::fail('the API failed');
		} catch (ApiException $e) {
			self::assertSame(ApiException::class, $e::class);
			self::assertSame(502, $e->status);
		}
	}

	public function testContracts(): void
	{
		$http = new FakeHttpClient([
			'POST /v1/validate' => FakeHttpClient::json(200, ['valid' => false, 'issues' => [['path' => '$.lab', 'message' => 'required']], 'warnings' => []]),
			'GET /v1/templates' => FakeHttpClient::json(200, ['templates' => []]),
			'GET /v1/templates/certificate/versions/1/schema' => FakeHttpClient::json(200, ['$schema' => 'https://json-schema.org/draft/2020-12/schema', 'type' => 'object']),
		]);
		$client = $this->client($http);
		$report = $client->validate('certificate', 1, ['lab' => null]);
		self::assertFalse($report->getValid());
		self::assertSame('$.lab', $report->getIssues()[0]->getPath());
		self::assertSame([], $client->templates('fld 1'));
		self::assertSame('folderId=fld%201', $http->requests[1]->getUri()->getQuery());
		self::assertSame('object', $client->schema('certificate', 1)['type']);
	}

	public function testImportsUploadToTheSignedUrlWithoutTheKey(): void
	{
		$import = [
			'id' => 'imp_1', 'status' => 'failed', 'mode' => 'flow', 'profile' => 'standard', 'templateName' => 'invoice',
			'folderId' => 'fld_1', 'source' => ['name' => 'invoice.pdf', 'sha256' => 'abc', 'bytes' => 16, 'type' => 'pdf'],
			'exemplars' => null, 'options' => ['ocr' => false, 'clusters' => 'reject', 'llm' => null, 'form' => 'auto'],
			'reference' => null, 'llm' => null, 'pages' => null, 'templateId' => null, 'candidates' => null, 'warnings' => [],
			'report' => null, 'error' => ['code' => 'pdf.encrypted', 'message' => 'encrypted'],
			'createdAt' => '2026-11-28T10:00:00.000Z', 'startedAt' => null, 'finishedAt' => null, 'links' => new \stdClass(),
		];
		$http = new FakeHttpClient([
			'POST /v1/imports/uploads' => FakeHttpClient::json(201, [
				'uploadId' => '01JABCDEFGHJKMNPQRSTVWXYZ0', 'type' => 'pdf', 'url' => 'https://storage.test/bucket/object',
				'method' => 'PUT', 'headers' => ['content-type' => 'application/pdf'], 'maxBytes' => 50000000,
				'expiresAt' => '2026-11-28T10:15:00Z',
			]),
			'PUT /bucket/object' => static fn () => new Response(200),
			'POST /v1/imports' => FakeHttpClient::json(202, $import),
			'GET /v1/imports/imp_1' => FakeHttpClient::json(200, $import),
		]);
		$client = $this->client($http);
		try {
			$client->imports()->run('%PDF-1.7 invoice', ['fileName' => 'invoice.pdf', 'folderId' => 'fld_1', 'llm' => false]);
			self::fail('the import failed');
		} catch (ImportFailedException $e) {
			self::assertStringContainsString('pdf.encrypted', $e->getMessage());
		}
		self::assertSame(['type' => 'pdf'], $http->body(0));
		$put = $http->requests[1];
		self::assertSame('PUT', $put->getMethod());
		self::assertSame('', $put->getHeaderLine('x-api-key'));
		self::assertSame('application/pdf', $put->getHeaderLine('Content-Type'));
		self::assertSame('%PDF-1.7 invoice', (string) $put->getBody());
		self::assertSame(
			['upload' => '01JABCDEFGHJKMNPQRSTVWXYZ0', 'fileName' => 'invoice.pdf', 'folderId' => 'fld_1', 'llm' => false],
			$http->body(2),
		);
		$client->imports()->create("PK\x03\x04word");
		self::assertSame(['type' => 'docx'], $http->body(4));
	}

	public function testCallReachesAnyOperation(): void
	{
		$http = new FakeHttpClient([
			'GET /v1/engines' => FakeHttpClient::json(200, ['engines' => [['version' => '0.15.1']]]),
		]);
		self::assertSame(['engines' => [['version' => '0.15.1']]], $this->client($http)->callJson('GET', '/engines'));
	}
}
