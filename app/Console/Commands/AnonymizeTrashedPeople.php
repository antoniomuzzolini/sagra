<?php

namespace App\Console\Commands;

use App\Models\Person;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Deleted people who still hold personal data: before step 1.4, deleting
 * from /people was a bare soft delete that kept name, contacts, password
 * and commitments (ADR-010). This anonymizes them, keeping the deletion
 * date. It scans every tenant on purpose, sends no notification, and is
 * safe to run again. Run it with --dry-run in production first (D41).
 */
class AnonymizeTrashedPeople extends Command
{
    protected $signature = 'people:anonymize-trashed {--dry-run : Only count, change nothing}';

    protected $description = 'Anonymize deleted people who still hold personal data';

    public function handle(): int
    {
        $query = Person::onlyTrashed()->withPersonalData();
        $count = (clone $query)->count();

        if ($this->option('dry-run')) {
            $this->info("{$count} deleted people still hold personal data. Dry run: nothing changed.");

            return self::SUCCESS;
        }

        $query->lazyById()->each(fn (Person $person) => DB::transaction(fn () => $person->anonymize()));

        $this->info("{$count} deleted people anonymized.");

        return self::SUCCESS;
    }
}
