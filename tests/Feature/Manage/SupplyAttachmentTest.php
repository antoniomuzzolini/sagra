<?php

namespace Tests\Feature\Manage;

use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Supply;
use App\Models\SupplyAttachment;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SupplyAttachmentTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $organizer;

    private Event $event;

    private Area $area;

    private Supply $supply;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(SupplyAttachment::DISK);

        $this->tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->for($this->tenant)->create();
        $this->event = Event::factory()->for($this->tenant)->create();
        $this->area = Area::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);
        $this->supply = Supply::factory()->for($this->event)->create([
            'tenant_id' => $this->tenant->id, 'area_id' => $this->area->id,
        ]);
    }

    public function test_an_organizer_uploads_and_downloads_an_attachment()
    {
        $this->actingAs($this->organizer)->post("/supplies/{$this->supply->id}/attachments", [
            'file' => UploadedFile::fake()->create('fattura.pdf', 200, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $attachment = SupplyAttachment::firstOrFail();
        $this->assertSame('fattura.pdf', $attachment->name);
        Storage::disk(SupplyAttachment::DISK)->assertExists($attachment->path);

        $this->actingAs($this->organizer)->get("/supply-attachments/{$attachment->id}")
            ->assertOk()->assertDownload('fattura.pdf');
    }

    public function test_it_rejects_a_disallowed_file_type()
    {
        $this->actingAs($this->organizer)->post("/supplies/{$this->supply->id}/attachments", [
            'file' => UploadedFile::fake()->create('malware.exe', 10, 'application/octet-stream'),
        ])->assertSessionHasErrors('file');

        $this->assertSame(0, SupplyAttachment::count());
    }

    public function test_deleting_an_attachment_removes_the_file()
    {
        $this->actingAs($this->organizer)->post("/supplies/{$this->supply->id}/attachments", [
            'file' => UploadedFile::fake()->create('nota.pdf', 20, 'application/pdf'),
        ]);
        $attachment = SupplyAttachment::firstOrFail();

        $this->actingAs($this->organizer)->delete("/supply-attachments/{$attachment->id}")->assertRedirect();

        $this->assertNull($attachment->fresh());
        Storage::disk(SupplyAttachment::DISK)->assertMissing($attachment->path);
    }

    public function test_deleting_the_supply_removes_its_attachment_files()
    {
        $this->actingAs($this->organizer)->post("/supplies/{$this->supply->id}/attachments", [
            'file' => UploadedFile::fake()->create('nota.pdf', 20, 'application/pdf'),
        ]);
        $path = SupplyAttachment::firstOrFail()->path;

        $this->actingAs($this->organizer)->delete("/supplies/{$this->supply->id}");

        Storage::disk(SupplyAttachment::DISK)->assertMissing($path);
        $this->assertSame(0, SupplyAttachment::count());
    }

    public function test_a_manager_of_another_area_cannot_download()
    {
        $attachment = SupplyAttachment::create([
            'tenant_id' => $this->tenant->id, 'supply_id' => $this->supply->id,
            'path' => 'x/y.pdf', 'name' => 'fattura.pdf', 'mime' => 'application/pdf', 'size' => 1,
        ]);
        Storage::disk(SupplyAttachment::DISK)->put('x/y.pdf', 'data');

        $otherArea = Area::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);
        $stranger = Person::factory()->for($this->tenant)->create();
        PersonRole::factory()->create([
            'tenant_id' => $this->tenant->id, 'person_id' => $stranger->id,
            'event_id' => $this->event->id, 'area_id' => $otherArea->id, 'role' => Role::AreaManager,
        ]);

        $this->actingAs($stranger)->get("/supply-attachments/{$attachment->id}")->assertNotFound();
    }

    /**
     * Grouped by tenant and supply, under a random name: the original name,
     * which can carry personal data, is only on the row.
     *
     * @see docs/review/03-roadmap.md step 0.10
     */
    public function test_the_file_is_stored_under_the_tenant_and_the_supply()
    {
        $this->actingAs($this->organizer)->post("/supplies/{$this->supply->id}/attachments", [
            'file' => UploadedFile::fake()->create('Fattura Mario Rossi.pdf', 20, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $attachment = SupplyAttachment::firstOrFail();
        $this->assertMatchesRegularExpression(
            "#^supply-attachments/{$this->tenant->id}/{$this->supply->id}/[A-Za-z0-9]{40}\\.pdf$#",
            $attachment->path,
        );
        $this->assertSame('Fattura Mario Rossi.pdf', $attachment->name);
        $this->assertSame('application/pdf', $attachment->mime);
        $this->assertSame(20 * 1024, $attachment->size);
        Storage::disk(SupplyAttachment::DISK)->assertExists($attachment->path);
    }

    /**
     * A row whose file is gone (`attachments:orphans` lists them).
     *
     * @see docs/review/03-roadmap.md step 0.10
     */
    public function test_a_missing_file_is_a_404()
    {
        $attachment = SupplyAttachment::create([
            'tenant_id' => $this->tenant->id, 'supply_id' => $this->supply->id,
            'path' => "supply-attachments/{$this->tenant->id}/{$this->supply->id}/gone.pdf",
            'name' => 'fattura.pdf', 'mime' => 'application/pdf', 'size' => 1,
        ]);

        $this->actingAs($this->organizer)->get("/supply-attachments/{$attachment->id}")->assertNotFound();
    }
}
