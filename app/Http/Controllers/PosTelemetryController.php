<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Order;
use App\Models\PosTelemetryReport;
use App\Support\CurrentEvent;
use App\Support\SpreadsheetCsv;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * How the till and the kitchen screen reach the server (ADR-008, D31, step
 * 3.2). The browser counts its requests and what went wrong with them, and
 * sends the counts here when the network is back and at the next page
 * load; each report is stored and logged. The organizer downloads them per
 * event: the data on which an offline till is decided.
 */
class PosTelemetryController extends Controller
{
    private const MAX_COUNT = 100_000;

    // Counts older than this are not worth keeping: the device was off for a month.
    private const MAX_AGE_SECONDS = 30 * 24 * 3600;

    public function store(Request $request): Response
    {
        $tenantId = $request->user()->tenant_id;
        $eventId = $request->integer('event_id');
        $count = ['required', 'integer', 'min:0', 'lte:requests'];

        $data = $request->validate([
            'event_id' => ['required', 'integer', Rule::exists('events', 'id')->where('tenant_id', $tenantId)],
            'page' => ['required', Rule::in(PosTelemetryReport::PAGES)],
            'till_id' => ['nullable', 'integer', 'prohibited_unless:page,cassa', Rule::exists('tills', 'id')->where('event_id', $eventId)],
            'area_id' => ['nullable', 'integer', 'prohibited_unless:page,comande', Rule::exists('areas', 'id')->where('event_id', $eventId)],
            'device' => ['required', 'string', 'max:36', 'regex:/^[0-9a-f-]+$/'],
            'requests' => ['required', 'integer', 'min:1', 'max:'.self::MAX_COUNT],
            'network_errors' => $count,
            'slow_requests' => $count,
            'expired_sessions' => $count,
            'server_errors' => $count,
            // How long ago, not when: the device's clock may be wrong.
            'first_seconds_ago' => ['required', 'integer', 'min:0', 'max:'.self::MAX_AGE_SECONDS],
            'last_seconds_ago' => ['required', 'integer', 'min:0', 'lte:first_seconds_ago'],
        ]);

        $now = now();
        $report = PosTelemetryReport::create([
            'tenant_id' => $tenantId,
            ...collect($data)->except(['first_seconds_ago', 'last_seconds_ago'])->all(),
            'started_at' => $now->copy()->subSeconds($data['first_seconds_ago']),
            'ended_at' => $now->copy()->subSeconds($data['last_seconds_ago']),
        ]);

        // The server's side of the measure: one line per report, with no
        // one's name in it.
        Log::info('POS telemetry', [
            'tenant' => $tenantId,
            ...$report->only([
                'event_id', 'page', 'till_id', 'area_id', 'device',
                'requests', 'network_errors', 'slow_requests', 'expired_sessions', 'server_errors',
            ]),
            'started_at' => $report->started_at->toDateTimeString(),
            'ended_at' => $report->ended_at->toDateTimeString(),
        ]);

        return response()->noContent();
    }

    /**
     * The reports of the current event as a CSV, oldest first.
     */
    public function export(Request $request): Response
    {
        $event = CurrentEvent::resolve($request->user(), $request->session()->get('current_event_id')) ?? abort(404);

        $reports = PosTelemetryReport::query()
            ->where('event_id', $event->id)
            ->with(['till:id,name', 'area:id,name'])
            ->orderBy('started_at')->orderBy('id')
            ->get();

        return $this->download($this->csv($event, $reports->all()), $event);
    }

    /**
     * @param  list<PosTelemetryReport>  $reports
     */
    private function csv(Event $event, array $reports): string
    {
        $text = SpreadsheetCsv::text(...);
        $time = fn ($at) => $at->format('d/m/Y H:i:s');

        $rows = [
            [$text('Connessione di cassa e comande'), $text($event->name)],
            [$text('Una riga per ogni invio dei contatori di un dispositivo. Lente: oltre '.PosTelemetryReport::SLOW_AFTER_SECONDS.' secondi.')],
            [''],
            ['Serata', 'Dal', 'Al', 'Pagina', 'Cassa o area', 'Dispositivo', 'Richieste', 'Errori di rete', 'Lente', 'Sessione scaduta', 'Errori del server'],
        ];

        foreach ($reports as $report) {
            $rows[] = [
                Carbon::parse(Order::serataOf($report->started_at))->format('d/m/Y'),
                $time($report->started_at),
                $time($report->ended_at),
                $report->page === 'cassa' ? 'Cassa' : 'Comande',
                $text($report->till?->name ?? $report->area?->name ?? ''),
                $text($report->device),
                $report->requests,
                $report->network_errors,
                $report->slow_requests,
                $report->expired_sessions,
                $report->server_errors,
            ];
        }

        return SpreadsheetCsv::render($rows);
    }

    private function download(string $csv, Event $event): Response
    {
        $slug = Str::slug($event->name);
        $name = 'connessione'.($slug === '' ? '' : '-'.$slug).'.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name),
        ]);
    }
}
