<?php

namespace Anil\EPay\Enums;

enum PaymentStatus: string
{
    case Initiated = 'initiated';
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Refunded = 'refunded';
    case PartiallyRefunded = 'partially_refunded';
    case Ambiguous = 'ambiguous';
    case NotFound = 'not_found';

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::Completed, self::Failed, self::Cancelled, self::Expired,
            self::Refunded, self::PartiallyRefunded, self::NotFound,
        ], true);
    }

    public function isSuccessful(): bool
    {
        return $this === self::Completed;
    }

    /** The status in the application's current language, for showing to customers. */
    public function label(): string
    {
        return (string) __('epay::messages.status.'.$this->value);
    }

    /**
     * Statuses of a payment that was paid, whether or not money was returned later.
     *
     * @return array<int, self>
     */
    public static function paid(): array
    {
        return [self::Completed, self::PartiallyRefunded, self::Refunded];
    }

    public function needsRecheck(): bool
    {
        return in_array($this, [self::Initiated, self::Pending, self::Ambiguous, self::NotFound], true);
    }

    /**
     * Forward-only state machine. A status may only move to a "later" state.
     */
    public function canTransitionTo(self $next): bool
    {
        if ($this === $next) {
            return false;
        }

        return match ($this) {
            self::Initiated => true,
            self::Pending, self::Ambiguous => $next !== self::Initiated,
            self::Completed => in_array($next, [self::Refunded, self::PartiallyRefunded], true),
            self::PartiallyRefunded => $next === self::Refunded,
            self::NotFound => in_array($next, [self::Completed, self::Pending, self::Ambiguous, self::Failed, self::Cancelled, self::Expired], true),
            self::Failed, self::Cancelled, self::Expired => $next === self::Completed,
            default => false,
        };
    }
}
