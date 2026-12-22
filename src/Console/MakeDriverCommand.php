<?php

namespace Anil\EPay\Console;

use Illuminate\Console\GeneratorCommand;
use Symfony\Component\Console\Input\InputArgument;

class MakeDriverCommand extends GeneratorCommand
{
    protected $name = 'epay:make-driver';

    protected $description = 'Create a custom e-pay payment driver';

    protected function getStub(): string
    {
        return __DIR__.'/../../stubs/epay-driver.stub';
    }

    protected function getDefaultNamespace($rootNamespace): string
    {
        return $rootNamespace.'\\PaymentDrivers';
    }

    protected function getArguments(): array
    {
        return [new InputArgument('name', InputArgument::REQUIRED, 'The driver class name')];
    }
}
