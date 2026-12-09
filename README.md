<picture>
	<source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/Supscale/sculdoc-php/main/.github/assets/banner-light.png">
	<img alt="Sculdoc PHP SDK: PDF documents, exact at every render" src="https://raw.githubusercontent.com/Supscale/sculdoc-php/main/.github/assets/banner-dark.png">
</picture>

# Sculdoc PHP SDK

[![Packagist](https://img.shields.io/packagist/v/supscale/sculdoc-client)](https://packagist.org/packages/supscale/sculdoc-client)
![PHP](https://img.shields.io/badge/php-8.2%2B-blue)
![PSR-18](https://img.shields.io/badge/http-PSR--18-blue)
[![License: Apache-2.0](https://img.shields.io/badge/license-Apache--2.0-blue)](https://github.com/Supscale/sculdoc-php/blob/main/LICENSE)
[![Docs](https://img.shields.io/badge/docs-sculdoc.com-7c3aed)](https://sculdoc.com/en/docs/integration)

The official PHP client of the [Sculdoc](https://sculdoc.com) API: generate PDF documents from versioned templates,
one at a time or in batches, check data against the contract of a template version, send any PDF for signature with
Sculdoc Sign, and verify webhooks. It fits
Laravel, Symfony, WordPress and Dolibarr applications alike: it sends its requests through the PSR-18 HTTP client
your project already has.

- **Streamed synchronous renders** and **asynchronous jobs** (batches as a ZIP archive or a merged PDF), polled with
  exponential backoff.
- **Typed exceptions**, one class per HTTP status, each carrying the stable machine code of the API.
- **Data contracts**: validate data against a pinned template version, read its JSON Schema.
- **Webhook verification**: HMAC-SHA256, constant-time comparison, replay window.
- **PDF and Word imports**: turn an existing document into a template draft.
- **Sculdoc Sign**: send a render or any PDF for signature (anchors, verifications, presets), follow, remind, cancel,
  download the signed document and its evidence file, verify a signed PDF.
- Response models generated from the OpenAPI document of the API (`Sculdoc\Client\Generated\Model`), strict types.

## Why Sculdoc

- **Exact at every render.** The same template version and the same data give the same PDF, today and in ten years:
  the layout engine, the fonts and the assets are frozen with each version.
- **Versioned templates.** Every publication is an immutable version with its changelog. Your code pins the version it
  was tested with, and the data it sends is checked against the contract of that version (a JSON Schema).
- **Compliant documents.** PDF/A-2b for archiving, PDF/UA-1 for accessibility, Factur-X invoices, and an advanced
  electronic seal with a time stamp.
- **Sculdoc Sign.** Send any PDF for electronic signature, choose how each signer is verified, and keep the signed
  document with its evidence file.

Templates are designed in the Sculdoc editor (or written as code with the
[CLI](https://github.com/Supscale/sculdoc-cli)); this client renders them from your application.

## Contents

- [Why Sculdoc](#why-sculdoc)
- [Installation](#installation)
- [Quick start](#quick-start)
- [Authentication](#authentication)
- [Synchronous renders](#synchronous-renders)
- [Jobs and batches](#jobs-and-batches)
- [Retention](#retention)
- [Data contracts](#data-contracts)
- [Errors](#errors)
- [Retries and idempotency](#retries-and-idempotency)
- [Pagination](#pagination)
- [Webhooks](#webhooks)
- [PDF and Word imports](#pdf-and-word-imports)
- [Sculdoc Sign](#sculdoc-sign)
- [Reference](#reference)
- [Example](#example)
- [Versioning](#versioning)
- [Support](#support)
- [Security](#security)
- [License](#license)

## Installation

```bash
composer require supscale/sculdoc-client
# and, if your project has no PSR-18 client yet:
composer require guzzlehttp/guzzle
```

The client requires PHP 8.2 or later, a PSR-18 HTTP client and PSR-17 factories (Guzzle 7+, Symfony HttpClient with
nyholm/psr7, the HTTP client of your framework…), found by
[php-http/discovery](https://docs.php-http.org/en/latest/discovery.html) when you do not pass them.

## Quick start

```php
use Sculdoc\Client\SculdocClient;

$sculdoc = new SculdocClient('https://sculdoc.com', getenv('SCULDOC_API_KEY'));

$pdf = $sculdoc->render('invoice', 3, ['number' => 'INV-0042']);
$pdf->save('invoice.pdf');
echo "render {$pdf->renderId}: {$pdf->pages} page(s), sha256 {$pdf->sha256}\n";
```

## Authentication

Every call is authenticated with an **API key of your organization**, sent in the `x-api-key` header. Create keys in
the Sculdoc dashboard (Settings → API keys) and keep them out of your source code.

| Access | Allows |
|---|---|
| `render` | Read published templates and their contracts, render documents, run jobs, download documents |
| `publish` | Everything `render` allows, plus creating templates, saving drafts, uploading assets and fonts, publishing versions and importing PDFs |
| `sign` | Sculdoc Sign only: create, send, follow and cancel envelopes, download their documents and evidence files |

A key can also be limited to a folder of templates and to a list of IP ranges. The base URL is the origin of the API,
without the `/v1` prefix (the client adds it).

```php
$sculdoc = new SculdocClient(
	'https://sculdoc.com',
	getenv('SCULDOC_API_KEY'),
	httpClient: $psr18Client,           // discovered when omitted
	requestFactory: $psr17Factory,      // discovered when omitted
	streamFactory: $psr17Factory,       // discovered when omitted
	onWarning: fn ($w) => $logger->warning($w->getMessage(), ['code' => $w->getCode()]), // error_log() by default
);
```

Timeouts and proxies are those of the PSR-18 client you pass (for Guzzle: `new Client(['timeout' => 60])`).

## Synchronous renders

`render` returns the PDF as a stream, with what the API reported about it. Read it once, with `save($path)`,
`getContents()` or `getStream()` (a PSR-7 stream).

```php
$pdf = $sculdoc->render(
	'certificate',
	1,
	$data,
	profile: 'archive',
	locale: 'en',
	idempotencyKey: "certificate-{$number}",
);
return response()->streamDownload(fn () => print($pdf->getContents()), 'certificate.pdf'); // Laravel
```

| Property | Description |
|---|---|
| `renderId` | Id of the render and of the stored document: `getDocument($renderId)` returns a signed URL later |
| `retention` | Retention applied to the document: `organization`, `legal`, `days`, `until_download` or `none` |
| `version` | Version that was rendered |
| `pages`, `sha256` | Page count and SHA-256 digest of the PDF |
| `warnings` | Warnings of the API (also passed to `onWarning`) |

Data is any value `json_encode` writes: arrays, `JsonSerializable` objects, `stdClass`. An empty PHP array is a JSON
list: give `new stdClass()` for an empty object.

**Pin the version in production.** A template version is immutable: a pinned caller always gets the same layout and
the same data contract. `'latest'` is accepted with the warning `version.latest`, and refused with
`422 version.unpinned` when your organization requires pinned versions.

Output profiles: `standard` (default), `archive` (PDF/A) and `accessible` (PDF/UA). `seal: true` (or a level,
`'b-t'`, `'b-lta'`) applies the advanced electronic seal of the organization (PAdES) when its plan includes it.

## Jobs and batches

Large documents and batches go through asynchronous jobs. `runJob` submits a job and waits for it to end; the output
of a batch is a ZIP archive (`'output' => 'zip'`, the default), one merged PDF (`'merged'`) or separate documents only
(`'separate'`).

```php
$job = $sculdoc->runJob(
	[
		'template' => 'certificate',
		'version' => 1,
		'items' => [
			['data' => $first, 'filename' => 'CE-0042.pdf'],
			['data' => $second, 'filename' => 'CE-0043.pdf'],
		],
		'output' => 'zip',
	],
	idempotencyKey: 'certificates-2026-11-18',
	timeout: 300,
);
$archive = $sculdoc->jobOutput($job->getId()); // getUrl(), getExpiresAt(), getContentType(), getSha256(), getSize()
```

- `submitJob($request)` returns at once; `waitForJob($id)` polls with exponential backoff (0.5 s, doubled up to 15 s,
  for 10 minutes at most by default) and returns the succeeded job, or throws `JobFailedException` (`$e->job->getError()`
  tells why) or `JobTimeoutException` (the job goes on).
- Rather than polling, pass a `callbackUrl` in the request, or subscribe to the `job.completed` webhook.
- `jobItems($id, status: 'failed', limit: 100, cursor: $cursor)` lists the documents of a batch, page by page.

## Retention

By default, a document is kept as long as the setting of your organization says. `retention` chooses otherwise for
one render, or one job (`'retention'` in the request):

| `retention` | The PDF |
|---|---|
| `30` (days) | Kept that many days, at most what your plan keeps (`422 retention.exceeds_plan`) |
| `'until_download'` | Deleted after its first download, 24 hours at the latest; a synchronous PDF response is that download |
| `'none'` | Handed back in the response, never stored: synchronous renders only (`422 retention.async_none` for jobs) |

```php
$pdf = $sculdoc->render('payslip', 2, $data, retention: 'none');
$pdf->save('payslip.pdf'); // $pdf->retention is 'none': Sculdoc does not keep it
```

A document not kept throws `GoneException` with the code `document.not_retained` and its `render`: on `getDocument`,
on the replay of the idempotency key of a render `none`, and after the single download of an `until_download`
document. Sculdoc always keeps the journal of the render, its manifest and the SHA-256 of the PDF. A template under
legal hold refuses any retention (`422 retention.legal_hold`), and an organization may disallow a mode
(`422 retention.mode_not_allowed`).

## Data contracts

Every published version has a data contract: a JSON Schema 2020-12 derived from the template. Data is validated
against it on every render; `validate` runs the same check without rendering.

```php
$report = $sculdoc->validate('certificate', 1, $data);
if (!$report->getValid()) {
	foreach ($report->getIssues() as $issue) {
		error_log("{$issue->getPath()}: {$issue->getMessage()}");
	}
}

$schema = $sculdoc->schema('certificate', 1); // JSON Schema of the data, as an array
```

## Errors

Every non-2xx answer throws a subclass of `ApiException`. It carries the HTTP `status` (also `getCode()`), the
stable machine `errorCode` (for example `data.invalid` or `quota.key_renders_per_minute`), an English `errorMessage`
meant for logs, the validation `issues` (each with a JSON `path`) and the `requestId` to quote to support.

| Class | Status | Typical codes |
|---|---|---|
| `BadRequestException` | 400 | `bad_request` (malformed body or parameters) |
| `AuthenticationException` | 401 | `unauthorized` (missing or revoked key) |
| `PermissionDeniedException` | 403 | `forbidden` (key access or folder scope), `api_key.ip_not_allowed`, `plan.feature_required` |
| `NotFoundException` | 404 | `not_found` (template, version, render or job unknown in the organization) |
| `ConflictException` | 409 | `idempotency.mismatch` (key reused with another request) |
| `GoneException` | 410 | `version.archived`, `document.expired` (deleted by the retention policy), `document.not_retained` (`render` gives the render and its manifest) |
| `ValidationException` | 422 | `data.invalid` (data refused by the contract), `version.unpinned`, `render.limits` |
| `RateLimitException` | 429 | `quota.*`; `retryAfter` gives the seconds to wait |
| `ApiException` | other | `unavailable` (503: retry later) |

```php
use Sculdoc\Client\Exception\ApiException;
use Sculdoc\Client\Exception\RateLimitException;
use Sculdoc\Client\Exception\ValidationException;

try {
	$sculdoc->render('certificate', 1, $data);
} catch (ValidationException $e) {
	foreach ($e->issues as $issue) {
		error_log("{$issue->path}: {$issue->message}");
	}
} catch (RateLimitException $e) {
	error_log('rate limited: retry in ' . ($e->retryAfter ?? 60) . ' s');
} catch (ApiException $e) {
	error_log("{$e->status} {$e->errorCode} (request {$e->requestId})");
}
```

All exceptions derive from `Sculdoc\Client\Exception\SculdocException`, including `JobFailedException`,
`JobTimeoutException`, `ImportFailedException`, `ImportTimeoutException` and `WebhookSignatureException`. Errors of
the HTTP client itself (connection refused, timeout) are its own PSR-18 exceptions. The complete catalogue of codes is
in the [API reference](https://sculdoc.com/en/docs/api).

## Retries and idempotency

The client never retries on its own. Retry on `RateLimitException` (after `retryAfter` seconds) and on `503
unavailable`; do not retry other 4xx errors. Send an `idempotencyKey` with renders and jobs: a replay within 24 hours
returns the first result instead of rendering again, and the same key with a different request is a
`ConflictException`.

```php
function withRetry(callable $call, int $attempts = 3): mixed
{
	for ($n = 1; ; $n++) {
		try {
			return $call();
		} catch (ApiException $e) {
			$retryable = $e instanceof RateLimitException || $e->status === 503;
			if (!$retryable || $n === $attempts) {
				throw $e;
			}
			sleep($e instanceof RateLimitException && $e->retryAfter ? $e->retryAfter : 2 ** $n);
		}
	}
}

$pdf = withRetry(fn () => $sculdoc->render('invoice', 3, $data, idempotencyKey: 'INV-0042'));
```

## Pagination

Lists that can grow return one page and a next cursor, `null` on the last page:

```php
$cursor = null;
do {
	$page = $sculdoc->jobItems($job->getId(), status: 'failed', limit: 100, cursor: $cursor);
	foreach ($page->getItems() as $item) {
		error_log("{$item->getIndex()}: {$item->getError()?->getCode()}");
	}
	$cursor = $page->getNextCursor();
} while ($cursor !== null);
```

## Webhooks

Webhook deliveries and job callbacks are signed with HMAC-SHA256 over `<timestamp>.<raw body>`, in the
`X-Sculdoc-Signature` header (`t=<unix seconds>,v1=<hex>`). Verify the **raw** body, before parsing it:

```php
use Sculdoc\Client\Exception\WebhookSignatureException;
use Sculdoc\Client\Webhooks;

$body = file_get_contents('php://input');
try {
	$event = Webhooks::verify(getenv('SCULDOC_WEBHOOK_SECRET'), $_SERVER['HTTP_X_SCULDOC_SIGNATURE'] ?? null, $body);
} catch (WebhookSignatureException) {
	http_response_code(400);
	exit;
}
if (!alreadyProcessed($event->id)) { // deliveries may be retried: dedupe on the id
	handle($event->type, $event->data);
}
http_response_code(200);
```

In Laravel, pass `$request->getContent()` and `$request->header(Webhooks::SIGNATURE_HEADER)`; in Symfony,
`$request->getContent()` and `$request->headers->get(Webhooks::SIGNATURE_HEADER)`. The secret is the `whsec_…` secret
of the subscription, or the callback secret of the organization for the `callbackUrl` of a job. Timestamps more than
5 minutes away are refused (`tolerance`). Event types: `job.completed`, `job.failed`, `job.lost`, `version.published`,
`version.deprecated`, `import.completed`, `import.failed`, `library.version.published`, `conformance.failed`; Sculdoc
Sign: `envelope.sent`, `envelope.viewed`, `recipient.signed`, `recipient.declined`, `envelope.completed`,
`envelope.expired`, `envelope.canceled` (`$event->isSignEvent()`, then `$event->signData()` reads the payload as a
`SignWebhookData`: `envelopeId`, `title`, `status`, and the recipient, the reason or the digests); seal mandates:
`seal_mandate.activated`, `seal_mandate.canceled`, `seal_mandate.revoked`, `seal_mandate.expired`.

```php
if ($event->isSignEvent()) {
	$sign = $event->signData();
	if ($event->type === 'envelope.completed') {
		archive($sign->envelopeId, $sign->finalSha256); // download it with $sculdoc->sign()->document($sign->envelopeId)
	}
}
```

## PDF and Word imports

An import turns an existing PDF or Word document into a new template whose draft reproduces the document, with the
variable candidates to review in the editor (API key with `publish` access).

```php
$import = $sculdoc->imports()->run(file_get_contents('invoice.pdf'), ['fileName' => 'invoice.pdf', 'folderId' => $folderId]);
$candidates = $sculdoc->imports()->candidates($import->getId(), 'suspect');
```

The document (50 MB at most) is uploaded straight to the storage through a signed URL, never with the API key.
Options: `mode` (`flow` by default, `zones` or `background`), `profile`, `templateName`, `folderId`, `templateId` (a
new draft of an existing template), `ocr`, `llm`, and `clusters` for batches of 2 to 50 exemplars of one model
(`imports()->createBatch`, `imports()->runBatch`). `imports()->wait` throws `ImportFailedException` or
`ImportTimeoutException`.

## Sculdoc Sign

Sculdoc Sign sends a PDF to recipients who sign it through the link e-mailed to them; the last signature seals the
final document with its evidence file. The calls need an API key with `sign` access (it sees the envelopes only):
render with a `render` key, then send with a `sign` key.

```php
$signer = new SculdocClient('https://sculdoc.com', getenv('SCULDOC_SIGN_KEY'));

// generate, then have it signed: the stored PDF of a render, sent as it is
$envelope = $signer->sign()->fromRender($pdf->renderId, [
	'title' => 'Contract INV-0042',
	'documentType' => 'service-agreement',
	'recipients' => [['key' => 'client', 'name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'preset' => 'reinforced', 'phone' => '+33612345678']],
	'send' => true,
]);

// any PDF, uploaded as multipart: the anchors {{sign:client}} of its text place the fields of the recipient `client`
$draft = $signer->sign()->create(file_get_contents('agreement.pdf'), 'agreement.pdf', [
	'title' => 'Service agreement',
	'recipients' => [['key' => 'client', 'name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'verifications' => ['email_link', 'email_code']]],
	'keepDocuments' => false, // keep the evidence only, once the envelope is closed
]);
$signer->sign()->send($draft->getId());
```

The options are an array with the keys of the API (`title` and `recipients` required, typed for PHPStan); an option
left out or null is not sent, and the API applies its default (parallel order, French, 30 days, a page of signatures
for the signers no field places, the documents kept). A recipient may also be a generated `SignRecipientInput`.
Responses are the generated models (`SignEnvelopePlaced`, `SignEnvelope`, `SignEnvelopeDetail`, `SignVerification`…).

- **Recipients**: `name`, `email`, `role` (`signer`, `approver`, `cc`), `routingOrder` (with `'signingOrder' =>
  'sequential'`), and what Sculdoc checks before their signature: `verifications` (`email_link`, `email_code`,
  `sms_code`) or a `preset` (`simple`, `reinforced`: link and code by SMS to `phone`). The level is deduced from them;
  `sign()->guide()` gives the recommended and minimum level of each `documentType` (an envelope under the minimum is
  refused unless `'levelAcknowledged' => true`).
- **Fields**: anchors in the text of the PDF (`{{sign:<key>}}`, `{{sign:<key>:initials}}`, `:date`, `:name`, with an
  optional size `:60x20` in mm), signature fields already in the PDF or coordinates (`fields`), or
  `sign()->setFields($id, ['fields' => …])` on a draft; a page of signatures is added for the signers no field places
  (`signaturePage`).
- **Follow-up**: `get` (journal and check of its chain), `list`, `overview`, `remind`, `reassign` (correct an
  address), `unblockOtp`, `signingUrl` (a one-hour link for a recipient your application identified), `cancel`,
  `duplicate`, `delete` (a draft).
- **Documents**, as strings of bytes: `document($id, 'final' | 'prepared' | 'original')`, `proof($id)` (the evidence
  file), `page($id, $page)` (PNG of a page), `appearance($id, $recipientId)`.
- **Verification**: `verify($pdf)` checks every signature of a PDF and finds its envelope; `verifyDigest($envelopeId,
  $sha256)` asks whether an envelope recorded a document of this SHA-256. Public: any key, or none, may call it.

Errors of Sign are the typed exceptions above with a `sign.*` code, e.g. `ConflictException` `sign.not_draft` when
sending an envelope already sent, `ValidationException` `sign.level_below_minimum`.

## Reference

| Method | Description |
|---|---|
| `render($template, $version, $data, …)` | Synchronous render, PDF streamed (`RenderedPdf`) |
| `renderRequest($request)` | The same, from a request array |
| `getRender($id)` | Details of a render |
| `getDocument($id)` | Signed URL of a stored PDF (a render, or an item of a batch) |
| `submitJob($request)` | Submit an asynchronous job (one document or a batch) |
| `getJob($id)` | Status of a job |
| `waitForJob($id, …)` | Poll until the job ends |
| `runJob($request, …)` | `submitJob`, then `waitForJob` |
| `jobItems($id, …)` | Documents of a batch, paginated |
| `jobOutput($id)` | Signed URL of the ZIP archive or merged PDF of a batch |
| `validate($template, $version, $data)` | Check data against the contract of a version, without rendering |
| `templates($folderId = null)` | Templates of the organization, or of one folder |
| `versions($template)` | Versions of a template |
| `version($template, $version)` | One version (a number, `'latest'` or `'draft'`) |
| `schema($template, $version)` | JSON Schema of the data of a version |
| `imports()->create`, `createBatch`, `fromAsset`, `get`, `list`, `candidates`, `wait`, `run`, `runBatch` | PDF and Word imports |
| `sign()->create`, `fromRender`, `get`, `list`, `send`, `setFields`, `page`, `remind`, `reassign`, `unblockOtp`, `duplicate`, `overview`, `signingUrl`, `cancel`, `delete`, `document`, `proof`, `appearance`, `guide`, `verify`, `verifyDigest` | Sculdoc Sign |
| `call($method, $path, …)`, `callJson($method, $path, $body, $model)` | Any other operation of the API, with typed exceptions |
| `Webhooks::verify($secret, $signature, $body)` | Verify a webhook delivery and return its event |

The response models of every operation are in `Sculdoc\Client\Generated\Model`; `callJson` decodes into any of them.

## Example

`examples/render_certificate.php`, shipped in this package, validates data, renders a pinned version, runs a batch
and handles a typed exception. `examples/send_for_signature.php` sends a render for signature by its id, uploads a PDF
whose anchors place the fields, sends it, hands a signing URL to a recipient, verifies a PDF and cancels. They run
against any Sculdoc API:

```bash
SCULDOC_API_KEY=sk_… SCULDOC_TEMPLATE=certificate SCULDOC_VERSION=1 SCULDOC_DATA=data.json \
	php vendor/supscale/sculdoc-client/examples/render_certificate.php
SCULDOC_API_KEY=sk_… SCULDOC_SIGN_KEY=sk_… SCULDOC_TEMPLATE=certificate SCULDOC_VERSION=1 SCULDOC_DATA=data.json \
	SCULDOC_SIGN_PDF=agreement.pdf php vendor/supscale/sculdoc-client/examples/send_for_signature.php
```

## Versioning

The official clients (TypeScript, Python, Java, .NET, PHP and Go) share one version number and are released together,
following [Semantic Versioning](https://semver.org): a minor version adds operations of the API, and only a major
version removes or changes one. They call version 1 of the API (`/v1`), whose changes are only additions: a client
keeps working when the API evolves. Each release is described in
[CHANGELOG.md](https://github.com/Supscale/sculdoc-php/blob/main/CHANGELOG.md).

## Support

- [Integration guide](https://sculdoc.com/en/docs/integration) · [Webhooks](https://sculdoc.com/en/docs/webhooks)
- [Sculdoc Sign](https://sculdoc.com/en/docs/sign) · [Levels of signature](https://sculdoc.com/en/docs/sign-levels)
- [API reference](https://sculdoc.com/en/docs/api)
- Questions and bug reports: [issues of this repository](https://github.com/Supscale/sculdoc-php/issues), or
  [contact@supscale.com](mailto:contact@supscale.com).

## Security

Please do not report a vulnerability in a public issue: follow
[SECURITY.md](https://github.com/Supscale/sculdoc-php/blob/main/SECURITY.md).

## License

[Apache-2.0](https://github.com/Supscale/sculdoc-php/blob/main/LICENSE). Copyright 2026 Supscale.
