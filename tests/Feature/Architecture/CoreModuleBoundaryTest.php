<?php

namespace Tests\Feature\Architecture;

use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Tests\TestCase;

/**
 * The core does not depend on the vertical modules (ADR-006, D42): no file
 * of `app/` outside a module names one of its classes. Today's violations
 * are listed below; the list may only shrink.
 *
 * The scan reads PHP tokens, so comments and strings don't count, and
 * matches class names by their last segment: the class names in `app/` are
 * unique, and module names (Supplier, Order, Till…) don't clash with core
 * identifiers.
 *
 * @see docs/review/03-roadmap.md step 0.6
 */
class CoreModuleBoundaryTest extends TestCase
{
    /**
     * Known violations: core file => the module classes it names.
     *
     * @var array<string, list<string>>
     */
    private const KNOWN = [
        // Tenant::suppliers(): ADR-006 wants it gone, or moved into the
        // supplies module.
        'app/Models/Tenant.php' => ['Supplier'],
    ];

    public function test_the_core_names_no_module_class_beyond_the_known_ones()
    {
        $this->assertSame(
            self::KNOWN,
            $this->violations(),
            'A core file names a module class (or a known violation is gone: drop it from KNOWN).',
        );
    }

    public function test_the_map_points_at_real_files()
    {
        foreach ($this->moduleFiles() as $file) {
            $this->assertFileExists(base_path($file));
        }

        $this->assertNotEmpty($this->moduleFiles());
    }

    /**
     * @return array<string, list<string>>
     */
    private function violations(): array
    {
        $moduleClasses = [];

        foreach (Modules::VERTICAL as $classes) {
            foreach ($classes as $class) {
                $moduleClasses[(new ReflectionClass($class))->getShortName()] = true;
            }
        }

        $violations = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $path = 'app/'.str_replace('\\', '/', substr($file->getPathname(), strlen(app_path()) + 1));

            if ($file->getExtension() !== 'php' || in_array($path, $this->moduleFiles(), true)) {
                continue;
            }

            $named = [];

            foreach (PhpToken::tokenize(file_get_contents($file->getPathname())) as $token) {
                if (! $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                    continue;
                }

                $short = substr(strrchr('\\'.$token->text, '\\'), 1);

                if (isset($moduleClasses[$short])) {
                    $named[$short] = true;
                }
            }

            if ($named !== []) {
                $names = array_keys($named);
                sort($names);
                $violations[$path] = $names;
            }
        }

        ksort($violations);

        return $violations;
    }

    /**
     * @return list<string>
     */
    private function moduleFiles(): array
    {
        $files = [];

        foreach (Modules::VERTICAL as $classes) {
            foreach ($classes as $class) {
                $path = (string) (new ReflectionClass($class))->getFileName();
                $files[] = 'app/'.str_replace('\\', '/', substr($path, strlen(app_path()) + 1));
            }
        }

        return $files;
    }
}
