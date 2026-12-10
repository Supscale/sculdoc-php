<?php

declare(strict_types=1);

namespace Sculdoc\Client;

use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Sculdoc\Client\Exception\ApiException;
use Sculdoc\Client\Exception\GoneException;
use Sculdoc\Client\Exception\JobFailedException;
use Sculdoc\Client\Exception\JobTimeoutException;
use Sculdoc\Client\Exception\SculdocException;
use Sculdoc\Client\Exception\ValidationException;
use Sculdoc\Client\Generated\Model\Document;
use Sculdoc\Client\Generated\Model\Job;
use Sculdoc\Client\Generated\Model\JobAccepted;
use Sculdoc\Client\Generated\Model\JobOutput;
use Sculdoc\Client\Generated\Model\ListJobItems200Response;
use Sculdoc\Client\Generated\Model\ListTemplates200Response;
use Sculdoc\Client\Generated\Model\ListVersions200Response;
use Sculdoc\Client\Generated\Model\ModelInterface;
use Sculdoc\Client\Generated\Model\RenderDetail;
use Sculdoc\Client\Generated\Model\Template;
use Sculdoc\Client\Generated\Model\Validation;
use Sculdoc\Client\Generated\Model\Version;
use Sculdoc\Client\Generated\Model\VersionSummary;
use Sculdoc\Client\Generated\Model\Warning;
use Sculdoc\Client\Generated\ObjectSerializer;

/**
 * Client of the Sculdoc API, authenticated by an API key of the organization.
 *
 * A thin layer over any PSR-18 HTTP client and the models generated from the OpenAPI document of the API
 * (`Sculdoc\Client\Generated\Model`): synchronous renders streamed as PDF, jobs polled with exponential backoff, data
 * contracts of template versions, PDF and Word imports, Sculdoc Sign, typed exceptions and the warnings of the API
 * (`version.latest`: pin a version number in production).
 *
 * ```php
 * $sculdoc = new SculdocClient('https://sculdoc.com', getenv('SCULDOC_API_KEY'));
 * $sculdoc->render('invoice', 3, ['number' => 'INV-0042'])->save('invoice.pdf');
 * ```
 */
final class SculdocClient
{
	/** Version of this client, sent in the User-Agent header. */
	public const VERSION = '0.5.0';

	private readonly string $base;
	private readonly ClientInterface $http;
	private readonly RequestFactoryInterface $requests;
	private readonly StreamFactoryInterface $streams;
	/** @var \Closure(Warning): void */
	private readonly \Closure $onWarning;
	private ?Imports $imports = null;
	private ?Sign $sign = null;

	/**
	 * @param string $baseUrl Origin of the API without the `/v1` prefix, which the client adds, e.g.
	 *     `https://sculdoc.com`
	 * @param string $apiKey API key of the organization, sent in the `x-api-key` header
	 * @param ClientInterface|null $httpClient PSR-18 client (Guzzle, Symfony HttpClient, the one of your framework…);
	 *     discovered among the installed packages when null
	 * @param RequestFactoryInterface|null $requestFactory PSR-17 factory of requests; discovered when null
	 * @param StreamFactoryInterface|null $streamFactory PSR-17 factory of streams; discovered when null
	 * @param (callable(Warning): void)|null $onWarning Receives each warning of the API (e.g. `version.latest`);
	 *     written with `error_log()` by default
	 */
	public function __construct(
		string $baseUrl,
		private readonly string $apiKey,
		?ClientInterface $httpClient = null,
		?RequestFactoryInterface $requestFactory = null,
		?StreamFactoryInterface $streamFactory = null,
		?callable $onWarning = null,
	) {
		$this->base = rtrim($baseUrl, '/') . '/v1';
		$this->http = $httpClient ?? Psr18ClientDiscovery::find();
		$this->requests = $requestFactory ?? Psr17FactoryDiscovery::findRequestFactory();
		$this->streams = $streamFactory ?? Psr17FactoryDiscovery::findStreamFactory();
		$this->onWarning = $onWarning !== null
			? \Closure::fromCallable($onWarning)
			: static function (Warning $w): void {
				error_log("sculdoc: {$w->getCode()}: {$w->getMessage()}");
			};
	}

	// ---- any operation ----------------------------------------------------------------------------------------------

	/**
	 * Calls any operation of the API, with the authentication and the typed exceptions of the client; prefer the
	 * dedicated methods. Any non-2xx answer throws an {@see ApiException}.
	 *
	 * @param string $method HTTP method
	 * @param string $path Path after `/v1`, e.g. `/engines`, with its query string
	 * @param mixed $body Sent as JSON when not null
	 * @param string|null $idempotencyKey Renders and jobs: a replay within 24 hours returns the first result
	 * @param string $accept Accept header, e.g. `application/pdf`
	 *
	 * @throws ApiException
	 */
	public function call(
		string $method,
		string $path,
		mixed $body = null,
		?string $idempotencyKey = null,
		string $accept = 'application/json',
	): ResponseInterface {
		$request = $this->request($method, $path, $accept);
		if ($body !== null) {
			$request = $request
				->withHeader('Content-Type', 'application/json')
				->withBody($this->streams->createStream(self::json($body)));
		}
		if ($idempotencyKey !== null && $idempotencyKey !== '') {
			$request = $request->withHeader('Idempotency-Key', $idempotencyKey);
		}

		return $this->send($request);
	}

	/**
	 * Calls any operation of the API like {@see call()} and decodes its JSON answer: into the generated model `$model`
	 * when given (e.g. `Engines::class`), as arrays otherwise.
	 *
	 * @template T of ModelInterface
	 *
	 * @param class-string<T>|null $model
	 *
	 * @return ($model is null ? mixed : T)
	 *
	 * @throws ApiException
	 */
	public function callJson(
		string $method,
		string $path,
		mixed $body = null,
		?string $model = null,
		?string $idempotencyKey = null,
	): mixed {
		$text = (string) $this->call($method, $path, $body, $idempotencyKey)->getBody();
		if ($model === null) {
			return $text === '' ? null : json_decode($text, true, 512, JSON_THROW_ON_ERROR);
		}

		return $this->decode($text, $model);
	}

	/**
	 * @internal Sends a `multipart/form-data` body built by hand on the PSR-17 stream factory (the PDF of Sculdoc Sign),
	 * then decodes its JSON answer into `$model`.
	 *
	 * @template T of ModelInterface
	 *
	 * @param array<string, string> $fields Text parts, in this order, before the file
	 * @param string $fileField Name of the file part
	 * @param string $fileName File name of the file part
	 * @param string $content Content of the file
	 * @param string $contentType Content type of the file part
	 * @param class-string<T> $model
	 *
	 * @return T
	 *
	 * @throws ApiException
	 */
	public function callMultipart(
		string $path,
		array $fields,
		string $fileField,
		string $fileName,
		string $content,
		string $contentType,
		string $model,
	): ModelInterface {
		$boundary = 'sculdoc-' . bin2hex(random_bytes(16));
		// names and file names quoted as browsers do (WHATWG): quote, CR and LF percent-encoded
		$quote = static fn (string $v): string => '"' . str_replace(['"', "\r", "\n"], ['%22', '%0D', '%0A'], $v) . '"';
		$body = '';
		foreach ($fields as $name => $value) {
			$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=" . $quote($name) . "\r\n\r\n{$value}\r\n";
		}
		$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=" . $quote($fileField) . '; filename='
			. $quote($fileName) . "\r\nContent-Type: {$contentType}\r\n\r\n{$content}\r\n--{$boundary}--\r\n";
		$request = $this->request('POST', $path, 'application/json')
			->withHeader('Content-Type', "multipart/form-data; boundary={$boundary}")
			->withBody($this->streams->createStream($body));

		return $this->decode((string) $this->send($request)->getBody(), $model);
	}

	/**
	 * @internal Sends a request (also used by the imports for the signed upload, without the API key).
	 *
	 * @throws ApiException
	 */
	public function send(\Psr\Http\Message\RequestInterface $request): ResponseInterface
	{
		$response = $this->http->sendRequest($request);
		if ($response->getStatusCode() >= 300) {
			throw ApiErrors::fromResponse($response);
		}

		return $response;
	}

	/**
	 * @internal
	 */
	public function createRequest(string $method, string $uri, string $body = ''): \Psr\Http\Message\RequestInterface
	{
		$request = $this->requests->createRequest($method, $uri);

		return $body === '' ? $request : $request->withBody($this->streams->createStream($body));
	}

	/**
	 * A request of the API with the key, the accepted type and the user agent of the client.
	 */
	private function request(string $method, string $path, string $accept): \Psr\Http\Message\RequestInterface
	{
		return $this->requests->createRequest($method, $this->base . $path)
			->withHeader('x-api-key', $this->apiKey)
			->withHeader('Accept', $accept)
			->withHeader('User-Agent', 'sculdoc-client-php/' . self::VERSION);
	}

	/**
	 * @template T of ModelInterface
	 *
	 * @param class-string<T> $model
	 *
	 * @return T
	 */
	private function decode(string $json, string $model): ModelInterface
	{
		try {
			$decoded = ObjectSerializer::deserialize(json_decode($json, false, 512, JSON_THROW_ON_ERROR), $model);
		} catch (\JsonException | \InvalidArgumentException $e) {
			throw new SculdocException("unexpected answer of the API for {$model}: {$e->getMessage()}", 0, $e);
		}
		if (!$decoded instanceof $model) {
			throw new SculdocException("unexpected answer of the API for {$model}");
		}

		return $decoded;
	}

	/**
	 * @template T of ModelInterface
	 *
	 * @param class-string<T> $model
	 *
	 * @return T
	 */
	private function get(string $path, string $model): ModelInterface
	{
		return $this->callJson('GET', $path, null, $model);
	}

	/**
	 * JSON of a request body. Data given as an empty array is sent as an array; give `new \stdClass()` for an empty
	 * object.
	 */
	private static function json(mixed $body): string
	{
		try {
			return json_encode(
				$body instanceof ModelInterface ? ObjectSerializer::sanitizeForSerialization($body) : $body,
				JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
			);
		} catch (\JsonException $e) {
			throw new SculdocException("the request body cannot be encoded as JSON: {$e->getMessage()}", 0, $e);
		}
	}

	private static function segment(string|int $value): string
	{
		return rawurlencode((string) $value);
	}

	/**
	 * @param array<string, string|int|null> $values
	 */
	private static function query(array $values): string
	{
		$kept = array_filter($values, static fn ($v): bool => $v !== null && $v !== '');

		return $kept === [] ? '' : '?' . http_build_query($kept, '', '&', PHP_QUERY_RFC3986);
	}

	/**
	 * @param array<Warning>|null $warnings
	 */
	private function warn(?array $warnings): void
	{
		foreach ($warnings ?? [] as $warning) {
			($this->onWarning)($warning);
		}
	}

	/**
	 * @param bool|string|array<mixed>|null $seal
	 *
	 * @return array<mixed>|null
	 */
	private static function seal(bool|string|array|null $seal): ?array
	{
		return match (true) {
			$seal === null, $seal === false => null,
			$seal === true => [],
			is_string($seal) => ['level' => $seal],
			default => $seal,
		};
	}

	/**
	 * @param string|int|array<mixed>|null $retention
	 *
	 * @return array<mixed>|null
	 */
	private static function retention(string|int|array|null $retention): ?array
	{
		return match (true) {
			$retention === null => null,
			is_int($retention) => ['mode' => 'days', 'days' => $retention],
			is_string($retention) => ['mode' => $retention],
			default => $retention,
		};
	}

	/**
	 * @param array<string, mixed> $request
	 *
	 * @return array<string, mixed>
	 */
	private static function requestBody(array $request): array
	{
		if (array_key_exists('seal', $request)) {
			$seal = $request['seal'];
			$request['seal'] = is_bool($seal) || is_string($seal) || is_array($seal) ? self::seal($seal) : $seal;
		}
		if (array_key_exists('retention', $request)) {
			$retention = $request['retention'];
			if (is_bool($retention)) {
				throw new \InvalidArgumentException('retention: a mode, a number of days or an array, not a boolean');
			}
			$request['retention'] = is_int($retention) || is_string($retention) ? self::retention($retention) : $retention;
		}
		// an absent value stays absent: a `null` would be taken as given (`data` is exclusive with `sample`)
		$request = array_filter($request, static fn ($v): bool => $v !== null);
		if (is_array($request['items'] ?? null)) {
			$request['items'] = array_map(
				static fn ($item) => is_array($item) ? array_filter($item, static fn ($v): bool => $v !== null) : $item,
				$request['items'],
			);
		}
		// an empty seal (the level of the organization) is a JSON object, not a list
		if (($request['seal'] ?? null) === []) {
			$request['seal'] = new \stdClass();
		}

		return $request;
	}

	// ---- renders ----------------------------------------------------------------------------------------------------

	/**
	 * Renders one document synchronously; the PDF is streamed. Larger documents and batches go through jobs
	 * ({@see runJob()}).
	 *
	 * @param string $template Slug or id of the template
	 * @param int|string $version Version number (pin it in production), `'latest'` or `'draft'`
	 * @param mixed $data Data following the contract of the version: arrays, or objects encoded by `json_encode`
	 * @param string|null $sample Name of a sample of the version, instead of `$data`
	 * @param string|null $profile `standard` (default), `archive` (PDF/A) or `accessible` (PDF/UA)
	 * @param string|null $locale Locale of the document, e.g. `en-GB` (the locale of the template by default)
	 * @param bool|string|array<string, mixed>|null $seal Advanced electronic seal of the organization: `true`, a level
	 *     (`'b-t'`, `'b-lta'`) or an array
	 * @param string|null $idempotencyKey A replay within 24 hours returns the first render instead of rendering again
	 * @param string|int|array<string, mixed>|null $retention How long the PDF is kept (the setting of the organization
	 *     by default): `'none'` (never stored), `'until_download'` (this response is its download), a number of days, or
	 *     an array `['mode' => …, 'days' => …]`
	 *
	 * @return RenderedPdf The PDF as a stream, with its render id, version, page count, digest and applied retention
	 *
	 * @throws ValidationException The data is refused by the contract (issues with JSON paths), the version is not
	 *     pinned while the organization requires it, or the retention is refused (`retention.*`)
	 * @throws GoneException The replay of an idempotency key of a document not kept (`document.not_retained`, with
	 *     `$e->render`)
	 * @throws ApiException Any other error of the API, typed by status
	 */
	public function render(
		string $template,
		int|string $version,
		mixed $data = null,
		?string $sample = null,
		?string $profile = null,
		?string $locale = null,
		bool|string|array|null $seal = null,
		?string $idempotencyKey = null,
		string|int|array|null $retention = null,
	): RenderedPdf {
		return $this->renderRequest(
			[
				'template' => $template,
				'version' => $version,
				'data' => $data,
				'sample' => $sample,
				'profile' => $profile,
				'locale' => $locale,
				'seal' => self::seal($seal),
				'retention' => self::retention($retention),
			],
			$idempotencyKey,
		);
	}

	/**
	 * Renders a full render request given as an array (`template`, `version`, `data` or `sample`, `profile`, `locale`,
	 * `seal`, `retention`); see {@see render()}.
	 *
	 * @param array<string, mixed> $request
	 *
	 * @throws ApiException
	 */
	public function renderRequest(array $request, ?string $idempotencyKey = null): RenderedPdf
	{
		$response = $this->call('POST', '/renders', self::requestBody($request), $idempotencyKey, 'application/pdf');
		$resolved = $response->getHeaderLine('X-Sculdoc-Version-Resolved');
		$warnings = [];
		foreach (explode(',', $response->getHeaderLine('X-Sculdoc-Warning')) as $code) {
			$code = trim($code);
			if ($code === '') {
				continue;
			}
			$message = $code === 'version.latest'
				? 'version "latest" resolved to ' . ($resolved !== '' ? $resolved : '?') . ': pin a version number in production'
				: $code;
			$warnings[] = new Warning(['code' => $code, 'message' => $message]);
		}
		$this->warn($warnings);
		$pages = $response->getHeaderLine('X-Sculdoc-Pages');
		$sha256 = $response->getHeaderLine('X-Sculdoc-Pdf-Sha256');
		$retention = $response->getHeaderLine('X-Sculdoc-Retention');

		return new RenderedPdf(
			$response->getBody(),
			$response->getHeaderLine('X-Sculdoc-Render-Id'),
			ctype_digit($resolved) ? (int) $resolved : null,
			ctype_digit($pages) ? (int) $pages : null,
			$sha256 !== '' ? $sha256 : null,
			$warnings,
			$retention !== '' ? $retention : null,
		);
	}

	/**
	 * Details of a render: template, version, status, pages, digest, warnings.
	 *
	 * @throws ApiException
	 */
	public function getRender(string $renderId): RenderDetail
	{
		return $this->get('/renders/' . self::segment($renderId), RenderDetail::class);
	}

	/**
	 * Time-limited signed URL of a stored PDF: the id of a render, or of an item of a batch. A document kept until its
	 * first download has a link of the API served once.
	 *
	 * @throws GoneException The document is deleted (`document.expired`) or not kept (`document.not_retained`, with
	 *     `$e->render`)
	 * @throws ApiException
	 */
	public function getDocument(string $documentId): Document
	{
		return $this->get('/documents/' . self::segment($documentId), Document::class);
	}

	// ---- jobs -------------------------------------------------------------------------------------------------------

	/**
	 * Submits an asynchronous job: one document, or a batch (`items`) of documents of the same version. Returns at
	 * once; poll with {@see waitForJob()}, or give a `callbackUrl` to be notified when the job ends (signed like a
	 * webhook).
	 *
	 * @param array<string, mixed> $request `template`, `version`, then `data` or `sample`, or `items` (each with `data`
	 *     or `sample`, `filename`, `metadata`) and `output` (`zip` by default, `merged` or `separate`); `profile`,
	 *     `locale`, `seal`, `callbackUrl`; `retention` as in {@see render()} (`'none'` excepted)
	 * @param string|null $idempotencyKey A replay within 24 hours returns the first job instead of submitting another one
	 *
	 * @throws ApiException
	 */
	public function submitJob(array $request, ?string $idempotencyKey = null): JobAccepted
	{
		$job = $this->callJson('POST', '/jobs', self::requestBody($request), JobAccepted::class, $idempotencyKey);
		$this->warn($job->getWarnings());

		return $job;
	}

	/**
	 * Current state of a job.
	 *
	 * @throws ApiException
	 */
	public function getJob(string $jobId): Job
	{
		return $this->get('/jobs/' . self::segment($jobId), Job::class);
	}

	/**
	 * Polls a job with exponential backoff until it ends, and returns the succeeded job.
	 *
	 * @param float $timeout Seconds to wait at most
	 * @param float $initialDelay Seconds before the second poll, doubled after each poll
	 * @param float $maxDelay Longest delay between two polls, in seconds
	 *
	 * @throws JobFailedException The job failed (`$e->job->getError()` tells why)
	 * @throws JobTimeoutException The job did not end within `$timeout` (it goes on)
	 * @throws ApiException
	 */
	public function waitForJob(
		string $jobId,
		float $timeout = 600,
		float $initialDelay = 0.5,
		float $maxDelay = 15,
	): Job {
		/** @var Job $job */
		$job = self::poll(
			fn (): Job => $this->getJob($jobId),
			static fn (Job $j): bool => match ($j->getStatus()) {
				'succeeded' => true,
				'failed' => throw new JobFailedException($j),
				default => false,
			},
			static fn (Job $j) => new JobTimeoutException($j),
			$timeout,
			$initialDelay,
			$maxDelay,
		);

		return $job;
	}

	/**
	 * Submits a job and waits for it to end: {@see submitJob()}, then {@see waitForJob()}.
	 *
	 * @param array<string, mixed> $request
	 *
	 * @throws JobFailedException
	 * @throws JobTimeoutException
	 * @throws ApiException
	 */
	public function runJob(
		array $request,
		?string $idempotencyKey = null,
		float $timeout = 600,
		float $initialDelay = 0.5,
		float $maxDelay = 15,
	): Job {
		$job = $this->submitJob($request, $idempotencyKey);

		return $this->waitForJob($job->getId(), $timeout, $initialDelay, $maxDelay);
	}

	/**
	 * One page of the documents of a batch, with their render and their error.
	 *
	 * @param string|null $status Only the items in this status: `queued`, `running`, `succeeded` or `failed`
	 * @param int|null $limit Page size (100 by default, 1,000 at most)
	 * @param string|null $cursor `getNextCursor()` of the previous page; null on the last page
	 *
	 * @throws ApiException
	 */
	public function jobItems(
		string $jobId,
		?string $status = null,
		?int $limit = null,
		?string $cursor = null,
	): ListJobItems200Response {
		$query = self::query(['status' => $status, 'limit' => $limit, 'cursor' => $cursor]);

		return $this->get('/jobs/' . self::segment($jobId) . '/items' . $query, ListJobItems200Response::class);
	}

	/**
	 * Time-limited signed URL of the ZIP archive or of the merged PDF of a succeeded batch.
	 *
	 * @throws ApiException
	 */
	public function jobOutput(string $jobId): JobOutput
	{
		return $this->get('/jobs/' . self::segment($jobId) . '/output', JobOutput::class);
	}

	// ---- PDF and Word imports ---------------------------------------------------------------------------------------

	/**
	 * PDF and Word imports: a document becomes a new template whose draft reproduces it (API key with `publish` access).
	 */
	public function imports(): Imports
	{
		return $this->imports ??= new Imports($this);
	}

	// ---- Sculdoc Sign -----------------------------------------------------------------------------------------------

	/**
	 * Sculdoc Sign: any PDF (or a render of the organization) sent to recipients who sign it through the link e-mailed
	 * to them; the last signature seals the final document with its evidence file (API key with `sign` access; events
	 * `envelope.*`, `recipient.*`).
	 */
	public function sign(): Sign
	{
		return $this->sign ??= new Sign($this);
	}

	// ---- contracts --------------------------------------------------------------------------------------------------

	/**
	 * Checks data against the contract of a version, without rendering.
	 *
	 * @return Validation The report: `getValid()`, and `getIssues()` with their JSON paths
	 *
	 * @throws ApiException
	 */
	public function validate(string $template, int|string $version, mixed $data): Validation
	{
		$result = $this->callJson(
			'POST',
			'/validate',
			['template' => $template, 'version' => $version, 'data' => $data],
			Validation::class,
		);
		$this->warn($result->getWarnings());

		return $result;
	}

	/**
	 * Templates of the organization, or of one folder.
	 *
	 * @return list<Template>
	 *
	 * @throws ApiException
	 */
	public function templates(?string $folderId = null): array
	{
		$list = $this->get('/templates' . self::query(['folderId' => $folderId]), ListTemplates200Response::class);

		return array_values($list->getTemplates());
	}

	/**
	 * Versions of a template, with their status and changelog.
	 *
	 * @return list<VersionSummary>
	 *
	 * @throws ApiException
	 */
	public function versions(string $template): array
	{
		$list = $this->get('/templates/' . self::segment($template) . '/versions', ListVersions200Response::class);

		return array_values($list->getVersions());
	}

	/**
	 * One version of a template (a number, `'latest'` or `'draft'`).
	 *
	 * @throws ApiException
	 */
	public function version(string $template, int|string $version): Version
	{
		return $this->get('/templates/' . self::segment($template) . '/versions/' . self::segment($version), Version::class);
	}

	/**
	 * Data contract of a version, as a JSON Schema 2020-12 document.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws ApiException
	 */
	public function schema(string $template, int|string $version): array
	{
		$path = '/templates/' . self::segment($template) . '/versions/' . self::segment($version) . '/schema';
		$schema = $this->callJson('GET', $path);
		if (!is_array($schema)) {
			throw new SculdocException('the schema of a version is a JSON object');
		}
		/** @var array<string, mixed> $schema */
		return $schema;
	}

	// ---- polling ----------------------------------------------------------------------------------------------------

	/**
	 * Calls `$get` until `$done` says the resource ended, waiting with exponential backoff between calls.
	 *
	 * @internal
	 *
	 * @template R of object
	 *
	 * @param \Closure(): R $get
	 * @param \Closure(R): bool $done
	 * @param \Closure(R): SculdocException $timedOut
	 *
	 * @return R
	 */
	public static function poll(
		\Closure $get,
		\Closure $done,
		\Closure $timedOut,
		float $timeout,
		float $initialDelay,
		float $maxDelay,
	): object {
		$deadline = microtime(true) + $timeout;
		$delay = $initialDelay;
		while (true) {
			$current = $get();
			if ($done($current)) {
				return $current;
			}
			$left = $deadline - microtime(true);
			if ($left <= 0) {
				throw $timedOut($current);
			}
			usleep((int) (min($delay, $left) * 1_000_000));
			$delay = min($delay * 2, $maxDelay);
		}
	}
}
