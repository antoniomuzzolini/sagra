<?php

namespace Tests\Feature\Concurrency;

use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\ConcurrencyTestCase;
use Tests\Feature\Tenancy\TwoTenants;

/**
 * A queue worker that is a real process (ADR-003, ADR-012): it shares
 * nothing with the test but the committed rows, so the association each job
 * runs in comes from its payload alone. Its mail goes to the log, the log to
 * its stderr.
 *
 * @see docs/review/03-roadmap.md step 10.1
 */
#[Group('pgsql')]
class QueueWorkerProcessTest extends ConcurrencyTestCase
{
    use TwoTenants;

    /**
     * @return array<string, array{list<string>}>
     */
    public static function workers(): array
    {
        return [
            // One process per job: each starts with nothing.
            'once' => [['--once', '--stop-when-empty']],
            // The daemon of docker-compose.yml: one process, job after job.
            'daemon' => [['--stop-when-empty', '--tries=3']],
        ];
    }

    /**
     * @param  list<string>  $options
     */
    #[DataProvider('workers')]
    public function test_a_worker_process_delivers_each_job_in_the_association_it_was_queued_in(array $options)
    {
        config(['queue.default' => 'database']);
        foreach ([$this->a, $this->b] as $tenant) {
            $this->actingAs($tenant['manager'])
                ->put("/me/signups/{$tenant['pending']->id}", ['status' => 'assigned'])
                ->assertSessionHasNoErrors();
        }
        $this->assertSame(
            [$this->a['tenant']->id, $this->b['tenant']->id],
            DB::table('jobs')->orderBy('id')->pluck('payload')->map(fn (string $payload) => json_decode($payload, true)[TenantContext::PAYLOAD_KEY]['id'])->all(),
        );

        $log = '';
        for ($run = 0; DB::table('jobs')->exists(); $run++) {
            $this->assertLessThan(2, $run, 'every job ran');
            $log .= $this->work($options);
        }

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $messages = $this->messages($log);
        foreach ([[$this->a, $this->b], [$this->b, $this->a]] as [$own, $other]) {
            $this->assertArrayHasKey($own['candidate']->email, $messages);
            $this->assertStringContainsString("Candidato {$own['marker']}", $messages[$own['candidate']->email]);
            $this->assertStringContainsString("Cucina {$own['marker']}", $messages[$own['candidate']->email]);
            $this->assertStringNotContainsString($other['marker'], $messages[$own['candidate']->email]);
        }
        $this->assertCount(2, $messages);
    }

    /**
     * Runs queue:work in a process of its own, on this test's database, and
     * returns its stderr.
     *
     * @param  list<string>  $options
     */
    private function work(array $options): string
    {
        $connection = config('database.connections.pgsql');
        $this->assertNotSame('sagra', $connection['database'], 'never on the sagra database');

        $result = Process::path(base_path())
            ->env([
                'DB_CONNECTION' => 'pgsql',
                'DB_HOST' => $connection['host'],
                'DB_PORT' => (string) $connection['port'],
                'DB_DATABASE' => $connection['database'],
                'DB_USERNAME' => $connection['username'],
                'DB_PASSWORD' => (string) $connection['password'],
                'QUEUE_CONNECTION' => 'database',
                'MAIL_MAILER' => 'log',
                'LOG_CHANNEL' => 'stderr',
                'LOG_LEVEL' => 'debug',
            ])
            ->timeout(60)
            ->run([PHP_BINARY, 'artisan', 'queue:work', ...$options]);

        $this->assertTrue($result->successful(), $result->output().$result->errorOutput());

        return quoted_printable_decode($result->errorOutput());
    }

    /**
     * Each mail in the worker's log, by recipient.
     *
     * @return array<string, string>
     */
    private function messages(string $log): array
    {
        $messages = [];
        foreach (preg_split('/^\[\d{4}-\d{2}-\d{2}[^\]]*\] \w+\.DEBUG: /m', $log, flags: PREG_SPLIT_NO_EMPTY) as $entry) {
            if (preg_match('/^To: .*?<?([^\s<>]+@[^\s<>]+)>?\s*$/m', $entry, $to)) {
                $this->assertArrayNotHasKey($to[1], $messages, "one mail to {$to[1]}");
                $messages[$to[1]] = $entry;
            }
        }

        return $messages;
    }
}
