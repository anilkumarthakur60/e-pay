<?php

namespace Anil\EPay\Facades;

use Anil\EPay\Contracts\PaymentGateway;
use Anil\EPay\Drivers\Testing\FakeDriver;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static PaymentGateway driver(string|Provider|null $name = null, ?string $merchant = null)
 * @method static PaymentGateway for(Provider $provider)
 * @method static \Anil\EPay\DTO\PaymentRedirect checkout(\Anil\EPay\DTO\PaymentRequest $request, string|Provider|null $driver = null, mixed $payable = null, ?string $merchant = null, ?\Anil\EPay\Models\PaymentLink $link = null)
 * @method static \Anil\EPay\Models\PaymentLink paymentLink(\Anil\EPay\DTO\Money $amount, ?string $description = null, ?\Illuminate\Database\Eloquent\Model $payable = null, ?\Carbon\CarbonInterface $expiresAt = null, ?string $merchant = null)
 * @method static \Anil\EPay\Support\ProviderHealth health()
 * @method static \Anil\EPay\DTO\PaymentResult confirm(string $reference, string|Provider|null $driver = null, array $context = [])
 * @method static \Anil\EPay\DTO\QrPayload qr(\Anil\EPay\DTO\PaymentRequest $request, string|Provider|null $driver = null, mixed $payable = null, ?string $merchant = null)
 * @method static \Anil\EPay\DTO\RefundResult refund(string $reference, ?\Anil\EPay\DTO\Money $amount = null, ?string $reason = null, array $meta = [])
 * @method static \Anil\EPay\DTO\RefundResult void(string $reference, ?string $reason = null)
 * @method static string newReference(string|Provider|null $driver = null, string $prefix = '')
 * @method static array available(?\Anil\EPay\DTO\Money $amount = null, ?string $merchant = null)
 * @method static \Anil\EPay\Contracts\PaymentGateway withCredentials(string $name, array $credentials)
 * @method static array checkoutJson(\Anil\EPay\DTO\PaymentRequest $request, string|\Anil\EPay\Enums\Provider|null $driver = null, mixed $payable = null, ?string $merchant = null)
 * @method static EPayManager resolveMerchantUsing(\Closure $resolver)
 * @method static \Anil\EPay\Support\TransactionRecorder recorder()
 * @method static \Anil\EPay\DTO\PaymentRedirect initiate(\Anil\EPay\DTO\PaymentRequest $request)
 * @method static \Anil\EPay\DTO\PaymentResult handleCallback(array $payload)
 * @method static \Anil\EPay\DTO\PaymentResult verify(string $reference, ?\Anil\EPay\DTO\Money $expectedAmount = null, array $context = [])
 * @method static \Anil\EPay\DTO\PaymentResult status(string $reference, array $context = [])
 * @method static EPayManager register(string $driver, string $class)
 * @method static EPayManager extend(string $driver, \Closure $creator)
 * @method static array configured()
 * @method static array registered()
 * @method static bool has(string $name)
 * @method static FakeDriver fake()
 * @method static void assertInitiated(string $reference, ?\Closure $callback = null)
 * @method static void assertNothingInitiated()
 * @method static void assertRefunded(string $reference, ?\Anil\EPay\DTO\Money $amount = null)
 * @method static void assertNotRefunded(string $reference)
 * @method static void failNextRefund(string $message = 'Refund declined')
 * @method static \Illuminate\Testing\TestResponse<\Illuminate\Http\JsonResponse> sendWebhook(string $reference, \Anil\EPay\Enums\PaymentStatus $status = \Anil\EPay\Enums\PaymentStatus::Completed)
 * @method static void settleLate(string $reference, \Anil\EPay\Enums\PaymentStatus $status = \Anil\EPay\Enums\PaymentStatus::Completed)
 * @method static void assertWebhookHandled(string $reference, ?string $driver = null)
 *
 * @see EPayManager
 */
class EPay extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return EPayManager::class;
    }
}
