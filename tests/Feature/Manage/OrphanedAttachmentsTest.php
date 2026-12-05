<?php

namespace Tests\Feature\Manage;

use App\Models\Supply;
use App\Models\SupplyAttachment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OrphanedAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(SupplyAttachment::DISK);
    }

    private function attachment(string $path, bool $withFile): SupplyAttachment
    {
        $supply = Supply::factory()->create();

        if ($withFile) {
            Storage::disk(SupplyAttachment::DISK)->put($path, 'pdf');
        }

        return SupplyAttachment::create([
            'tenant_id' => $supply->tenant_id,
            'supply_id' => $supply->id,
            'path' => $path,
            'name' => basename($path),
        ]);
    }

    public function test_no_attachments_is_a_clean_report()
    {
        $this->artisan('attachments:orphans')
            ->expectsOutput('All 0 attachment files are present.')
            ->assertSuccessful();
    }

    public function test_attachments_with_their_files_are_a_clean_report()
    {
        $this->attachment('supplies/a.pdf', withFile: true);
        $this->attachment('supplies/b.pdf', withFile: true);

        $this->artisan('attachments:orphans')
            ->expectsOutput('All 2 attachment files are present.')
            ->assertSuccessful();
    }

    public function test_rows_without_a_file_are_listed_across_tenants_and_fail()
    {
        $this->attachment('supplies/present.pdf', withFile: true);
        // Two different tenants: the report covers the whole instance, so a
        // tenant scope (roadmap step 10) must not narrow it.
        $first = $this->attachment('supplies/lost-1.pdf', withFile: false);
        $second = $this->attachment('supplies/lost-2.pdf', withFile: false);
        $this->assertNotSame($first->tenant_id, $second->tenant_id);

        $this->artisan('attachments:orphans')
            ->expectsOutput('2 of 3 attachments have no file:')
            ->expectsOutputToContain('supplies/lost-1.pdf')
            ->expectsOutputToContain('supplies/lost-2.pdf')
            ->doesntExpectOutputToContain('supplies/present.pdf')
            ->assertFailed();

        $this->assertDatabaseCount('supply_attachments', 3);
    }
}
