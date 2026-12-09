<?php

declare(strict_types=1);

namespace Sculdoc\Client\Exception;

use Sculdoc\Client\Generated\Model\Import;

/**
 * `Imports::wait` gave up before the import ended; the import goes on.
 */
class ImportTimeoutException extends SculdocException
{
	public function __construct(public readonly Import $import)
	{
		parent::__construct("import {$import->getId()} still {$import->getStatus()} after the wait timeout");
	}
}
