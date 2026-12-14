<?php

namespace App\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Validation rules on the tables of an association's records, the core's
 * and the modules'. A rule asks the database directly, past the models and
 * their TenantScope, so it says the association itself (ADR-003 B). The
 * people are not scoped: their rules name the association they check.
 *
 * @see docs/review/03-roadmap.md steps 10.2 and 10.3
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
