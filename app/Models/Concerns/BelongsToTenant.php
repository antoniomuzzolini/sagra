<?php

namespace App\Models\Concerns;

use App\Exceptions\TenantContextException;
use App\Support\TenantContext;
use App\Support\TenantScope;
use Illuminate\Database\Eloquent\Model;

/**
 * A record of one association (ADR-003 B):
 *
 * - its queries see only the association of the TenantContext (TenantScope);
 * - a new one gets the context's association as its tenant_id. One that
 *   says another association fails, as does one with no context: both are
 *   a bug.
 *
 * Inside TenantContext::bypass() neither applies: a new record keeps the
 * tenant_id it was given.
 *
 * @see docs/review/03-roadmap.md step 10.2
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $record) {
            $tenantId = app(TenantContext::class)->filterId();

            if ($tenantId === null) {
                return;
            }

            if ($record->getAttribute('tenant_id') === null) {
                $record->setAttribute('tenant_id', $tenantId);
            } elseif ((int) $record->getAttribute('tenant_id') !== $tenantId) {
                throw TenantContextException::otherAssociation($record, $tenantId);
            }
        });
    }
}
