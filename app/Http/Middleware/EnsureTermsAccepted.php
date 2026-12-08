<?php

namespace App\Http\Middleware;

use App\Support\Legal;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On Fieste SaaS, an organizer whose association has not accepted the
 * current terms and DPA accepts them before anything else (ADR-010, step
 * 8). Managers and volunteers carry on: they cannot accept for the
 * association. The legal pages and logging out stay open.
 */
class EnsureTermsAccepted
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Legal::mustAccept($request->user()) && ! $request->routeIs('legal.*', 'privacy.*', 'logout')) {
            return redirect()->route('legal.accept');
        }

        return $next($request);
    }
}
