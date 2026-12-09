<?php

// Tour of Sculdoc Sign against a Sculdoc API: render a document and send it for signature by its render id, upload a
// PDF whose anchors place the fields, send it, hand a signing URL to a recipient, verify a PDF, then cancel both
// envelopes and handle a typed error. Two keys: one of access `render` renders, one of access `sign` sends.
//
//   SCULDOC_API_KEY   API key of access `render` (or `publish`) of the organization (required)
//   SCULDOC_SIGN_KEY  API key of access `sign` of the same organization (required)
//   SCULDOC_URL       origin of the API (default https://sculdoc.com)
//   SCULDOC_TEMPLATE  slug of a published template (default certificate)
//   SCULDOC_VERSION   version number to pin (default 1)
//   SCULDOC_DATA      JSON file with data following the contract of that version (required)
//   SCULDOC_SIGN_PDF  PDF with the anchors {{sign:client}} and {{sign:provider}} (required:
//                     examples/sign/service-agreement.pdf of the repository)
//
//   php examples/send_for_signature.php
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

use Sculdoc\Client\Exception\ConflictException;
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

function contents(string $path): string
{
	$contents = file_get_contents($path);
	if ($contents === false) {
		fwrite(STDERR, "{$path} cannot be read\n");
		exit(1);
	}

	return $contents;
}

$baseUrl = variable('SCULDOC_URL', 'https://sculdoc.com');
// #region sample
// one key renders, the other sends for signature
$renderer = new SculdocClient($baseUrl, variable('SCULDOC_API_KEY'));
$sculdoc = new SculdocClient($baseUrl, variable('SCULDOC_SIGN_KEY'));
// #endregion

// 1. Generate, then have it signed: the stored PDF of a render is sent as it is (a page of signatures is added for
//    the signer no field places); the `simple` preset verifies the signer by the link e-mailed to them
$template = variable('SCULDOC_TEMPLATE', 'certificate');
$version = (int) variable('SCULDOC_VERSION', '1');
$data = json_decode(contents(variable('SCULDOC_DATA')), false, 512, JSON_THROW_ON_ERROR);
// #region sample
$rendered = $renderer->render($template, $version, $data);
$fromRender = $sculdoc->sign()->fromRender($rendered->renderId, [
	'title' => "{$template} v{$version}",
	'recipients' => [['key' => 'client', 'name' => 'Ada Example', 'email' => 'ada@example.com', 'preset' => 'simple']],
	'send' => true,
]);
// #endregion
$rendered->getContents();
echo "envelope {$fromRender->getId()} (render {$rendered->renderId}): {$fromRender->getStatus()->value}\n";

// 2. Upload a PDF: its anchors place the fields of each recipient by its key; the client also confirms a code
//    e-mailed to them, and only the evidence is kept once the envelope is closed (`keepDocuments: false`)
$pdf = contents(variable('SCULDOC_SIGN_PDF'));
$draft = $sculdoc->sign()->create($pdf, 'service-agreement.pdf', [
	'title' => 'Service agreement',
	'documentType' => 'service-agreement',
	'recipients' => [
		['key' => 'client', 'name' => 'Ada Example', 'email' => 'ada@example.com', 'verifications' => ['email_link', 'email_code']],
		['key' => 'provider', 'name' => 'Grace Example', 'email' => 'grace@example.com', 'preset' => 'simple'],
	],
	'keepDocuments' => false,
]);
foreach ($draft->getRecipients() as $r) {
	$fields = [];
	foreach ($draft->getFields() as $f) {
		if ($f->getRecipientId() === $r->getId()) {
			$fields[] = "{$f->getType()->value} ({$f->getSource()})";
		}
	}
	$verifications = implode('+', array_map(static fn ($v) => $v->value, $r->getVerifications()));
	echo "  {$r->getKey()}: level {$r->getLevel()->value}, {$verifications}, fields " . implode(', ', $fields) . "\n";
}

// 3. Send the draft, then hand a signing URL (one hour) to a recipient your application identified itself
$sent = $sculdoc->sign()->send($draft->getId());
$provider = null;
foreach ($sent->getRecipients() as $r) {
	if ($r->getKey() === 'provider') {
		$provider = $r;
	}
}
if ($provider === null) {
	throw new RuntimeException('no provider in the envelope');
}
$link = $sculdoc->sign()->signingUrl($sent->getId(), $provider->getId());
$until = $link->getExpiresAt()->format('Y-m-d\TH:i:s.vp');
echo "envelope {$sent->getId()}: {$sent->getStatus()->value}, signing URL of {$provider->getName()} until {$until}\n";
$detail = $sculdoc->sign()->get($sent->getId());
$chain = $detail->getChain()->getValid() ? 'valid' : 'BROKEN';
echo 'journal: ' . count($detail->getEvents()) . " event(s), chain {$chain}\n";

// 4. Public verification of a PDF (anyone may call it): the document to sign carries no signature yet
$prepared = $sculdoc->sign()->document($sent->getId(), 'prepared');
$verification = $sculdoc->sign()->verify($prepared, 'service-agreement.pdf');
echo "verification of the document to sign: {$verification->getVerdict()}\n";

// 5. Cancel both envelopes; a canceled envelope cannot be sent again: a ConflictException with its stable code
foreach ([$fromRender->getId(), $sent->getId()] as $id) {
	$sculdoc->sign()->cancel($id, 'Example');
}
try {
	$sculdoc->sign()->send($sent->getId());
	throw new RuntimeException('a canceled envelope should not be sent');
} catch (ConflictException $e) {
	echo "refused as expected: {$e->status} {$e->errorCode}, request {$e->requestId}\n";
}
