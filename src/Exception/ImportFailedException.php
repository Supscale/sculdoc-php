<?php

declare(strict_types=1);

namespace Sculdoc\Client\Exception;

use Sculdoc\Client\Generated\Model\Import;

/**
 * An import that ended in `failed`; `$import->getError()` tells why.
 */
class ImportFailedException extends SculdocException
{
	public function __construct(public readonly Import $import)
	{
		$error = $import->getError();
		$reason = $error !== null ? ": {$error->getCode()}: {$error->getMessage()}" : '';
		parent::__construct("import {$import->getId()} failed{$reason}");
	}
}
