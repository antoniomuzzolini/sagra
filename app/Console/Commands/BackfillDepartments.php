<?php

namespace App\Console\Commands;

use App\Actions\AssignDepartment;
use App\Models\Area;
use App\Models\Department;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Gives every area without a department its department (ADR-007, D28), by
 * the rule new areas follow (AssignDepartment), oldest area first. It scans
 * every association on purpose, inside TenantContext::bypass(). The report
 * names departments, not ids: a dry run's new departments have none that
 * lasts.
 *
 * --dry-run (D41) does all of it in a transaction and rolls it back: the
 * report is what the real run would do, by the very same code, and nothing
 * stays written. Run it in production first, and settle the ambiguous
 * groups it lists: same-named areas of one edition, which the rule splits
 * into departments it cannot tell apart across the editions.
 *
 * @see docs/review/03-roadmap.md steps 5.2 and 10.3
 */
class BackfillDepartments extends Command
{
    protected $signature = 'departments:backfill {--dry-run : Report what would change and write nothing}';

    protected $description = 'Give every area without a department its department, by the rule new areas follow';

    public function handle(AssignDepartment $assignDepartment, TenantContext $context): int
    {
        return $context->bypass(fn () => $this->backfill($assignDepartment));
    }

    private function backfill(AssignDepartment $assignDepartment): int
    {
        $dryRun = (bool) $this->option('dry-run');

        DB::beginTransaction();

        $areas = Area::query()->whereNull('department_id')->orderBy('id')->get();
        $created = collect();

        foreach ($areas as $area) {
            $department = $assignDepartment($area);

            if ($department->wasRecentlyCreated) {
                $created->push($department->id);
            }
        }

        $this->report($areas, $created->unique());
        $ambiguous = $this->ambiguous();
        $left = Area::query()->whereNull('department_id')->count();

        if ($dryRun) {
            DB::rollBack();
        } else {
            DB::commit();
        }

        $this->line("{$areas->count()} areas without a department, {$created->unique()->count()} new departments; {$left} areas left without one.");

        if ($ambiguous > 0) {
            $this->warn($dryRun
                ? "{$ambiguous} ambiguous groups: before the real run, rename the same-named areas of each edition listed so that each name says which department it is, then run the dry run again."
                : "{$ambiguous} ambiguous groups: one name in more departments, listed above.");
        }

        $this->line($dryRun ? 'Dry run: nothing was written.' : 'Done.');

        return self::SUCCESS;
    }

    /**
     * Where each area went, one row per department.
     *
     * @param  Collection<int, Area>  $areas
     * @param  Collection<int, int>  $created
     */
    private function report(Collection $areas, Collection $created): void
    {
        if ($areas->isEmpty()) {
            return;
        }

        $departments = Department::query()
            ->whereIn('id', $areas->pluck('department_id'))
            ->with(['tenant', 'areas.event'])
            ->orderBy('tenant_id')
            ->orderBy('id')
            ->get();

        $this->table(['Association', 'Department', 'New', 'Areas'], $departments->map(fn (Department $department) => [
            $department->tenant->name,
            $department->name,
            $created->contains($department->id) ? 'yes' : 'no',
            $this->areas($department),
        ]));
    }

    /**
     * Departments sharing a normalized name within an association: the rule
     * made them out of same-named areas of one edition. Listed, and counted.
     */
    private function ambiguous(): int
    {
        $groups = Department::query()
            ->with(['tenant', 'areas.event'])
            ->orderBy('id')
            ->get()
            ->groupBy(fn (Department $department) => $department->tenant_id.'|'.Department::normalize($department->name))
            ->filter(fn (Collection $group) => $group->count() > 1);

        if ($groups->isEmpty()) {
            return 0;
        }

        $this->warn('Ambiguous groups, one name in more departments:');
        $this->table(['Association', 'Department', 'Areas'], $groups->flatten(1)->map(fn (Department $department) => [
            $department->tenant->name,
            $department->name,
            $this->areas($department),
        ]));

        return $groups->count();
    }

    private function areas(Department $department): string
    {
        return $department->areas
            ->sortBy('id')
            ->map(fn (Area $area) => "{$area->event->name}: {$area->name}")
            ->implode('; ');
    }
}
