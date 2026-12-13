<?php

namespace App\Http\Middleware;

use App\Support\Access;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards Gestione turni (D20) and the modules' pages: the organizer (who
 * runs everything) or anyone holding an area-manager role. Plain volunteers
 * get the participative page instead. A role of an edition that closed
 * still gets in, to read (D27): what it may change, the Policies decide.
 */
class EnsureStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Access::of($request)->isStaff(), 403);

        return $next($request);
    }
}
