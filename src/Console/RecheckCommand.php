<?php

namespace Anil\EPay\Console;

use Anil\EPay\Jobs\RecheckPendingPayment;
use Anil\EPay\Models\Transaction;
use Illuminate\Console\Command;

class RecheckCommand extends Command
{
    protected $signature = 'epay:recheck {reference?* : Specific references} {--sync : Run inline instead of queueing} {--limit=100}';

    protected $description = 'Re-verify pending / ambiguous transactions with their providers';

    public function handle(): int
    {
        if (! config('epay.persistence.enabled', true)) {
            $this->error('Persistence is disabled; nothing to recheck.');

            return self::FAILURE;
        }

        $refs = $this->argument('reference');
        $query = $refs
            ? Transaction::whereIn('reference', $refs)
            : Transaction::dueForRecheck()->orderBy('next_recheck_at')->limit((int) $this->option('limit'));

        $count = 0;
        foreach ($query->cursor() as $tx) {
            $count++;
            $job = new RecheckPendingPayment($tx->reference, force: $refs !== []);
            $this->option('sync') ? dispatch_sync($job) : dispatch($job)->onQueue(config('epay.recheck.queue', 'default'));
        }

        if ($review = Transaction::needsReview()->count()) {
            $this->warn("{$review} payment(s) have no automatic checks left and need review.");
        }
        $this->info("{$count} transaction(s) ".($this->option('sync') ? 'rechecked' : 'queued for recheck').'.');

        return self::SUCCESS;
    }
}
