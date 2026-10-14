<?php

namespace Anil\EPay\Support;

use Anil\EPay\Enums\Mode;

/** Small helper to pick a sandbox/live endpoint and honour a QA override. */
final class Endpoints
{
    public function __construct(
        private readonly Mode $mode,
        private readonly array $sandbox,
        private readonly array $live,
        private readonly array $overrides = [],
    ) {}

    public function get(string $key): string
    {
        if (isset($this->overrides[$key]) && $this->overrides[$key] !== '') {
            return $this->overrides[$key];
        }
        $set = $this->mode->isLive() ? $this->live : $this->sandbox;

        return $set[$key] ?? throw new \InvalidArgumentException("Unknown endpoint [{$key}].");
    }
}
