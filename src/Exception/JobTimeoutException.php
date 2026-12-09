<?php

declare(strict_types=1);

namespace Sculdoc\Client\Exception;

use Sculdoc\Client\Generated\Model\Job;

/**
 * `waitForJob` gave up before the job ended; the job goes on (wait again, or use a webhook).
 */
class JobTimeoutException extends SculdocException
{
	public function __construct(public readonly Job $job)
	{
		parent::__construct("job {$job->getId()} still {$job->getStatus()} after the wait timeout");
	}
}
