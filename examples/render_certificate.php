<?php

// End-to-end tour of the client against a Sculdoc API: validate data against the contract of a pinned version,
// render it, render a batch of two documents as a ZIP archive, then handle a typed error.
//
//   SCULDOC_API_KEY  API key of the organization (required)
//   SCULDOC_URL      origin of the API (default https://sculdoc.com)
//   SCULDOC_TEMPLATE slug of a published template (default certificate)
//   SCULDOC_VERSION  version number to pin (default 1)
//   SCULDOC_DATA     JSON file with data following the contract of that version (required)
//   SCULDOC_OUT      directory of the rendered PDF (default: the current directory)
//
//   php examples/render_certificate.php
//
// Any PSR-18 client works (Guzzle, Symfony HttpClient…): the client finds the one installed in the project.

declare(strict_types=1);

// the autoloader of this package (a clone), or of the project that installed it (vendor/supscale/sculdoc-client)
foreach ([__DIR__ . '/../vendor/autoload.php', __DIR__ . '/../../../autoload.php'] as $autoload) {
	if (is_file($autoload)) {
		require $autoload;
		break;
	}
}

use Sculdoc\Client\Exception\ValidationException;
use Sculdoc\Client\SculdocClient;

function variable(string $name, ?string $default = null): string
{
	$value = getenv($name);
	if ($value !== false && $value !== '') {
		return $value;
	}
	if ($default === null) {
		fwrite(STDERR, "{$name} is required\n");
		exit(1);
	}

	return $default;
}

$template = variable('SCULDOC_TEMPLATE', 'certificate');
$version = (int) variable('SCULDOC_VERSION', '1');
$json = file_get_contents(variable('SCULDOC_DATA'));
$data = json_decode($json === false ? '' : $json, false, 512, JSON_THROW_ON_ERROR);
// #region sample
$client = new SculdocClient(variable('SCULDOC_URL', 'https://sculdoc.com'), variable('SCULDOC_API_KEY'));
// #endregion

// 1. Dry run: the data is checked against the contract of the version, every issue with its JSON path
$report = $client->validate($template, $version, $data);
if (!$report->getValid()) {
	foreach ($report->getIssues() as $issue) {
		fwrite(STDERR, "{$issue->getPath()}: {$issue->getMessage()}\n");
	}
	exit(1);
}
echo "data valid for {$template} v{$version}\n";

// 2. Synchronous render of the pinned version (production callers never render `latest`)
// #region sample
$pdf = $client->render($template, $version, $data);
$file = variable('SCULDOC_OUT', '.') . "/{$template}-v{$version}.pdf";
$pdf->save($file);
// #endregion
echo "render {$pdf->renderId}: {$pdf->pages} page(s), sha256 {$pdf->sha256} -> {$file}\n";

// 3. Batch of two documents in one ZIP archive, polled with exponential backoff; the idempotency key makes a retry
//    of this call return the same job
$job = $client->runJob(
	[
		'template' => $template,
		'version' => $version,
		'items' => [['data' => $data, 'filename' => 'first.pdf'], ['data' => $data, 'filename' => 'second.pdf']],
		'output' => 'zip',
	],
	'example-' . bin2hex(random_bytes(16)),
);
$archive = $client->jobOutput($job->getId());
echo "job {$job->getId()}: {$archive->getContentType()}, {$archive->getSize()} bytes, {$archive->getUrl()}\n";

// 4. Typed errors: data the contract refuses is a ValidationException (422) with its stable code and issues
try {
	$client->render($template, $version, new stdClass());
	throw new RuntimeException('empty data should have been refused');
} catch (ValidationException $e) {
	$issues = count($e->issues);
	echo "refused as expected: {$e->status} {$e->errorCode}, {$issues} issue(s), request {$e->requestId}\n";
}
