<?php

namespace Anil\EPay\Console;

use Anil\EPay\DTO\Money;
use Anil\EPay\EPayManager;
use Illuminate\Console\Command;

class RefundCommand extends Command
{
    protected $signature = 'epay:refund {reference : Payment reference} {--amount= : Partial refund amount in rupees} {--reason= : Refund reason} {--void : Cancel the whole payment before the provider settles it}';

    protected $description = 'Refund a completed payment';

    public function handle(EPayManager $manager): int
    {
        $reference = (string) $this->argument('reference');
        $amount = $this->option('amount') !== null ? Money::rupees((string) $this->option('amount')) : null;
        $reason = $this->option('reason') ? (string) $this->option('reason') : null;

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

        $description = $amount ? $amount->toDecimalString().' rupees' : 'the full remaining amount';
        if (! $this->confirm("Refund {$description} for [{$reference}]?", true)) {
            return self::SUCCESS;
        }

        $result = $manager->refund($reference, $amount, $reason);
        $this->line($result->success ? 'Refund succeeded.' : 'Refund failed.');

        return $result->success ? self::SUCCESS : self::FAILURE;
    }
}
