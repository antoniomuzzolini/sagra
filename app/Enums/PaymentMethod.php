<?php

namespace App\Enums;

/**
 * How an order was paid (D29, step 4.4). For an association that certifies
 * its takings it's a fiscal fact, which the Agenzia matches against the
 * card terminal; for everyone it's what makes the till add up.
 */
enum PaymentMethod: string
{
    case Cash = 'cash';
    case Card = 'card';
    // Part cash, part card: the order's total isn't split.
    case Mixed = 'mixed';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Contanti',
            self::Card => 'Carta',
            self::Mixed => 'Misto',
        };
    }

    /**
     * The methods as the pages list them, in this order.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $m) => ['value' => $m->value, 'label' => $m->label()], self::cases());
    }
}
