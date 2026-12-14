<?php

namespace App\Console\Commands;

use App\Enums\PhaseType;
use App\Models\Phase;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * The computed deploy freeze (ADR-011, D37): no deploy while an association
 * is serving the public, nor the day before or after. It fails when any
 * association, all of them on purpose (TenantContext::bypass()), has a
 * service phase that touches the span from yesterday to tomorrow, in the
 * app's timezone. scripts/deploy.sh
 * runs it before the migrations; --force there is the hotfix way past it.
 *
 * @see docs/review/03-roadmap.md steps 2.3 and 10.3
 */
class CheckDeployAllowed extends Command
{
    protected $signature = 'deploy:allowed';

    protected $description = 'Fail when an association has a service phase between yesterday and tomorrow';

    public function handle(TenantContext $context): int
    {
        $yesterday = today()->subDay();
        $tomorrow = today()->addDay();
        $from = $yesterday->toDateString();
        $to = $tomorrow->toDateString();

        // A database not migrated yet, the first deploy's, has no phase.
        if (! Schema::hasTable('phases')) {
            $this->info('No schema yet: deploying is allowed.');

            return self::SUCCESS;
        }

        $phases = $context->bypass(fn () => Phase::query()
            ->where('type', PhaseType::Service)
            // Bound as dates, not strings: SQLite keeps a date with its
            // time (2027-06-11 00:00:00), which a bare Y-m-d sorts before.
            ->where('starts_on', '<=', $tomorrow)
            ->where('ends_on', '>=', $yesterday)
            ->with(['tenant', 'event'])
            ->orderBy('starts_on')
            ->get());

        if ($phases->isEmpty()) {
            $this->info("No service phase from {$from} to {$to}: deploying is allowed.");

            return self::SUCCESS;
        }

        $this->error("Deploys are frozen: a service phase touches {$from} to {$to}.");
        $this->table(['Association', 'Event', 'From', 'To'], $phases->map(fn (Phase $phase) => [
            $phase->tenant->name,
            $phase->event->name,
            $phase->starts_on->toDateString(),
            $phase->ends_on->toDateString(),
        ]));

        return self::FAILURE;
    }
}
