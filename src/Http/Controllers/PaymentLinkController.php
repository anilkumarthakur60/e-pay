<?php

namespace Anil\EPay\Http\Controllers;

use Anil\EPay\DTO\PaymentRequest;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\EPayException;
use Anil\EPay\Models\PaymentLink;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class PaymentLinkController extends Controller
{
    public function __construct(protected EPayManager $manager) {}

    public function show(string $code): View
    {
        $link = PaymentLink::where('code', $code)->firstOrFail();

        return view('epay::pay', [
            'link' => $link,
            'paid' => $link->wasPaid(),
            'methods' => $link->isOpen() ? $this->manager->available($link->money(), $link->merchant) : [],
        ]);
    }

    public function start(Request $request, string $code): Response
    {
        $link = PaymentLink::where('code', $code)->firstOrFail();
        $back = redirect()->to($link->url());
        if (! $link->isOpen()) {
            return $back;
        }
        $method = $request->validate([
            'payment_method' => ['required', 'string', Rule::in(array_column($this->manager->available($link->money(), $link->merchant), 'key'))],
        ])['payment_method'];

        // The customer may have paid an earlier attempt without returning.
        foreach ($link->payments()->pending()->latest()->limit(3)->get() as $attempt) {
            rescue(fn () => $this->manager->confirm($attempt->reference));
        }
        if ($link->wasPaid()) {
            return $back;
        }

        try {
            return $this->manager->checkout(new PaymentRequest(
                amount: $link->money(),
                reference: $this->manager->newReference($this->manager->isFaked() ? null : $method),
                description: $link->description ?? '',
            ), $method, $link->payable, $link->merchant, $link)->toResponse($request);
        } catch (EPayException|ConnectionException $e) {
            report($e);

            return $back->withErrors(['payment_method' => __('epay::messages.link_failed')]);
        }
    }
}
