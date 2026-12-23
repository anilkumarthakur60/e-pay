<?php

namespace Anil\EPay\Console;

use Anil\EPay\Models\Webhook;
use Anil\EPay\Support\WebhookProcessor;
use Illuminate\Console\Command;
use Throwable;

class WebhookReplayCommand extends Command
{
    protected $signature = 'epay:webhook-replay {id?* : Stored webhook ids} {--failed : Replay every failed webhook}';

    protected $description = 'Process stored webhooks again';

    public function handle(WebhookProcessor $processor): int
    {
        $ids = (array) $this->argument('id');
        if ($ids === [] && ! $this->option('failed')) {
            $this->error('Give one or more webhook ids, or use --failed.');

            return self::FAILURE;
        }

        $webhooks = $ids ? Webhook::whereKey($ids)->get() : Webhook::where('status', Webhook::FAILED)->oldest()->get();
        $failed = count(array_diff($ids, $webhooks->modelKeys()));
        if ($failed) {
            $this->error("{$failed} webhook id(s) were not found.");
        }

        foreach ($webhooks as $webhook) {
            if ($webhook->isPruned()) {
                $failed++;
                $this->error("{$webhook->id}: the message was pruned and cannot be replayed.");

                continue;
            }
            try {
                $processor->process($webhook);
                $this->line("{$webhook->id}: {$webhook->status}");
            } catch (Throwable $e) {
                $failed++;
                $this->error("{$webhook->id}: {$e->getMessage()}");
            }
        }
        $this->info(($webhooks->count()).' webhook(s) replayed.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
