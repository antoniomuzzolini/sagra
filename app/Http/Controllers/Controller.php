<?php

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * Cross-tenant access looks like a missing record, never a 403. Only
     * for a person: the other records are scoped to the association
     * (ADR-003, step 10.3), and another association's is never found.
     */
    protected function authorizeTenant(Request $request, Model $model): void
    {
        abort_unless($model->tenant_id === $request->user()->tenant_id, 404);
    }

    /**
     * Lower-case the submitted email before validation so the unique check
     * compares against the normalised value we actually store (see Person).
     */
    protected function normalizeEmail(Request $request): void
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }
    }
}
