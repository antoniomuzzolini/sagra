<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Support\CurrentEvent;
use App\Support\Statement\Amount;
use App\Support\Statement\EventStatement;
use App\Support\Statement\StatementCsv;
use App\Support\Statement\StatementLine;
use App\Support\Statement\StatementPdf;
use App\Support\Statement\StatementSection;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * The statement of the current event (step 4.6, D32): the page, and the
 * same as CSV and PDF. The organizer's. What is in it comes from the
 * modules enabled on the event (StatementRequested), so this reads no
 * module's data itself (D3).
 */
class StatementController extends Controller
{
    public function show(Request $request): InertiaResponse
    {
        $event = $this->event($request);
        $statement = $event ? EventStatement::for($event) : null;

        return Inertia::render('Manage/Statement', [
            'event' => $event ? ['id' => $event->id, 'name' => $event->name] : null,
            'statement' => $statement ? [
                'sections' => array_map(fn (StatementSection $section) => [
                    'kind' => $section->kind->value,
                    'title' => $section->title,
                    'lines' => array_map(fn (StatementLine $line) => [
                        'date' => $line->date,
                        'item' => $line->item,
                        'detail' => $line->detail,
                        'amount' => Amount::plain($line->cents),
                    ], $section->lines),
                    'total' => Amount::plain($section->cents()),
                    'notes' => $section->notes,
                ], $statement->sections),
                'income' => Amount::plain($statement->incomeCents()),
                'expenses' => Amount::plain($statement->expenseCents()),
                'balance' => Amount::plain($statement->balanceCents()),
            ] : null,
        ]);
    }

    public function csv(Request $request): Response
    {
        $statement = EventStatement::for($this->eventOrFail($request));

        return $this->download(StatementCsv::render($statement), 'text/csv; charset=UTF-8', $statement->event, 'csv');
    }

    public function pdf(Request $request): Response
    {
        $statement = EventStatement::for($this->eventOrFail($request));

        return $this->download(StatementPdf::render($statement), 'application/pdf', $statement->event, 'pdf');
    }

    private function event(Request $request): ?Event
    {
        return CurrentEvent::resolve($request->user(), $request->session()->get('current_event_id'));
    }

    private function eventOrFail(Request $request): Event
    {
        return $this->event($request) ?? abort(404);
    }

    private function download(string $body, string $type, Event $event, string $extension): Response
    {
        $slug = Str::slug($event->name);
        $name = 'rendiconto'.($slug === '' ? '' : '-'.$slug).'.'.$extension;

        return response($body, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name),
        ]);
    }
}
