<?php

namespace App\Support\Statement;

use Illuminate\Support\Carbon;

/**
 * The statement as a CSV a spreadsheet set to Italian opens as it is:
 * semicolons, decimal commas, dates as dd/mm/yyyy, and a byte order mark so
 * Excel reads the accents as UTF-8.
 */
final class StatementCsv
{
    private const BOM = "\u{FEFF}";

    public static function render(EventStatement $statement): string
    {
        $out = fopen('php://temp', 'r+');
        $row = fn (array $cells) => fputcsv($out, $cells, ';', '"', '', "\r\n");

        $row([self::text('Rendiconto'), self::text($statement->event->name)]);
        $row([self::text('Documento non fiscale')]);
        $row(['']);
        $row(['Sezione', 'Data', 'Voce', 'Dettaglio', 'Importo (€)']);

        foreach ($statement->sections as $section) {
            foreach ($section->lines as $line) {
                $row([
                    self::text($section->title),
                    $line->date === null ? '' : Carbon::parse($line->date)->format('d/m/Y'),
                    self::text($line->item),
                    self::text($line->detail ?? ''),
                    Amount::spreadsheet($line->cents),
                ]);
            }
            $row([self::text($section->title), '', 'Totale', '', Amount::spreadsheet($section->cents())]);
            foreach ($section->notes as $note) {
                $row([self::text($section->title), '', 'Nota', self::text($note), '']);
            }
        }

        $row(['']);
        $row(['Totale entrate', '', '', '', Amount::spreadsheet($statement->incomeCents())]);
        $row(['Totale uscite', '', '', '', Amount::spreadsheet($statement->expenseCents())]);
        $row(['Saldo', '', '', '', Amount::spreadsheet($statement->balanceCents())]);

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return self::BOM.$csv;
    }

    /**
     * Text as a cell. What the association typed (an event's name, a
     * supply, a supplier) could start like a formula, and a spreadsheet
     * would run it: a leading apostrophe keeps it text.
     */
    private static function text(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
