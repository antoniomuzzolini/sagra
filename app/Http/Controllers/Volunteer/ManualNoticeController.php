<?php

namespace App\Http\Controllers\Volunteer;

use App\Http\Controllers\Controller;
use App\Models\ManualNotice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * "Fatto" on the list "da avvisare" of Gestione turni (ADR-009 B): the
 * person was told by hand.
 *
 * @see docs/review/03-roadmap.md step 12
 */
class ManualNoticeController extends Controller
{
    public function done(ManualNotice $notice): RedirectResponse
    {
        Gate::authorize('update', $notice);

        $notice->update(['done_at' => now()]);

        return back();
    }
}
