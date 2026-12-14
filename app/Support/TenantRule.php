<?php

namespace App\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Validation rules on the tables of an association's records. A rule asks
 * the database directly, past the models and their TenantScope, so it says
 * the association itself (ADR-003 B).
 *
 * @see docs/review/03-roadmap.md step 10.2
 */
final class TenantRule
{
    /**
     * The value is a row of $table of the context's association. Like the
     * scope: every association inside TenantContext::bypass(), and a
     * failure with no context.
     */
    public static function exists(string $table, string $column = 'id'): Exists
    {
        $rule = Rule::exists($table, $column);
        $tenantId = app(TenantContext::class)->filterId();

        return $tenantId === null ? $rule : $rule->where('tenant_id', $tenantId);
    }
}
