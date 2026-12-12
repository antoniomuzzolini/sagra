<?php

namespace App\Support\Statement;

/**
 * Which side of the statement a section is on.
 */
enum Kind: string
{
    case Income = 'income';
    case Expense = 'expense';
}
