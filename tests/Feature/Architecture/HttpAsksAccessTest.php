<?php

namespace Tests\Feature\Architecture;

use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Middleware and controllers ask the request's Access for the current
 * event and the areas the actor runs (ADR-005, step 9.1), and not the
 * person or CurrentEvent again: each of those asks the database anew.
 *
 * The scan reads PHP tokens, so comments and strings don't count. A call
 * of managesArea() or managedAreaIds() passes when it is made on `$access`
 * or on `Access::of(...)`.
 *
 * @see docs/review/03-roadmap.md step 9.1
 */
class HttpAsksAccessTest extends TestCase
{
    private const AREA_METHODS = ['managesArea', 'managedAreaIds'];

    public function test_middleware_and_controllers_ask_the_access()
    {
        $this->assertSame([], $this->violations(base_path('app/Http'), base_path()));
    }

    public function test_the_scan_finds_each_way_of_asking_again()
    {
        $dir = sys_get_temp_dir().'/'.uniqid('access-scan-');
        mkdir($dir);
        file_put_contents("{$dir}/Example.php", <<<'PHP'
            <?php
            // CurrentEvent::resolve($person) in a comment is fine.
            $current = CurrentEvent::resolve($person, $id);
            $options = \App\Support\CurrentEvent::options($person);
            $request->user()->managesArea($areaId);
            $person->managedAreaIds();
            $access->managesArea($areaId);
            Access::of($request)->managedAreaIds();
            $label = 'CurrentEvent::resolve';
            PHP);

        try {
            $this->assertSame([
                'Example.php:3 CurrentEvent::',
                'Example.php:4 CurrentEvent::',
                'Example.php:5 ->managesArea()',
                'Example.php:6 ->managedAreaIds()',
            ], $this->violations($dir, $dir));
        } finally {
            unlink("{$dir}/Example.php");
            rmdir($dir);
        }
    }

    /**
     * @return list<string> "file:line what" for each call not made on Access
     */
    private function violations(string $dir, string $root): array
    {
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $name = str_replace("{$root}/", '', $file->getPathname());
            $tokens = array_values(array_filter(
                PhpToken::tokenize(file_get_contents($file->getPathname())),
                fn (PhpToken $token) => ! $token->isIgnorable(),
            ));

            foreach ($tokens as $i => $token) {
                $next = $tokens[$i + 1] ?? null;

                if ($this->namesCurrentEvent($token) && $next?->is(T_DOUBLE_COLON)) {
                    $found[] = "{$name}:{$token->line} CurrentEvent::";
                }

                if ($token->is(T_OBJECT_OPERATOR) && $next?->is(T_STRING) && in_array($next->text, self::AREA_METHODS, true)
                    && ! $this->madeOnAccess($tokens, $i)) {
                    $found[] = "{$name}:{$token->line} ->{$next->text}()";
                }
            }
        }

        sort($found);

        return $found;
    }

    private function namesCurrentEvent(PhpToken $token): bool
    {
        return ($token->is(T_STRING) && $token->text === 'CurrentEvent')
            || ($token->is(T_NAME_FULLY_QUALIFIED) && str_ends_with($token->text, '\\CurrentEvent'))
            || ($token->is(T_NAME_QUALIFIED) && str_ends_with($token->text, '\\CurrentEvent'));
    }

    /**
     * Whether the call at the `->` in $tokens[$arrow] is made on `$access`
     * or on `Access::of(...)`.
     *
     * @param  list<PhpToken>  $tokens
     */
    private function madeOnAccess(array $tokens, int $arrow): bool
    {
        $before = $tokens[$arrow - 1];

        if ($before->is(T_VARIABLE)) {
            return $before->text === '$access';
        }

        if ($before->text !== ')') {
            return false;
        }

        // Back to the opening parenthesis of the call, then its name.
        $depth = 0;
        for ($i = $arrow - 1; $i >= 0; $i--) {
            $depth += match ($tokens[$i]->text) {
                ')' => 1,
                '(' => -1,
                default => 0,
            };

            if ($depth === 0) {
                break;
            }
        }

        return ($tokens[$i - 1]->text ?? null) === 'of'
            && ($tokens[$i - 2] ?? null)?->is(T_DOUBLE_COLON)
            && ($tokens[$i - 3]->text ?? null) === 'Access';
    }
}
