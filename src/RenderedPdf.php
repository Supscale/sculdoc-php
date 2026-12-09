<?php

declare(strict_types=1);

namespace Sculdoc\Client;

use Psr\Http\Message\StreamInterface;
use Sculdoc\Client\Exception\SculdocException;
use Sculdoc\Client\Generated\Model\Warning;

/**
 * A synchronous render: the PDF as a stream, and what the API reported about it.
 *
 * Read the stream once, with `getContents()`, `save()` or `getStream()`.
 */
final class RenderedPdf
{
	private bool $consumed = false;

	/**
	 * @param string $renderId Id of the render and of the stored document (`getDocument($renderId)` returns a signed
	 *     URL later); with the retention `none` or `until_download`, the document is not stored (this response was its
	 *     download)
	 * @param int|null $version Version that was rendered (`latest` resolved to its number)
	 * @param int|null $pages Page count of the PDF
	 * @param string|null $sha256 SHA-256 digest of the PDF, in hexadecimal
	 * @param list<Warning> $warnings Warnings of the API about this render (also passed to `onWarning`)
	 * @param string|null $retention Retention applied to the document (`organization`, `legal`, `days`,
	 *     `until_download` or `none`); null when the API did not report it
	 */
	public function __construct(
		private readonly StreamInterface $stream,
		public readonly string $renderId,
		public readonly ?int $version,
		public readonly ?int $pages,
		public readonly ?string $sha256,
		public readonly array $warnings,
		public readonly ?string $retention = null,
	) {
	}

	/**
	 * The PDF as a PSR-7 stream, read as it arrives (when the HTTP client streams its responses).
	 *
	 * @throws SculdocException The stream was already read
	 */
	public function getStream(): StreamInterface
	{
		if ($this->consumed) {
			throw new SculdocException('the PDF stream was already read');
		}
		$this->consumed = true;

		return $this->stream;
	}

	/**
	 * Reads the whole PDF into memory.
	 */
	public function getContents(): string
	{
		$stream = $this->getStream();
		try {
			return $stream->getContents();
		} finally {
			$stream->close();
		}
	}

	/**
	 * Writes the PDF to `$path`, chunk by chunk, and returns the number of bytes written.
	 *
	 * @throws SculdocException The file cannot be written, or the stream was already read
	 */
	public function save(string $path): int
	{
		$stream = $this->getStream();
		$file = @fopen($path, 'wb');
		if ($file === false) {
			throw new SculdocException("cannot write {$path}");
		}
		$written = 0;
		try {
			while (!$stream->eof()) {
				$chunk = $stream->read(65536);
				if ($chunk === '') {
					continue;
				}
				if (fwrite($file, $chunk) !== strlen($chunk)) {
					throw new SculdocException("cannot write {$path}");
				}
				$written += strlen($chunk);
			}
		} finally {
			fclose($file);
			$stream->close();
		}

		return $written;
	}

	/**
	 * Releases the connection (the rest of the PDF, if any, is not read).
	 */
	public function close(): void
	{
		$this->stream->close();
	}
}
