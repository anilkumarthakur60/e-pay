<?php

namespace Anil\EPay\Http\Controllers;

use Anil\EPay\EPayManager;
use Anil\EPay\Models\Transaction;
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

        return view('epay::qr', [
            'reference' => $reference,
            'amount' => $tx->money()->toDecimalString(),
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

        $result = $this->manager->confirm($reference);

        return response()->json(['status' => $result->status->value]);
    }
}
