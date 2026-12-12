<?php

namespace App\Support\Statement;

use App\Support\SpreadsheetCsv;
use Illuminate\Support\Carbon;

/**
 * The statement as a CSV a spreadsheet set to Italian opens as it is
 * (SpreadsheetCsv): decimal commas and dates as dd/mm/yyyy.
 */
final class StatementCsv
{
    public static function render(EventStatement $statement): string
    {
        $text = SpreadsheetCsv::text(...);
        $rows = [];

        $rows[] = [$text('Rendiconto'), $text($statement->event->name)];
        $rows[] = [$text('Documento non fiscale')];
        $rows[] = [''];
        $rows[] = ['Sezione', 'Data', 'Voce', 'Dettaglio', 'Importo (€)'];

        foreach ($statement->sections as $section) {
            foreach ($section->lines as $line) {
                $rows[] = [
                    $text($section->title),
                    $line->date === null ? '' : Carbon::parse($line->date)->format('d/m/Y'),
                    $text($line->item),
                    $text($line->detail ?? ''),
                    Amount::spreadsheet($line->cents),
                ];
            }
            $rows[] = [$text($section->title), '', 'Totale', '', Amount::spreadsheet($section->cents())];
            foreach ($section->notes as $note) {
                $rows[] = [$text($section->title), '', 'Nota', $text($note), ''];
            }
        }

        $rows[] = [''];
        $rows[] = ['Totale entrate', '', '', '', Amount::spreadsheet($statement->incomeCents())];
        $rows[] = ['Totale uscite', '', '', '', Amount::spreadsheet($statement->expenseCents())];
        $rows[] = ['Saldo', '', '', '', Amount::spreadsheet($statement->balanceCents())];

        return SpreadsheetCsv::render($rows);
    }
}
