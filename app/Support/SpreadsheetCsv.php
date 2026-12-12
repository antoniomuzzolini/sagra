<?php

namespace App\Support;

/**
 * A CSV a spreadsheet set to Italian opens as it is: semicolons, CRLF, and
 * a byte order mark so Excel reads the accents as UTF-8. Numbers and dates
 * come already formatted; text goes through text(). Used by the statement
 * (step 4.6) and by the connection export of the till (step 3.2).
 */
final class SpreadsheetCsv
{
    private const BOM = "\u{FEFF}";

    /**
     * @param  iterable<list<string|int>>  $rows
     */
    public static function render(iterable $rows): string
    {
        $out = fopen('php://temp', 'r+');
        foreach ($rows as $cells) {
            fputcsv($out, $cells, ';', '"', '', "\r\n");
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return self::BOM.$csv;
    }

    /**
     * Text as a cell. What the association typed (an event's name, a
     * supply, a till) could start like a formula, and a spreadsheet would
     * run it: a leading apostrophe keeps it text.
     */
    public static function text(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
