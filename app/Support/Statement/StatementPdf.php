<?php

namespace App\Support\Statement;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;

/**
 * The statement as a PDF, from a Blade view, with dompdf. Nothing remote and
 * no PHP in the page; the fonts are the DejaVu that ship with dompdf, which
 * have the euro sign and the accents.
 */
final class StatementPdf
{
    public static function html(EventStatement $statement): string
    {
        return view('statement.pdf', ['statement' => $statement])->render();
    }

    public static function render(EventStatement $statement): string
    {
        $dompdf = new Dompdf(self::options());
        $dompdf->loadHtml(self::html($statement), 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * Nothing fetched from elsewhere, no PHP run from the page: what the
     * association typed is only ever text.
     */
    public static function options(): Options
    {
        // dompdf caches font metrics; vendor/ may not be writable.
        $fontCache = storage_path('framework/cache/dompdf');
        File::ensureDirectoryExists($fontCache);

        return (new Options)
            ->setDefaultFont('DejaVu Sans')
            ->setIsRemoteEnabled(false)
            ->setIsPhpEnabled(false)
            ->setIsJavascriptEnabled(false)
            ->setFontCache($fontCache);
    }
}
