<?php

namespace Anil\EPay\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** Counts outages per provider account, so available() can leave out one that keeps failing. Off unless epay.health.hide_after is set. */
class ProviderHealth
{
    public function failed(string $driver, ?string $merchant = null): void
    {
        $limit = $this->limit();
        if ($limit < 1) {
            return;
        }
        // Monitoring must never be the reason a payment fails, so a broken cache is only reported.
        rescue(function () use ($driver, $merchant, $limit) {
            $key = $this->key($driver, $merchant);
            Cache::add($key, 0, now()->addMinutes((int) config('epay.health.window_minutes', 5)));
            if ((int) Cache::increment($key) >= $limit) {
                $minutes = (int) config('epay.health.hide_minutes', 10);
                Cache::put($key.':hidden', true, now()->addMinutes($minutes));
                Cache::forget($key);
                Log::warning("[epay] {$driver} is hidden for {$minutes} minutes after {$limit} failures", ['merchant' => $merchant]);
            }
        });
    }

    public function succeeded(string $driver, ?string $merchant = null): void
    {
        if ($this->limit() >= 1) {
            rescue(function () use ($driver, $merchant) {
                Cache::forget($this->key($driver, $merchant));
                Cache::forget($this->key($driver, $merchant).':hidden');
            });
        }
    }

    public function isHidden(string $driver, ?string $merchant = null): bool
    {
        return $this->limit() >= 1 && rescue(fn () => Cache::has($this->key($driver, $merchant).':hidden'), false);
    }

    private function limit(): int
    {
        return (int) config('epay.health.hide_after', 0);
    }

    private function key(string $driver, ?string $merchant): string
    {
        return "epay:health:{$driver}:{$merchant}";
    }
}
