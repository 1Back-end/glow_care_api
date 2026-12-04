<?php

namespace App\Enums;

enum ExpenseEnum: string
{
    case SALAIRES = 'salaires';
    case LOYER = 'loyer';
    case FOURNITURES = 'fournitures';
    case PRODUITS_SOINS = 'produits_soins';
    case ELECTRICITE_EAU = 'electricite_eau';
    case INTERNET_TELEPHONE = 'internet_telephone';
    case MAINTENANCE = 'maintenance';
    case MARKETING = 'marketing';
    case TRANSPORT = 'transport';
    case AUTRE = 'autre';

    public function label(): string
    {
        return match ($this) {
            self::SALAIRES => 'Salaires et primes',
            self::LOYER => 'Loyer et charges locatives',
            self::FOURNITURES => 'Fournitures et consommables',
            self::PRODUITS_SOINS => 'Produits de soins et beauté',
            self::ELECTRICITE_EAU => 'Électricité et eau (ENEO / CAMWATER)',
            self::INTERNET_TELEPHONE => 'Internet et téléphonie',
            self::MAINTENANCE => 'Entretien et maintenance',
            self::MARKETING => 'Marketing et communication',
            self::TRANSPORT => 'Transport et déplacements',
            self::AUTRE => 'Autres dépenses',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function safeLabel(?string $value): string
    {
        if ($value === null) {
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
