<?php

declare(strict_types=1);

namespace Sculdoc\Client;

use Sculdoc\Client\Exception\ApiException;
use Sculdoc\Client\Exception\ConflictException;
use Sculdoc\Client\Generated\Model\ListSignEnvelopes200Response;
use Sculdoc\Client\Generated\Model\RemindSignEnvelope200Response;
use Sculdoc\Client\Generated\Model\SignEnvelope;
use Sculdoc\Client\Generated\Model\SignEnvelopeDetail;
use Sculdoc\Client\Generated\Model\SignEnvelopePlaced;
use Sculdoc\Client\Generated\Model\SignFieldInputAnyOf;
use Sculdoc\Client\Generated\Model\SignFieldInputAnyOf1;
use Sculdoc\Client\Generated\Model\SignEnvelopeUpdate;
use Sculdoc\Client\Generated\Model\SignFieldsUpdate;
use Sculdoc\Client\Generated\Model\SignGuide;
use Sculdoc\Client\Generated\Model\SignOverview;
use Sculdoc\Client\Generated\Model\SignRecipientInput;
use Sculdoc\Client\Generated\Model\SignRecipientUrl;
use Sculdoc\Client\Generated\Model\SignVerification;

/**
 * Sculdoc Sign: any PDF (or a render of the organization) sent to recipients who sign it through the link e-mailed to
 * them; the last signature seals the final document with its evidence file. Requires an API key with `sign` access;
 * events `envelope.sent`, `envelope.viewed`, `recipient.signed`, `recipient.declined`, `envelope.completed`,
 * `envelope.expired` and `envelope.canceled` ({@see WebhookEvent::isSignEvent()}).
 *
 * Options of an envelope (keys of the API, `title` and `recipients` required): `message`, `signingOrder` (`parallel`
 * by default, or `sequential` by `routingOrder`), `locale` (`fr` by default, or `en`), `expiresInDays` (30 by
 * default), `reminderDays` (days after the invitation; 2 and 5 by default), `recipients`, `fields` (signature fields
 * of the PDF by `name`, or coordinates `page` from 0, `x`, `y`, `w`, `h`, `unit` `pt` or `mm`), `anchors`
 * (`['hide' => false]` leaves the anchor texts visible), `signaturePage` (`auto`, `always` or `never`),
 * `documentType` and `documentCountry` (the level the guide recommends: {@see guide()}), `levelAcknowledged` (confirms
 * a level under the minimum of `documentType`), `keepDocuments` (`false` keeps the evidence only once the envelope is
 * closed) and `send` (`true` sends it at once, a draft otherwise). An option left out, or null, is not sent: the API
 * applies its default.
 *
 * A recipient: `name`, `email`, `key` (its name in the anchors `{{sign:client}}`), `role` (`signer`, `approver` or
 * `cc`), `routingOrder`, `verifications` (`email_link`, `email_code`, `sms_code`) or `preset` (`simple`, `reinforced`),
 * `phone` (E.164) and `phoneSource` (`sender` or `recipient`); an array, or a generated {@see SignRecipientInput}.
 *
 * @phpstan-type SignRecipientOptions array{
 *     name: string,
 *     email: string,
 *     key?: string,
 *     phone?: string|null,
 *     role?: string,
 *     routingOrder?: int,
 *     verifications?: list<string>,
 *     preset?: string,
 *     phoneSource?: string|null,
 *     level?: string,
 * }
 * @phpstan-type SignFieldOptions array{
 *     recipient: string,
 *     type?: string,
 *     name?: string,
 *     page?: int,
 *     x?: int|float,
 *     y?: int|float,
 *     w?: int|float,
 *     h?: int|float,
 *     unit?: string,
 * }
 * @phpstan-type SignEnvelopeOptions array{
 *     title: string,
 *     recipients: list<SignRecipientOptions|SignRecipientInput>,
 *     message?: string|null,
 *     signingOrder?: string|null,
 *     locale?: string|null,
 *     expiresInDays?: int|null,
 *     reminderDays?: list<int>|null,
 *     fields?: list<SignFieldOptions|SignFieldInputAnyOf|SignFieldInputAnyOf1>|null,
 *     anchors?: array{hide?: bool}|null,
 *     signaturePage?: string|null,
 *     documentType?: string|null,
 *     documentCountry?: string|null,
 *     levelAcknowledged?: bool|null,
 *     keepDocuments?: bool|null,
 *     send?: bool|null,
 * }
 * @phpstan-type SignEnvelopeChanges array{
 *     title?: string,
 *     message?: string|null,
 *     signingOrder?: string,
 *     locale?: string,
 *     expiresInDays?: int,
 *     reminderDays?: list<int>,
 *     recipients?: list<SignRecipientOptions|array{id?: string, name: string, email: string}>,
 *     documentType?: string|null,
 *     documentCountry?: string|null,
 *     levelAcknowledged?: bool,
 *     keepDocuments?: bool,
 * }
 * @phpstan-type SignFieldsBody array{
 *     fields: list<array{recipient: string, type?: string, name?: string, page?: int, box?: list<int|float>}>,
 *     signaturePage?: string,
 * }
 */
final class Sign
{
	/**
	 * @internal Use {@see SculdocClient::sign()}.
	 */
	public function __construct(private readonly SculdocClient $client)
	{
	}

	/**
	 * Creates an envelope from a PDF (25 MB at most, uploaded as `multipart/form-data`) and its recipients; a draft
	 * unless `send` is true. The anchors of its text (`{{sign:client}}`, `{{sign:client:initials}}`) place the fields of
	 * each recipient by its `key`.
	 *
	 * @param string $pdf Content of the PDF, e.g. `file_get_contents('agreement.pdf')`
	 * @param string $fileName Name of the file, e.g. `agreement.pdf`
	 * @param SignEnvelopeOptions $options See the class
	 *
	 * @return SignEnvelopePlaced The envelope, its fields and what was read of its document (page sizes, fields of
	 *     the PDF, anchors, warnings)
	 *
	 * @throws ApiException
	 */
	public function create(string $pdf, string $fileName, array $options): SignEnvelopePlaced
	{
		return $this->client->callMultipart(
			'/sign/envelopes',
			['envelope' => self::json(self::options($options))],
			'document',
			$fileName,
			$pdf,
			'application/pdf',
			SignEnvelopePlaced::class,
		);
	}

	/**
	 * Creates an envelope from the stored PDF of a render of the organization, sent for signature as it is.
	 *
	 * @param SignEnvelopeOptions $options See the class
	 *
	 * @throws ApiException
	 */
	public function fromRender(string $renderId, array $options): SignEnvelopePlaced
	{
		return $this->client->callJson(
			'POST',
			'/sign/envelopes',
			self::options($options) + ['renderId' => $renderId],
			SignEnvelopePlaced::class,
		);
	}

	/**
	 * An envelope with its fields, the placement read from its document, its chained journal and the check of its
	 * chain.
	 *
	 * @throws ApiException
	 */
	public function get(string $id): SignEnvelopeDetail
	{
		return $this->client->callJson('GET', self::path($id), null, SignEnvelopeDetail::class);
	}

	/**
	 * One page of envelopes; pass `getNextCursor()` as `$cursor` for the next one.
	 *
	 * @param string|null $status `draft`, `sent`, `completed`, `declined`, `expired` or `canceled`
	 * @param string|null $q Title, or name or e-mail address of a recipient
	 * @param string|null $from First day of creation (`YYYY-MM-DD`, UTC)
	 * @param string|null $to Last day of creation (`YYYY-MM-DD`, UTC)
	 *
	 * @throws ApiException
	 */
	public function list(
		?string $status = null,
		?string $q = null,
		?string $from = null,
		?string $to = null,
		?int $limit = null,
		?string $cursor = null,
	): ListSignEnvelopes200Response {
		$query = array_filter(
			['status' => $status, 'q' => $q, 'from' => $from, 'to' => $to, 'limit' => $limit, 'cursor' => $cursor],
			static fn ($v): bool => $v !== null && $v !== '',
		);
		$path = '/sign/envelopes' . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));

		return $this->client->callJson('GET', $path, null, ListSignEnvelopes200Response::class);
	}

	/**
	 * Sends a draft to its recipients.
	 *
	 * @throws ConflictException The envelope is not a draft (`sign.not_draft`)
	 * @throws ApiException
	 */
	public function send(string $id): SignEnvelope
	{
		return $this->client->callJson('POST', self::path($id, 'send'), null, SignEnvelope::class);
	}

	/**
	 * Changes a draft before it is sent: its terms and, when given, the whole list of its recipients (a recipient kept
	 * by its `id` keeps its fields; a missing one is removed with them). The terms left out stay as they are.
	 *
	 * @param SignEnvelopeChanges|SignEnvelopeUpdate $changes
	 *
	 * @throws ApiException `sign.not_draft` (409) once the envelope is sent
	 */
	public function update(string $id, array|SignEnvelopeUpdate $changes): SignEnvelopePlaced
	{
		return $this->client->callJson('PATCH', self::path($id), $changes, SignEnvelopePlaced::class);
	}

	/**
	 * Places the fields of a draft by hand; they replace all its fields. A field is a signature field of the PDF by
	 * `name`, or a `box` `[x1, y1, x2, y2]` in points from the bottom left of its `page` (from 0).
	 *
	 * @param SignFieldsBody|SignFieldsUpdate $body `fields`, and `signaturePage` (`auto`, `always` or `never`)
	 *
	 * @throws ApiException
	 */
	public function setFields(string $id, array|SignFieldsUpdate $body): SignEnvelopePlaced
	{
		return $this->client->callJson('PUT', self::path($id, 'fields'), $body, SignEnvelopePlaced::class);
	}

	/**
	 * A page of the original document (from 0) as a PNG image.
	 *
	 * @param 600|1000|1600 $width Width of the image in pixels
	 *
	 * @return string The PNG image
	 *
	 * @throws ApiException
	 */
	public function page(string $id, int $page, int $width = 1000): string
	{
		return $this->bytes(self::path($id, 'pages', (string) $page) . "?width={$width}", 'image/png');
	}

	/**
	 * Reminds every recipient awaited, or those given; besides, the API reminds them on the days of `reminderDays`.
	 *
	 * @param list<string>|null $recipientIds
	 *
	 * @return RemindSignEnvelope200Response `getReminded()`: the number of recipients reminded
	 *
	 * @throws ApiException
	 */
	public function remind(string $id, ?array $recipientIds = null): RemindSignEnvelope200Response
	{
		$body = $recipientIds !== null ? ['recipientIds' => $recipientIds] : null;

		return $this->client->callJson('POST', self::path($id, 'remind'), $body, RemindSignEnvelope200Response::class);
	}

	/**
	 * Corrects the e-mail address (and the name) of a recipient who has not signed: a new link, the former one revoked.
	 *
	 * @throws ApiException
	 */
	public function reassign(string $id, string $recipientId, string $email, ?string $name = null): SignEnvelope
	{
		$body = array_filter(['email' => $email, 'name' => $name], static fn ($v): bool => $v !== null);

		return $this->client->callJson(
			'POST',
			self::path($id, 'recipients', $recipientId, 'reassign'),
			$body,
			SignEnvelope::class,
		);
	}

	/**
	 * Unblocks a recipient blocked by wrong one-time codes (their number checked with them): the wrong codes before no
	 * longer count.
	 *
	 * @throws ApiException
	 */
	public function unblockOtp(string $id, string $recipientId): SignEnvelope
	{
		return $this->client->callJson(
			'POST',
			self::path($id, 'recipients', $recipientId, 'otp', 'unblock'),
			null,
			SignEnvelope::class,
		);
	}

	/**
	 * A new draft with the document, the terms and the recipients of an envelope.
	 *
	 * @throws ApiException
	 */
	public function duplicate(string $id): SignEnvelope
	{
		return $this->client->callJson('POST', self::path($id, 'duplicate'), null, SignEnvelope::class);
	}

	/**
	 * The envelopes of the organization at a glance: drafts, awaiting signatures, closed this month.
	 *
	 * @throws ApiException
	 */
	public function overview(): SignOverview
	{
		return $this->client->callJson('GET', '/sign/overview', null, SignOverview::class);
	}

	/**
	 * A signing URL (one hour) for a recipient your application identified itself: open it in a new window or a web
	 * view (the page refuses to be framed); the evidence file says so (`sender-app`).
	 *
	 * @return SignRecipientUrl `getUrl()` and `getExpiresAt()`
	 *
	 * @throws ApiException
	 */
	public function signingUrl(string $id, string $recipientId): SignRecipientUrl
	{
		return $this->client->callJson(
			'POST',
			self::path($id, 'recipients', $recipientId, 'signing-url'),
			null,
			SignRecipientUrl::class,
		);
	}

	/**
	 * Cancels an envelope; a canceled envelope cannot be sent again.
	 *
	 * @param string|null $reason Shown to the recipients and kept in the journal
	 *
	 * @throws ApiException
	 */
	public function cancel(string $id, ?string $reason = null): SignEnvelope
	{
		return $this->client->callJson('POST', self::path($id, 'cancel'), ['reason' => $reason], SignEnvelope::class);
	}

	/**
	 * Deletes a draft only: a sent envelope is kept (cancel it).
	 *
	 * @throws ApiException
	 */
	public function delete(string $id): void
	{
		$this->client->call('DELETE', self::path($id));
	}

	/**
	 * The PDF of an envelope.
	 *
	 * @param 'final'|'current'|'prepared'|'original' $version `final` (sealed, evidence file attached) once completed,
	 *     `current` (as it stands, with the signatures applied so far), `prepared` (the document the recipients sign:
	 *     page of signatures added, anchors masked), or the `original`
	 *
	 * @return string The PDF
	 *
	 * @throws ApiException
	 */
	public function document(string $id, string $version = 'final'): string
	{
		return $this->bytes(self::path($id, 'document') . '?version=' . rawurlencode($version), 'application/pdf');
	}

	/**
	 * The evidence file of an envelope (PDF).
	 *
	 * @return string The PDF
	 *
	 * @throws ApiException
	 */
	public function proof(string $id): string
	{
		return $this->bytes(self::path($id, 'proof'), 'application/pdf');
	}

	/**
	 * The image of the signature a recipient drew, typed or imported, once they signed.
	 *
	 * @return string The PNG image
	 *
	 * @throws ApiException
	 */
	public function appearance(string $id, string $recipientId): string
	{
		return $this->bytes(self::path($id, 'recipients', $recipientId, 'appearance'), 'image/png');
	}

	/**
	 * The guide "which level for which document" (public): each `documentType` with its recommended and minimum levels.
	 * An envelope under the minimum of its type is refused unless `levelAcknowledged` is true.
	 *
	 * @throws ApiException
	 */
	public function guide(): SignGuide
	{
		return $this->client->callJson('GET', '/sign/guide', null, SignGuide::class);
	}

	/**
	 * Public verification of a signed PDF (read in memory, never stored; anyone may call it): each signature, the
	 * verdict (`valid`, `modified`, `invalid`, `unsigned`) and the envelope of Sculdoc Sign it belongs to.
	 *
	 * @param string $pdf Content of the PDF
	 *
	 * @throws ApiException
	 */
	public function verify(string $pdf, string $fileName = 'document.pdf'): SignVerification
	{
		return $this->client->callMultipart(
			'/sign/public/verify',
			[],
			'document',
			$fileName,
			$pdf,
			'application/pdf',
			SignVerification::class,
		);
	}

	/**
	 * Whether an envelope recorded a document of this SHA-256 digest (`getRecord()`), without sending the PDF.
	 *
	 * @throws ApiException
	 */
	public function verifyDigest(string $envelopeId, string $sha256): SignVerification
	{
		return $this->client->callJson(
			'POST',
			'/sign/public/verify',
			['envelopeId' => $envelopeId, 'sha256' => $sha256],
			SignVerification::class,
		);
	}

	/**
	 * Path of an envelope, then of its sub-resources; each segment URL-encoded.
	 */
	private static function path(string $id, string ...$segments): string
	{
		return '/sign/envelopes/' . implode('/', array_map('rawurlencode', [$id, ...$segments]));
	}

	/**
	 * Content of a binary answer (PDF or PNG).
	 */
	private function bytes(string $path, string $accept): string
	{
		return (string) $this->client->call('GET', $path, null, null, $accept)->getBody();
	}

	/**
	 * The options as the API reads them: what is null or left out is not sent (the API applies its default), and the
	 * source of the document (`renderId`, `document`) is the call's own.
	 *
	 * @param array<string, mixed> $options
	 *
	 * @return array<string, mixed>
	 */
	private static function options(array $options): array
	{
		$kept = array_filter(
			array_diff_key($options, ['renderId' => true, 'document' => true]),
			static fn ($v): bool => $v !== null,
		);
		foreach (['recipients', 'fields'] as $list) {
			if (is_array($kept[$list] ?? null)) {
				$kept[$list] = array_map(
					static fn ($item) => is_array($item) ? array_filter($item, static fn ($v): bool => $v !== null) : $item,
					$kept[$list],
				);
			}
		}
		// an empty `anchors` is a JSON object, not a list
		if (($kept['anchors'] ?? null) === []) {
			$kept['anchors'] = new \stdClass();
		}

		return $kept;
	}

	/**
	 * JSON of the part `envelope` of a multipart creation.
	 */
	private static function json(mixed $value): string
	{
		try {
			return json_encode(
				$value,
				JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
			);
		} catch (\JsonException $e) {
			throw new Exception\SculdocException("the envelope cannot be encoded as JSON: {$e->getMessage()}", 0, $e);
		}
	}
}
