<?php

namespace App\Support\Statement;

/**
 * Cents written out: plain for the pages, Italian for the files.
 */
final class Amount
{
    /** 1234.5 → "1234.50", like an order's total. */
    public static function plain(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    /** 1234.5 → "1234,50": a number for a spreadsheet set to Italian. */
    public static function spreadsheet(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '');
    }

    /** 1234.5 → "1.234,50", for print. */
    public static function italian(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.');
    }
}
