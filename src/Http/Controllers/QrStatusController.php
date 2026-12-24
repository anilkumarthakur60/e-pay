<?php

namespace Anil\EPay\Http\Controllers;

use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Support\QrImage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;

class QrStatusController extends Controller
{
    public function __construct(protected EPayManager $manager) {}

    public function page(Request $request, string $reference): View
    {
        $tx = Transaction::reference($reference)->firstOrFail();

        $code = $tx->meta['qr'] ?? null;
        $success = config('epay.urls.success') ?: url('/');

        return view('epay::qr', [
            'reference' => $reference,
            'currency' => $tx->currency,
            'socketUrl' => $tx->meta['qr_socket'] ?? null,
            'amount' => $tx->money()->toDecimalString(),
            'qrSvg' => is_string($code) && $code !== '' ? QrImage::svg($code) : null,
            'successUrl' => $success,
            'failureUrl' => config('epay.urls.failure') ?: $success,
            'expiresAt' => $tx->expires_at,
            'statusUrl' => route('epay.qr.status', ['reference' => $reference]),
            'webSocketChannel' => 'epay.qr.'.hash('sha256', $reference),
        ]);
    }

    public function status(Request $request, string $reference): JsonResponse
    {
        $tx = Transaction::reference($reference)->first();
        if (! $tx) {
            return response()->json(['message' => 'Unknown payment reference.'], 404);
        }

        if ($tx->status->isTerminal()) {
            return response()->json(['status' => $tx->status->value]);
        }

        try {
            $status = $this->manager->confirm($reference)->status;
        } catch (EPayException|ConnectionException $e) {
            report($e);
            $status = $tx->status; // the page keeps polling
        }

        return response()->json(['status' => $status->value]);
    }
}
