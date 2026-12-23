<?php

use Anil\EPay\Tests\DatabaseTestCase;
use Anil\EPay\Tests\TestCase;

uses(TestCase::class)->in('Unit', 'Feature', 'Sandbox');
uses(DatabaseTestCase::class)->in('Database');

function jsonFixture(string $path): array
{
    return json_decode((string) file_get_contents(__DIR__.'/Fixtures/'.$path), true, 512, JSON_THROW_ON_ERROR);
}
