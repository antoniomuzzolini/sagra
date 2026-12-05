<?php

namespace Tests\Feature\Concurrency;

use App\Models\Person;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\ConcurrencyTestCase;
use WeakMap;

/**
 * The forking harness itself (ADR-012): children write on PostgreSQL and the
 * parent sees it, and a child that goes wrong fails the test.
 *
 * @see docs/review/03-roadmap.md step 0.11
 */
#[Group('pgsql')]
class ForkSanityTest extends ConcurrencyTestCase
{
    public function test_two_children_insert_and_the_parent_sees_both_rows()
    {
        // The parent's connection, as a child would inherit it. The map is
        // weak: once the harness drops the connection, the entry goes.
        $parent = new WeakMap;
        $parent[DB::connection()->getPdo()] = true;

        $children = $this->inParallel(2, function (int $i) use ($parent) {
            $pdo = DB::connection()->getPdo();

            DB::table('tenants')->insert([
                'name' => "Figlio {$i}",
                'slug' => "figlio-{$i}",
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [
                'pid' => getmypid(),
                'connected' => $pdo !== null,
                'inherited' => $pdo !== null && isset($parent[$pdo]),
                'session' => $this->backendPid(),
            ];
        });

        // The parent let go of its connection before forking: a child
        // closing its copy would otherwise end the parent's session.
        $this->assertNull(DB::connection()->getPdo());

        $this->assertSame(['figlio-0', 'figlio-1'], DB::table('tenants')->orderBy('slug')->pluck('slug')->all());

        // Each child is its own process, connected before the start, on a
        // connection of its own: none writes on the parent's socket.
        $this->assertSame([true, true], array_column($children, 'connected'));
        $this->assertSame([false, false], array_column($children, 'inherited'));
        $pids = array_column($children, 'pid');
        $this->assertCount(2, array_unique($pids));
        $this->assertNotContains(getmypid(), $pids);
        $sessions = array_column($children, 'session');
        $this->assertCount(2, array_unique($sessions));
        $this->assertNotContains($this->backendPid(), $sessions);
    }

    /**
     * The pattern of the race tests: the parent commits the data, the
     * children make requests on it.
     */
    public function test_children_make_requests_on_what_the_parent_created()
    {
        $tenant = Tenant::factory()->create();
        $organizer = Person::factory()->organizer()->for($tenant)->create();

        $statuses = $this->inParallel(2, fn (int $i) => $this->actingAs($organizer)
            ->post('/people', ['name' => "Volontario {$i}", 'phone' => '', 'email' => "volontario{$i}@example.com"])
            ->assertSessionHasNoErrors()
            ->getStatusCode());

        $this->assertSame([302, 302], $statuses);
        $this->assertEqualsCanonicalizing(
            ['volontario0@example.com', 'volontario1@example.com'],
            Person::query()->where('tenant_id', $tenant->id)->whereKeyNot($organizer->id)->pluck('email')->all(),
        );
    }

    public function test_a_child_that_throws_fails_the_test()
    {
        $message = $this->failureOf(fn () => $this->inParallel(2, fn (int $i) => $i === 1 ? throw new RuntimeException('boom') : $i));

        $this->assertStringContainsString('child 1: RuntimeException: boom', $message);
        $this->assertStringNotContainsString('child 0', $message);
    }

    public function test_a_child_that_dies_fails_the_test()
    {
        $message = $this->failureOf(fn () => $this->inParallel(1, fn () => posix_kill(getmypid(), SIGKILL)));

        $this->assertStringContainsString('child 0 died without a result', $message);
    }

    public function test_a_child_that_hangs_fails_the_test()
    {
        $message = $this->failureOf(fn () => $this->inParallel(1, fn () => sleep(30), timeout: 1));

        $this->assertStringContainsString('Still running after 1 s: child 0.', $message);
    }

    private function backendPid(): int
    {
        return DB::selectOne('select pg_backend_pid() as pid')->pid;
    }

    private function failureOf(\Closure $run): string
    {
        try {
            $run();
        } catch (AssertionFailedError $e) {
            return $e->getMessage();
        }

        $this->fail('The harness let it through.');
    }
}
