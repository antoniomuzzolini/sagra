@php
    use App\Support\Statement\Amount;
    use Illuminate\Support\Carbon;
    $day = fn (?string $date) => $date === null ? 'senza data' : Carbon::parse($date)->format('d/m/Y');
@endphp
<!doctype html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <title>Rendiconto · {{ $statement->event->name }}</title>
    <style>
        @page { margin: 18mm 16mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5pt; color: #111; }
        h1 { font-size: 16pt; margin: 0 0 2mm; }
        h2 { font-size: 11.5pt; margin: 7mm 0 2mm; }
        .muted { color: #555; }
        .fiscal { font-size: 8.5pt; color: #555; margin: 0 0 4mm; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 1.6mm 2mm; border-bottom: 0.2mm solid #ccc; text-align: left; vertical-align: top; }
        th { font-size: 8.5pt; color: #555; font-weight: normal; border-bottom: 0.3mm solid #888; }
        .amount { text-align: right; white-space: nowrap; }
        .date { white-space: nowrap; width: 22mm; }
        tfoot td { font-weight: bold; border-bottom: none; }
        .notes { font-size: 8.5pt; color: #555; margin: 1.5mm 0 0; }
        .totals { margin-top: 8mm; width: 60%; margin-left: 40%; }
        .totals td { font-size: 10.5pt; }
        .balance td { font-weight: bold; border-top: 0.4mm solid #111; border-bottom: none; }
    </style>
</head>
<body>
    <h1>Rendiconto</h1>
    <p class="muted" style="margin: 0 0 1mm;">{{ $statement->event->name }}</p>
    <p class="fiscal">Documento non fiscale · generato il {{ now()->format('d/m/Y') }} alle {{ now()->format('H:i') }}</p>

    @forelse ($statement->sections as $section)
        <h2>{{ $section->title }}</h2>
        @if (count($section->lines) === 0)
            <p class="muted">Nessuna voce.</p>
        @else
            <table>
                <thead>
                    <tr><th class="date">Data</th><th>Voce</th><th>Dettaglio</th><th class="amount">Importo</th></tr>
                </thead>
                <tbody>
                    @foreach ($section->lines as $line)
                        <tr>
                            <td class="date">{{ $day($line->date) }}</td>
                            <td>{{ $line->item }}</td>
                            <td>{{ $line->detail }}</td>
                            <td class="amount">€ {{ Amount::italian($line->cents) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr><td colspan="3">Totale</td><td class="amount">€ {{ Amount::italian($section->cents()) }}</td></tr>
                </tfoot>
            </table>
        @endif
        @foreach ($section->notes as $note)
            <p class="notes">{{ $note }}</p>
        @endforeach
    @empty
        <p class="muted">Nessun modulo con entrate o uscite è attivo per questo evento.</p>
    @endforelse

    <table class="totals">
        <tr><td>Totale entrate</td><td class="amount">€ {{ Amount::italian($statement->incomeCents()) }}</td></tr>
        <tr><td>Totale uscite</td><td class="amount">€ {{ Amount::italian($statement->expenseCents()) }}</td></tr>
        <tr class="balance"><td>Saldo</td><td class="amount">€ {{ Amount::italian($statement->balanceCents()) }}</td></tr>
    </table>
</body>
</html>
