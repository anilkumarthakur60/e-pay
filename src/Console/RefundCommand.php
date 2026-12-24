<?php

namespace Anil\EPay\Console;

use Anil\EPay\DTO\Money;
use Anil\EPay\EPayManager;
use Anil\EPay\Models\Transaction;
use Illuminate\Console\Command;

class RefundCommand extends Command
{
    protected $signature = 'epay:refund {reference : Payment reference} {--amount= : Partial refund amount, such as 100.50, in the currency of the payment} {--reason= : Refund reason} {--void : Cancel the whole payment before the provider settles it}';

    protected $description = 'Refund a completed payment';

    public function handle(EPayManager $manager): int
    {
        $reference = $this->input->getArgument('reference');
        $amount = $this->input->getOption('amount');
        $amount = $amount === null ? null : Money::rupees($amount, Transaction::reference($reference)->value('currency') ?? 'NPR');
        $reason = $this->input->getOption('reason') ?: null;

        if ($this->option('void')) {
            if ($amount) {
                $this->error('A void covers the whole payment; leave out --amount.');

                return self::FAILURE;
            }
            if (! $this->confirm("Void the whole payment [{$reference}]?", true)) {
                return self::SUCCESS;
            }
            $result = $manager->void($reference, $reason);
            $this->line($result->success ? 'Payment voided.' : 'Void failed: '.$result->message);

            return $result->success ? self::SUCCESS : self::FAILURE;
        }

        $description = $amount ? $amount->currency.' '.$amount->toDecimalString() : 'the full remaining amount';
        if (! $this->confirm("Refund {$description} for [{$reference}]?", true)) {
            return self::SUCCESS;
        }

        $result = $manager->refund($reference, $amount, $reason);
        $this->line($result->success ? 'Refund succeeded.' : 'Refund failed.');

        return $result->success ? self::SUCCESS : self::FAILURE;
    }
}
