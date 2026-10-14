<?php

namespace Anil\EPay\DTO;

use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * Immutable NPR amount stored in paisa (1 NPR = 100 paisa).
 */
final class Money implements JsonSerializable, Stringable
{
    private function __construct(
        public readonly int $paisa,
        public readonly string $currency = 'NPR',
    ) {
        if ($paisa < 0) {
            throw new InvalidArgumentException('Money cannot be negative.');
        }
    }

    public static function paisa(int $paisa, string $currency = 'NPR'): self
    {
        return new self($paisa, $currency);
    }

    public static function rupees(int|float|string $rupees, string $currency = 'NPR'): self
    {
        if (is_string($rupees) && ! is_numeric($rupees)) {
            throw new InvalidArgumentException("Invalid amount: {$rupees}");
        }

        return new self((int) round(((float) $rupees) * 100), $currency);
    }

    public static function zero(string $currency = 'NPR'): self
    {
        return new self(0, $currency);
    }

    public function toRupees(): float
    {
        return $this->paisa / 100;
    }

    /** Rupees formatted with exactly two decimals, e.g. "100.00". */
    public function toDecimalString(): string
    {
        return number_format($this->paisa / 100, 2, '.', '');
    }

    /** Rupees as compact string, e.g. "100" or "100.5". */
    public function toCompactString(): string
    {
        $s = $this->toDecimalString();

        return rtrim(rtrim($s, '0'), '.') ?: '0';
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->paisa + $other->paisa, $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->paisa - $other->paisa, $this->currency);
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->paisa === $other->paisa;
    }

    public function isZero(): bool
    {
        return $this->paisa === 0;
    }

    public function greaterThan(self $other): bool
    {
        $this->assertSameCurrency($other);

        return $this->paisa > $other->paisa;
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException("Currency mismatch: {$this->currency} vs {$other->currency}");
        }
    }

    public function jsonSerialize(): array
    {
        return ['paisa' => $this->paisa, 'currency' => $this->currency];
    }

    public function __toString(): string
    {
        return $this->currency.' '.$this->toDecimalString();
    }
}
