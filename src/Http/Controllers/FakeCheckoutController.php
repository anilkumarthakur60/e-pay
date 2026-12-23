<?php

namespace Anil\EPay\Http\Controllers;

use Anil\EPay\Drivers\Testing\FakeDriver;
use Anil\EPay\Enums\PaymentStatus;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class FakeCheckoutController extends Controller
{
    public function show(string $reference): View
    {
        $this->guard();
        $state = Cache::get(FakeDriver::CACHE_PREFIX.$reference) ?? throw new NotFoundHttpException;

        return view('epay::fake', [
            'reference' => $reference,
            'amount' => $state['amount'] ?? 0,
            'action' => route('epay.fake.settle', $reference),
        ]);
    }

    public function settle(Request $request, string $reference): RedirectResponse
    {
        $this->guard();
        $status = PaymentStatus::tryFrom((string) $request->input('outcome')) ?? PaymentStatus::Failed;
        $state = FakeDriver::settle($reference, $status) ?? throw new NotFoundHttpException;

        $prefix = trim(config('epay.routes.prefix', 'epay'), '/');
        $target = $status === PaymentStatus::Cancelled
            ? url("/{$prefix}/cancel/fake")
            : url("/{$prefix}/callback/fake");
        $target .= isset($state['merchant']) ? '/'.$state['merchant'] : '';

        return redirect()->to($target.'?'.http_build_query([
            'reference' => $reference,
            'status' => $status->value,
            'amount' => $state['amount'] ?? null,
            'signature' => 'ok',
        ]));
    }

    protected function guard(): void
    {
        if (app()->environment('production')) {
            throw new NotFoundHttpException;
        }
    }
}
