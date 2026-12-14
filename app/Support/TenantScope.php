<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Every query of an association's records sees only the association of the
 * request or the job (ADR-003 B). It reads the TenantContext, never the
 * authenticated person, so resolving the person never runs it.
 *
 * - With an association it filters by it, with the table's name in front,
 *   so it holds in whereHas() and in joins too.
 * - Inside TenantContext::bypass() it filters nothing.
 * - With neither it fails closed: the query throws, it never returns every
 *   association's rows.
 *
 * It applies when the query runs, on route binding, relations and eager
 * loading too. Saving or deleting a model that was loaded doesn't query
 * again.
 *
 * @see docs/review/03-roadmap.md step 10.2
 */
final class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $tenantId = app(TenantContext::class)->filterId();

        if ($tenantId !== null) {
            $builder->where($model->qualifyColumn('tenant_id'), $tenantId);
        }
    }
}
