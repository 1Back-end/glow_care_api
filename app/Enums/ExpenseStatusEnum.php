<?php

namespace App\Enums;

enum ExpenseStatusEnum: string
{
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case CANCELLED = 'cancelled';
    case PAID = 'paid';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'en attente',
            self::APPROVED => 'Validée',
            self::REJECTED => 'Rejetée',
            self::CANCELLED => 'Annulée',
            self::PAID => 'Payée',
        };
    }


    public static function safeLabel(self|string|null $value): string
    {
        if ($value instanceof self) {
            return $value->label();
        }

        if ($value === null || $value === '') {
            return '';
        }

        return self::tryFrom($value)?->label() ?? '';
    }

    public static function toArray(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn($case) => [$case->value => $case->label()])
            ->toArray();
    }
}
