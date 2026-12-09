<?php

declare(strict_types=1);

namespace Sculdoc\Client;

use Sculdoc\Client\Exception\ApiException;
use Sculdoc\Client\Exception\ImportFailedException;
use Sculdoc\Client\Exception\ImportTimeoutException;
use Sculdoc\Client\Generated\Model\Import;
use Sculdoc\Client\Generated\Model\ImportCandidates;
use Sculdoc\Client\Generated\Model\ImportList;

/**
 * PDF and Word imports: a PDF or a Word document (.docx) becomes a new template whose draft reproduces the document,
 * with the sample `importé` and the variable candidates to review in the editor. Requires an API key with `publish`
 * access; events `import.completed` and `import.failed`.
 *
 * Options (all optional): `mode` (`flow` by default, `zones` or `background`), `profile`, `templateName`, `folderId`
 * (required for a key limited to a folder), `templateId` (a new draft of this existing template), `ocr`, `llm`,
 * `clusters` (`reject` or `largest`, batches only). A Word document is imported in `flow` mode only, alone and without
 * OCR.
 */
final class Imports
{
	private const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
	private const OPTIONS = ['mode', 'profile', 'templateName', 'folderId', 'templateId', 'ocr', 'llm', 'clusters'];

	/**
	 * @internal Use {@see SculdocClient::imports()}.
	 */
	public function __construct(private readonly SculdocClient $client)
	{
	}

	/**
	 * Uploads a PDF or a Word document (50 MB at most) straight to the storage through a signed URL, never with the API
	 * key, then creates the import. A Word document is recognized by its content.
	 *
	 * @param string $file Content of the document, e.g. `file_get_contents('invoice.pdf')`
	 * @param array<string, mixed> $options See the class; plus `fileName`, the name of the file
	 *
	 * @throws ApiException
	 */
	public function create(string $file, array $options = []): Import
	{
		$type = self::sourceType($file);
		$upload = $this->upload($file, $type);
		$fileName = is_string($options['fileName'] ?? null) ? $options['fileName'] : "document.{$type}";

		return $this->client->callJson(
			'POST',
			'/imports',
			['upload' => $upload, 'fileName' => $fileName] + self::options($options),
			Import::class,
		);
	}

	/**
	 * Imports a batch of 2 to 50 PDF exemplars of one model, each uploaded to its signed URL. What varies between them
	 * is a sure variable, each exemplar becomes a sample, and the pages or blocks missing from some become conditional.
	 *
	 * @param array<string, string> $files Content of each exemplar by file name
	 * @param array<string, mixed> $options
	 *
	 * @throws ApiException
	 */
	public function createBatch(array $files, array $options = []): Import
	{
		$uploads = [];
		foreach ($files as $fileName => $pdf) {
			$uploads[] = ['upload' => $this->upload($pdf, null), 'fileName' => (string) $fileName];
		}

		return $this->client->callJson('POST', '/imports', ['uploads' => $uploads] + self::options($options), Import::class);
	}

	/**
	 * Imports a PDF already deposited as an asset of the organization (`POST /assets`), by its SHA-256 digest.
	 *
	 * @param array<string, mixed> $options
	 *
	 * @throws ApiException
	 */
	public function fromAsset(string $sha256, array $options = []): Import
	{
		return $this->client->callJson('POST', '/imports', ['asset' => $sha256] + self::options($options), Import::class);
	}

	/**
	 * Status and report of an import.
	 *
	 * @throws ApiException
	 */
	public function get(string $importId): Import
	{
		return $this->client->callJson('GET', '/imports/' . rawurlencode($importId), null, Import::class);
	}

	/**
	 * One page of imports; pass `getNextCursor()` as `$cursor` for the next one.
	 *
	 * @param string|null $templateId The imports of this template
	 * @param bool $mine Only the imports launched by this API key
	 *
	 * @throws ApiException
	 */
	public function list(
		?string $status = null,
		?string $templateId = null,
		bool $mine = false,
		?int $limit = null,
		?string $cursor = null,
	): ImportList {
		$query = array_filter(
			['status' => $status, 'templateId' => $templateId, 'mine' => $mine ? 'true' : null, 'limit' => $limit, 'cursor' => $cursor],
			static fn ($v): bool => $v !== null && $v !== '',
		);
		$path = '/imports' . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));

		return $this->client->callJson('GET', $path, null, ImportList::class);
	}

	/**
	 * Variable candidates of an import: `safe` ones, `suspect` ones to confirm, or all when `$status` is null.
	 *
	 * @throws ApiException
	 */
	public function candidates(string $importId, ?string $status = null): ImportCandidates
	{
		$path = '/imports/' . rawurlencode($importId) . '/candidates' . ($status !== null ? '?status=' . rawurlencode($status) : '');

		return $this->client->callJson('GET', $path, null, ImportCandidates::class);
	}

	/**
	 * Polls an import with exponential backoff until it ends, and returns the succeeded import.
	 *
	 * @throws ImportFailedException The import failed (`$e->import->getError()` tells why)
	 * @throws ImportTimeoutException The import did not end within `$timeout` (it goes on)
	 * @throws ApiException
	 */
	public function wait(string $importId, float $timeout = 600, float $initialDelay = 0.5, float $maxDelay = 15): Import
	{
		/** @var Import $import */
		$import = SculdocClient::poll(
			fn (): Import => $this->get($importId),
			static fn (Import $i): bool => match ($i->getStatus()) {
				'succeeded' => true,
				'failed' => throw new ImportFailedException($i),
				default => false,
			},
			static fn (Import $i) => new ImportTimeoutException($i),
			$timeout,
			$initialDelay,
			$maxDelay,
		);

		return $import;
	}

	/**
	 * Creates an import and waits for its end.
	 *
	 * @param array<string, mixed> $options
	 *
	 * @throws ImportFailedException
	 * @throws ImportTimeoutException
	 * @throws ApiException
	 */
	public function run(string $file, array $options = [], float $timeout = 600): Import
	{
		return $this->wait($this->create($file, $options)->getId(), $timeout);
	}

	/**
	 * Creates a batch import and waits for its end.
	 *
	 * @param array<string, string> $files
	 * @param array<string, mixed> $options
	 *
	 * @throws ImportFailedException
	 * @throws ImportTimeoutException
	 * @throws ApiException
	 */
	public function runBatch(array $files, array $options = [], float $timeout = 600): Import
	{
		return $this->wait($this->createBatch($files, $options)->getId(), $timeout);
	}

	/**
	 * A Word document by its signature: a ZIP package (.docx, .dotx, .docm) or a compound file (.doc, a protected
	 * package, both refused by the API with their own code); the API reads the type of the file from its bytes again.
	 */
	private static function sourceType(string $file): string
	{
		return str_starts_with($file, "PK\x03\x04") || str_starts_with($file, "\xd0\xcf") ? 'docx' : 'pdf';
	}

	/**
	 * Signed upload of `POST /imports/uploads`, then the document PUT to its URL (without the API key).
	 */
	private function upload(string $file, ?string $type): string
	{
		/** @var array{uploadId: string, url: string, method?: string, headers?: array<string, string>} $upload */
		$upload = $this->client->callJson('POST', '/imports/uploads', $type !== null ? ['type' => $type] : null);
		$request = $this->client->createRequest($upload['method'] ?? 'PUT', $upload['url'], $file);
		$headers = $upload['headers'] ?? ['Content-Type' => $type === 'docx' ? self::DOCX : 'application/pdf'];
		foreach ($headers as $name => $value) {
			$request = $request->withHeader($name, $value);
		}
		$this->client->send($request);

		return $upload['uploadId'];
	}

	/**
	 * @param array<string, mixed> $options
	 *
	 * @return array<string, mixed>
	 */
	private static function options(array $options): array
	{
		return array_filter(
			array_intersect_key($options, array_flip(self::OPTIONS)),
			static fn ($v): bool => $v !== null,
		);
	}
}
