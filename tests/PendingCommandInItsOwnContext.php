<?php

namespace Tests;

use App\Support\TenantContext;
use Illuminate\Testing\PendingCommand;

/**
 * A command of a test that starts with no association, as a process does
 * in production (TestCase::artisan()).
 *
 * @see docs/review/03-roadmap.md step 10.2
 */
final class PendingCommandInItsOwnContext extends PendingCommand
{
    public function run()
    {
        return $this->test->inItsOwnContext(new TenantContext, fn () => parent::run());
    }
}
