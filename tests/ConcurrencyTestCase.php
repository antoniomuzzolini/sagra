<?php

namespace Tests;

use Closure;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use Throwable;

/**
 * Tests that race real processes against PostgreSQL (ADR-012). They run in
 * their own invocation, on their own database, never in the main suite:
 *
 *     DB_CONNECTION=pgsql DB_DATABASE=sagra_race vendor/bin/phpunit --group pgsql
 *
 * phpunit.xml excludes the group from the main run. There RefreshDatabase
 * has already marked the schema as migrated, so DatabaseTruncation wouldn't
 * migrate, and RefreshDatabase's transaction would hide the parent's rows
 * from the children. Here every row is committed, and the tables are
 * truncated before each test.
 *
 * Every subclass carries #[Group('pgsql')] itself: PHPUnit doesn't inherit
 * the attribute. Its tests fail without it, so a forgotten one breaks the
 * main run instead of going unnoticed.
 *
 * @see docs/review/03-roadmap.md step 0.11
 */
abstract class ConcurrencyTestCase extends TestCase
{
    use DatabaseTruncation;

    /** How long the children wait, after the last fork, to start together. */
    private const START_DELAY = 0.5;

    /**
     * Checked once the application exists and before the traits run, so
     * DatabaseTruncation never touches a database it shouldn't.
     */
    protected function setUpTraits()
    {
        $groups = array_map(
            fn ($attribute) => $attribute->newInstance()->name(),
            (new ReflectionClass(static::class))->getAttributes(Group::class),
        );
        if (! in_array('pgsql', $groups, true)) {
            $this->fail(static::class." needs #[Group('pgsql')], or it runs in the main suite.");
        }

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->fail('The pgsql group runs on PostgreSQL only: DB_CONNECTION=pgsql DB_DATABASE=sagra_race vendor/bin/phpunit --group pgsql');
        }

        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->fail('The pgsql group needs the pcntl and posix extensions.');
        }

        return parent::setUpTraits();
    }

    /**
     * Runs $child in $processes forked processes at once, and returns what
     * each one returned, by index. The children connect, then start
     * together. A child that throws, dies or is still running after
     * $timeout seconds fails the test.
     *
     * The children share nothing with the parent but committed rows. They
     * make HTTP requests on data the parent created, or insert explicit
     * values; a child that uses factories gets a seed of its own. They return
     * plain data, and the parent asserts: an assertion made in a child counts
     * only if it fails.
     *
     * @template T
     *
     * @param  Closure(int): T  $child
     * @return array<int, T>
     */
    protected function inParallel(int $processes, Closure $child, int $timeout = 60): array
    {
        $files = [];
        for ($i = 0; $i < $processes; $i++) {
            $files[$i] = tempnam(sys_get_temp_dir(), 'race');
        }

        // The children would share the parent's open socket.
        DB::disconnect();

        $startAt = microtime(true) + self::START_DELAY;
        $pids = [];
        for ($i = 0; $i < $processes; $i++) {
            $pid = pcntl_fork();

            if ($pid === -1) {
                $this->stop($pids, $files);
                $this->fail("Could not fork child {$i}.");
            }

            if ($pid === 0) {
                $this->runChild($i, $child, $files[$i], $startAt);
            }

            $pids[$i] = $pid;
        }

        $deadline = microtime(true) + $timeout;
        $running = $pids;
        while ($running !== []) {
            foreach ($running as $i => $pid) {
                if (pcntl_waitpid($pid, $status, WNOHANG) !== 0) {
                    unset($running[$i]);
                }
            }

            if ($running !== [] && microtime(true) > $deadline) {
                $this->stop($running, $files);
                $this->fail('Still running after '.$timeout.' s: child '.implode(', child ', array_keys($running)).'.');
            }

            usleep(10_000);
        }

        $values = [];
        $errors = [];
        foreach ($files as $i => $file) {
            $result = unserialize((string) file_get_contents($file));
            unlink($file);

            match (true) {
                ! is_array($result) => $errors[] = "child {$i} died without a result",
                $result['ok'] => $values[$i] = $result['value'],
                default => $errors[] = "child {$i}: {$result['error']}",
            };
        }

        if ($errors !== []) {
            $this->fail(implode("\n\n", $errors));
        }

        return $values;
    }

    /**
     * Runs in the child and never returns.
     */
    private function runChild(int $index, Closure $child, string $file, float $startAt): never
    {
        try {
            DB::purge();
            mt_srand(getmypid());
            fake()->seed(getmypid());
            DB::connection()->getPdo();

            $wait = $startAt - microtime(true);
            if ($wait > 0) {
                usleep((int) ($wait * 1_000_000));
            }

            $result = ['ok' => true, 'value' => $child($index)];
        } catch (Throwable $e) {
            $result = ['ok' => false, 'error' => $e::class.': '.$e->getMessage()."\n".$e->getTraceAsString()];
        }

        file_put_contents($file, serialize($result));

        // Leave without running anything of the parent's: no output
        // buffers, shutdown functions or destructors.
        posix_kill(getmypid(), SIGKILL);

        exit(1);
    }

    /**
     * @param  array<int, int>  $pids
     * @param  array<int, string>  $files
     */
    private function stop(array $pids, array $files): void
    {
        foreach ($pids as $pid) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }

        foreach ($files as $file) {
            @unlink($file);
        }
    }
}
