<?php

namespace Anil\EPay\Console;

use Anil\EPay\Enums\Capability;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\EPayException;
use Illuminate\Console\Command;
use Throwable;

class DriversCommand extends Command
{
    protected $signature = 'epay:drivers';

    protected $description = 'List configured payment drivers, their mode, channel and capabilities';

    public function handle(EPayManager $manager): int
    {
        $rows = [];
        foreach ($manager->configured() as $name) {
            try {
                $d = $manager->driver($name);
                $caps = array_map(fn (Capability $c) => $c->value, array_filter(Capability::cases(), $d->supports(...)));
                $meta = $d->metadata();
                $state = $meta['verified'] ? '<info>ready</info>' : '<comment>ready (unverified endpoints)</comment>';
                $rows[] = [$name, $meta['label'], $meta['channel'], $d->mode()->value, implode(', ', $caps) ?: '-', $state];
            } catch (EPayException $e) {
                $rows[] = [$name, config("epay.drivers.$name.driver", $name), '-', config("epay.drivers.$name.mode", '-'), '-', '<comment>'.$e->getMessage().'</comment>'];
            } catch (Throwable $e) {
                $rows[] = [$name, config("epay.drivers.$name.driver", $name), '-', '-', '-', '<error>'.$e->getMessage().'</error>'];
            }
        }
        $this->table(['Instance', 'Provider', 'Channel', 'Mode', 'Capabilities', 'Status'], $rows);

        return self::SUCCESS;
    }
}
