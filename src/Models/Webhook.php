<?php

namespace Anil\EPay\Models;

use Anil\EPay\Casts\Payload;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * One webhook delivery. `status` is received, queued or failed, and otherwise the payment status it produced.
 *
 * @property string $id
 * @property string $dedup_key
 * @property string $driver
 * @property ?string $reference
 * @property string $raw_body
 * @property ?array $headers
 * @property ?string $status
 * @property ?array $response_payload
 */
class Webhook extends Model
{
    use HasUlids;

    public const RECEIVED = 'received';

    public const QUEUED = 'queued';

    public const FAILED = 'failed';

    private const ENCRYPTED = 'encrypted:';

    protected $table = 'epay_webhooks';

    protected $guarded = [];

    protected $casts = [
        'headers' => 'array',
        'response_payload' => Payload::class,
    ];

    public function getConnectionName(): ?string
    {
        return config('epay.persistence.connection') ?: parent::getConnectionName();
    }

    /** @return Attribute<string, string> */
    protected function rawBody(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => str_starts_with((string) $value, self::ENCRYPTED)
                ? Crypt::decryptString(substr((string) $value, strlen(self::ENCRYPTED)))
                : (string) $value,
            set: fn (string $value) => $value !== '' && config('epay.retention.encrypt_customer_payloads', false)
                ? self::ENCRYPTED.Crypt::encryptString($value)
                : $value,
        );
    }

    /** Store the delivery once. Form posts have no raw body in PHP, so their fields identify them instead. */
    public static function receive(string $driver, Request $request, ?string $reference, ?string $merchant = null): self
    {
        $body = $request->getContent() ?: json_encode($request->all(), JSON_THROW_ON_ERROR);

        return self::createOrFirst(['dedup_key' => hash('sha256', $driver.'|'.($merchant === null ? '' : $merchant.'|').$body)], [
            'driver' => $driver,
            'reference' => $reference === null ? null : substr($reference, 0, 64),
            'raw_body' => $request->getContent(),
            'headers' => [
                'merchant' => $merchant,
                'content-type' => $request->headers->get('content-type'),
                'request' => self::seal($request),
            ],
            'status' => self::RECEIVED,
        ]);
    }

    /** Signatures and Basic credentials are needed to verify the message again, so they are kept encrypted. */
    private static function seal(Request $request): string
    {
        $server = array_filter(
            $request->server->all(),
            fn ($value, $key) => is_string($value) && $key !== 'HTTP_COOKIE'
                && (str_starts_with($key, 'HTTP_') || in_array($key, ['CONTENT_TYPE', 'PHP_AUTH_USER', 'PHP_AUTH_PW', 'REMOTE_ADDR'], true)),
            ARRAY_FILTER_USE_BOTH,
        );

        return Crypt::encryptString(json_encode([
            'uri' => $request->getRequestUri(),
            'server' => $server,
            'fields' => $request->isJson() ? [] : $request->post(),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    public function isPruned(): bool
    {
        return ! isset($this->headers['request']);
    }

    /** The original request, rebuilt so that drivers can verify its signature again. */
    public function toRequest(): Request
    {
        $sealed = json_decode(Crypt::decryptString((string) ($this->headers['request'] ?? '')), true);

        return Request::create($sealed['uri'], 'POST', $sealed['fields'], [], [], $sealed['server'], $this->raw_body);
    }

    /** Already handled (or safely queued), so a repeat only needs the same answer. */
    public function isHandled(): bool
    {
        return ! in_array($this->status, [self::RECEIVED, self::FAILED], true) && $this->response_payload !== null;
    }
}
