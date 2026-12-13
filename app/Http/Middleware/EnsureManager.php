<?php

namespace App\Http\Middleware;

use App\Support\Access;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the area-manager sidebar pages (D19): only someone with at least
 * one area of their own may open them, also of an edition that closed, to
 * read it (D27). Organizers use their own tenant-wide pages.
 */
class EnsureManager
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Access::of($request)->managesAnyArea(), 403);

        return $next($request);
    }
}
