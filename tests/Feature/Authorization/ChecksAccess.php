<?php

namespace Tests\Feature\Authorization;

use App\Models\Person;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/**
 * The access matrix format (roadmap step 0.3). A route table maps each
 * route to its cells, one per actor:
 *
 * - a single outcome, for a page with no record (it shows the current
 *   event);
 * - a pair [current, past]: the outcome on the record of the current
 *   Cucina and on the one of the past Cucina.
 *
 * An outcome is a status (200, 403, 404), 302 for a write that goes
 * through (no validation error), or 'invalid:<field>' for a refusal by
 * validation. A cell whose expected outcome differs is a bug(): it holds
 * the current outcome, the target and the step that changes it. The
 * matrix asserts the current outcome; the step inverts the cell.
 */
trait ChecksAccess
{
    /**
     * The steps that change a target cell. Steps 1.1 and 9.4 inverted
     * theirs; a step that freezes a target adds itself here.
     *
     * @var list<string>
     */
    private static array $steps = [];

    /**
     * @return array{now: int|string, target: int|string, step: string}
     */
    protected static function bug(int|string $now, int|string $target, string $step): array
    {
        return ['now' => $now, 'target' => $target, 'step' => $step];
    }

    /**
     * One data set per cell: method, uri, body, actor, record set (null
     * for a page), current outcome, target, step (null for a cell that is
     * already right).
     *
     * @param  array<string, array{string, string, Closure, array<string, mixed>}>  $routes
     * @return array<string, array{string, string, Closure, string, ?string, int|string, int|string, ?string}>
     */
    protected static function cells(array $routes): array
    {
        $cells = [];

        foreach ($routes as $route => [$method, $uri, $body, $actors]) {
            foreach ($actors as $actor => $outcome) {
                $byEdition = is_array($outcome) && array_is_list($outcome)
                    ? ['current' => $outcome[0], 'past' => $outcome[1]]
                    : [null => $outcome];

                foreach ($byEdition as $edition => $cell) {
                    $cell = is_array($cell) ? $cell : ['now' => $cell, 'target' => $cell, 'step' => null];
                    $set = match ($edition) {
                        'current' => 'cucina',
                        'past' => 'past',
                        default => null,
                    };
                    $name = $route.' · '.$actor.($edition ? " · {$edition}" : '');

                    $cells[$name] = [$method, $uri, $body, $actor, $set, $cell['now'], $cell['target'], $cell['step']];
                }
            }
        }

        return $cells;
    }

    protected function assertCell(string $method, string $uri, Closure $body, string $actor, ?string $set, int|string $now, int|string $target, ?string $step): void
    {
        $records = ($set ? $this->sets[$set] : $this->sets['cucina']) + ['supplier' => $this->supplier];
        $response = $this->send($this->actors[$actor], $method, $uri, $records, $body($records));
        $label = strtoupper($method)." {$uri} as {$actor}".($set ? " on {$set}" : '').($step ? " (target {$target}, step {$step})" : '');

        $this->assertOutcome($now, $response, $label);
    }

    protected function assertOutcome(int|string $outcome, TestResponse $response, string $label): void
    {
        if (is_string($outcome)) {
            [, $field] = explode(':', $outcome);
            $this->assertSame(302, $response->getStatusCode(), $label);
            $response->assertSessionHasErrors($field);

            return;
        }

        $this->assertSame($outcome, $response->getStatusCode(), $label);
        if ($outcome === 302) {
            $response->assertSessionHasNoErrors();
        }
    }

    /**
     * Every target cell names a step that changes it, and only target
     * cells do.
     *
     * @param  array<string, array{string, string, Closure, string, ?string, int|string, int|string, ?string}>  $cells
     */
    protected function assertTargetsNameAStep(array $cells): void
    {
        foreach ($cells as $name => [, , , , , $now, $target, $step]) {
            $this->assertSame($step === null, $now === $target, "{$name}: a target differs from now exactly when it names a step");
            $step === null || $this->assertContains($step, self::$steps, $name);
        }
    }

    /**
     * Call $uri as $person: {key} becomes the id of $records[key] (or the
     * value, for a string), files in $data go as uploads.
     *
     * @param  array<string, mixed>  $records
     * @param  array<string, mixed>  $data
     */
    protected function send(Person $person, string $method, string $uri, array $records, array $data = []): TestResponse
    {
        $url = '/'.preg_replace_callback('/\{(\w+)\}/', function (array $match) use ($records) {
            $value = $records[$match[1]];

            return is_string($value) ? $value : $value->getKey();
        }, $uri);

        $files = array_filter($data, fn ($value) => $value instanceof UploadedFile);

        return $this->actingAs($person)->call(strtoupper($method), $url, array_diff_key($data, $files), [], $files);
    }
}
