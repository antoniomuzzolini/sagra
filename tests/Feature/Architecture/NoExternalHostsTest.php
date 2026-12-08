<?php

namespace Tests\Feature\Architecture;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The pages load nothing from another host (ADR-010): a font CDN learns the
 * address and the browser of everyone who opens a page, volunteers
 * included, and would be one more sub-processor. Links a person clicks,
 * like WhatsApp's, are not loads and stay.
 *
 * The last two tests read the build (`npm run build`), as every test that
 * renders a page does: CI builds before the backend tests.
 *
 * @see docs/review/03-roadmap.md step 8
 */
class NoExternalHostsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_layout_names_no_external_host()
    {
        $layout = File::get(resource_path('views/app.blade.php'));

        $this->assertSame(0, preg_match_all('#(https?:)?//[a-z0-9.-]+\.[a-z]{2,}#i', $layout, $hosts), 'Hosts in app.blade.php: '.implode(', ', $hosts[0]));
    }

    public function test_a_page_loads_its_scripts_and_styles_from_the_app()
    {
        $html = $this->get('/login')->assertOk()->getContent();

        preg_match_all('#<(?:script|link)\b[^>]*\b(?:src|href)="([^"]+)"#i', $html, $matches);
        $this->assertNotEmpty($matches[1]);

        foreach ($matches[1] as $url) {
            $this->assertTrue(
                ! preg_match('#^(https?:)?//#i', $url) || str_starts_with($url, rtrim(config('app.url'), '/').'/'),
                "{$url} comes from another host.",
            );
        }
    }

    public function test_the_built_styles_load_no_font_from_another_host()
    {
        $manifest = json_decode(File::get(public_path('build/manifest.json')), true);
        $styles = collect($manifest)->flatMap(fn (array $chunk) => $chunk['css'] ?? [])->unique();
        $this->assertNotEmpty($styles);

        $css = $styles->map(fn (string $path) => File::get(public_path("build/{$path}")))->implode("\n");

        // The font comes with the build.
        $this->assertSame(1, preg_match('#@font-face\s*\{\s*font-family:\s*["\']?Instrument Sans#', $css), 'The build has no @font-face for Instrument Sans.');
        $this->assertSame(0, preg_match_all('#(url\(|@import)\s*["\']?(https?:)?//#i', $css, $loads), 'External loads: '.implode(', ', $loads[0]));
    }
}
