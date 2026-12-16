<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * D37: an image ghcr.io/…:<sha> exists only for commits whose lint, tests and
 * image smoke passed, and Compose runs that image instead of building one,
 * without migrating at start: deploy.sh does. These tests hold the shape of
 * .github/workflows/ci.yml and docker-compose.yml that makes it so.
 *
 * @see docs/review/03-roadmap.md steps 2.2a and 2.2b
 */
class ReleaseGateTest extends TestCase
{
    /** docker build or docker buildx build, not docker buildx imagetools. */
    private const BUILD = '/docker (buildx )?build\b/';

    /**
     * Every other job gates publishing: a check added later must join
     * publish's needs, or this test fails.
     */
    public function test_publish_waits_for_every_other_job()
    {
        $jobs = $this->workflow()['jobs'];
        $gates = array_values(array_diff(array_keys($jobs), ['publish']));

        $needs = (array) $jobs['publish']['needs'];
        sort($needs);
        sort($gates);

        $this->assertSame($gates, $needs);
        $this->assertContains('image-smoke', $needs);
    }

    /**
     * Without a status function, if: implies success(): publish is skipped
     * as soon as one of its needs fails or is cancelled. always(), failure()
     * or !cancelled() here would publish a red commit.
     */
    public function test_publish_runs_only_for_a_push_and_only_on_success()
    {
        $this->assertSame("github.event_name == 'push'", $this->workflow()['jobs']['publish']['if']);
    }

    /**
     * A failing step or job with continue-on-error still reads as success to
     * the jobs that need it.
     */
    public function test_no_job_or_step_lets_a_failure_through()
    {
        foreach ($this->workflow()['jobs'] as $name => $job) {
            $this->assertArrayNotHasKey('continue-on-error', $job, $name);

            foreach ($job['steps'] ?? [] as $step) {
                $this->assertArrayNotHasKey('continue-on-error', $step, $name.': '.($step['name'] ?? $step['uses'] ?? ''));
            }
        }
    }

    /**
     * The type check blocks publishing like lint and tests (ADR-013): a step
     * of a job that publish needs runs it, and the script runs vue-tsc.
     *
     * @see docs/review/03-roadmap.md step 13
     */
    public function test_the_type_check_gates_publishing()
    {
        $workflow = $this->workflow();
        $runs = [];

        foreach ((array) $workflow['jobs']['publish']['needs'] as $job) {
            foreach ($workflow['jobs'][$job]['steps'] ?? [] as $step) {
                $runs[] = trim($step['run'] ?? '');
            }
        }

        $this->assertContains('npm run typecheck', $runs);

        $scripts = json_decode(file_get_contents($this->path('package.json')), true)['scripts'];
        $this->assertSame('vue-tsc --noEmit', $scripts['typecheck']);
    }

    /**
     * Only publish may write packages, and it runs no project code: it pushes
     * the image image-smoke built and tested.
     */
    public function test_only_publish_writes_packages()
    {
        $workflow = $this->workflow();

        $this->assertSame(['contents' => 'read'], $workflow['permissions']);

        foreach ($workflow['jobs'] as $name => $job) {
            $writes = ($job['permissions']['packages'] ?? null) === 'write';
            $this->assertSame($name === 'publish', $writes, $name);
        }

        $steps = $workflow['jobs']['publish']['steps'];
        $this->assertNotContains('actions/checkout@v4', array_column($steps, 'uses'));
        $this->assertDoesNotMatchRegularExpression(self::BUILD, implode("\n", array_column($steps, 'run')));
    }

    /**
     * The upload is image-smoke's last step: reached only once every smoke
     * script passed.
     */
    public function test_the_image_published_is_the_one_the_smoke_tested()
    {
        $steps = $this->workflow()['jobs']['image-smoke']['steps'];
        $last = end($steps);

        $this->assertSame('actions/upload-artifact@v4', $last['uses']);
        $this->assertSame('image', $last['with']['name']);
        $this->assertMatchesRegularExpression(self::BUILD, implode("\n", array_column($steps, 'run')));
        $this->assertStringContainsString('scripts/smoke/backup-restore.sh', implode("\n", array_column($steps, 'run')));
        $this->assertStringContainsString('scripts/smoke/deploy-rollback.sh', implode("\n", array_column($steps, 'run')));
    }

    public function test_compose_runs_the_published_image_and_builds_nothing()
    {
        $compose = $this->compose();

        foreach ($compose['services'] as $name => $service) {
            $this->assertArrayNotHasKey('build', $service, $name);
        }

        foreach (['app', 'worker', 'scheduler'] as $name) {
            $this->assertSame(
                '${SAGRA_IMAGE:-ghcr.io/antoniomuzzolini/sagra}:${SAGRA_TAG:?set SAGRA_TAG in .env, see DEPLOY.md}',
                $compose['services'][$name]['image'],
                $name,
            );
        }
    }

    /**
     * Worker and scheduler start once the app is healthy: /up answers 200
     * (the image's healthcheck). Before, the worker started on a database
     * still being migrated and died once (step 0.13).
     *
     * @see docs/review/03-roadmap.md step 2.2b
     */
    public function test_worker_and_scheduler_wait_for_a_healthy_app()
    {
        $services = $this->compose()['services'];

        foreach (['worker', 'scheduler'] as $name) {
            $this->assertSame('service_healthy', $services[$name]['depends_on']['app']['condition'] ?? null, $name);
        }
    }

    /**
     * Nothing migrates when a container starts: scripts/deploy.sh migrates
     * as a step of its own, before the new containers start, so a release
     * can be rolled back.
     *
     * @see docs/review/03-roadmap.md step 2.2b
     */
    public function test_no_container_migrates_when_it_starts()
    {
        foreach ($this->compose()['services'] as $name => $service) {
            $this->assertArrayNotHasKey('RUN_MIGRATIONS', $service['environment'] ?? [], $name);
        }

        $this->assertStringContainsString('if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then', file_get_contents($this->path('docker/entrypoint.sh')));
    }

    /**
     * @return array<string, mixed>
     */
    private function compose(): array
    {
        return Yaml::parseFile($this->path('docker-compose.yml'));
    }

    /**
     * @return array<string, mixed>
     */
    private function workflow(): array
    {
        return Yaml::parseFile($this->path('.github/workflows/ci.yml'));
    }

    private function path(string $file): string
    {
        return dirname(__DIR__, 2).'/'.$file;
    }
}
