<?php

declare(strict_types=1);

namespace Sculdoc\Client\Exception;

use Sculdoc\Client\Generated\Model\Job;

/**
 * A job that ended in `failed`; `$job->getError()` tells why.
 */
class JobFailedException extends SculdocException
{
	public function __construct(public readonly Job $job)
	{
		$error = $job->getError();
		$reason = $error !== null ? ": {$error->getCode()}: {$error->getMessage()}" : '';
		parent::__construct("job {$job->getId()} failed{$reason}");
	}
}
