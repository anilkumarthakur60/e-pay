<?php

use Anil\EPay\Enums\PaymentStatus;
use Illuminate\Support\Facades\Artisan;

function documentation(string $page): string
{
    return (string) file_get_contents(__DIR__."/../../docs/{$page}.md");
}

it('documents every command with options that exist', function () {
    $page = documentation('reference/commands');
    $commands = array_filter(Artisan::all(), fn (string $name) => str_starts_with($name, 'epay:'), ARRAY_FILTER_USE_KEY);

    expect($commands)->not->toBeEmpty();
    foreach ($commands as $name => $command) {
        expect(preg_match('/^\| `'.preg_quote($name, '/').'([ `].*?)`? \|/m', $page, $row))->toBe(1, "{$name} is not documented");
        preg_match_all('/--([a-z-]+)/', $row[1], $options);
        foreach ($options[1] as $option) {
            expect($command->getDefinition()->hasOption($option))->toBeTrue("{$name} has no --{$option}");
        }
    }
});

it('documents every event and status', function () {
    foreach (glob(__DIR__.'/../../src/Events/*.php') ?: [] as $file) {
        if (($event = basename($file, '.php')) !== 'PaymentEvent') {
            expect(documentation('reference/events'))->toContain("| `{$event}` |");
        }
    }
    foreach (PaymentStatus::cases() as $status) {
        expect(documentation('reference/statuses'))->toContain("| `{$status->value}` |");
    }
});

it('documents only settings that exist', function () {
    preg_match_all('/`(EPAY_[A-Z_]+)`/', documentation('configuration'), $documented);

    expect($documented[1])->not->toBeEmpty();
    foreach (array_unique($documented[1]) as $variable) {
        expect((string) file_get_contents(__DIR__.'/../../config/epay.php'))->toContain("'{$variable}'");
    }
});

it('links every page from the sidebar', function () {
    $config = (string) file_get_contents(__DIR__.'/../../docs/.vitepress/config.js');
    foreach ([...glob(__DIR__.'/../../docs/*.md') ?: [], ...glob(__DIR__.'/../../docs/{guides,providers,reference}/*.md', GLOB_BRACE) ?: []] as $file) {
        $page = preg_replace('#^.*/docs(/.*)\.md$#', '$1', $file);
        if ($page !== '/index') {
            expect($config)->toContain("link: '{$page}'");
        }
    }
});
