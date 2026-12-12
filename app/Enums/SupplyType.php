<?php

namespace App\Enums;

/**
 * How a supply was obtained (Forniture module): bought, rented or borrowed.
 */
enum SupplyType: string
{
    case Purchase = 'purchase';
    case Rental = 'rental';
    case Loan = 'loan';

    public function label(): string
    {
        return match ($this) {
            self::Purchase => 'Acquisto',
            self::Rental => 'Noleggio',
            self::Loan => 'Prestito',
        };
    }
}
