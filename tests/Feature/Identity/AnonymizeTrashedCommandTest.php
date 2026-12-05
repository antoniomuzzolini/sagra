<?php

namespace Tests\Feature\Identity;

use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * people:anonymize-trashed (D34, D41): the rows that /people soft-deleted
 * before step 1.4 keep personal data, and the command anonymizes them.
 *
 * @see docs/review/03-roadmap.md step 1.4
 */
class AnonymizeTrashedCommandTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $legacy;

    private Person $active;

    private Person $erased;

    private ShiftSignup $future;

    private ShiftSignup $past;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $area = Area::factory()->for(Event::factory()->for($this->tenant))->create();

        // Deleted the old way: a bare soft delete, with everything on it.
        $this->legacy = Person::factory()->withPassword()->for($this->tenant)->create([
            'name' => 'Mario Rossi', 'phone' => '+39 333 1112222', 'email' => 'mario@example.com',
        ]);
        $this->future = ShiftSignup::factory()->assigned()->for($this->legacy)->create([
            'shift_id' => Shift::factory()->for($area)->create(['starts_at' => now()->addWeek(), 'ends_at' => now()->addWeek()->addHours(4)])->id,
        ]);
        $this->past = ShiftSignup::factory()->assigned()->for($this->legacy)->create([
            'shift_id' => Shift::factory()->for($area)->create(['starts_at' => now()->subWeek(), 'ends_at' => now()->subWeek()->addHours(4)])->id,
        ]);
        PersonRole::factory()->for($this->legacy)->create(['area_id' => $area->id, 'role' => Role::AreaManager]);
        $this->legacy->updatePushSubscription('https://push.test/endpoint', 'key', 'auth');
        Carbon::setTestNow(now()->subMonth());
        $this->legacy->delete();
        Carbon::setTestNow();

        $this->active = Person::factory()->for($this->tenant)->create(['name' => 'Anna Bianchi']);

        // Deleted the new way: nothing left to scrub.
        $this->erased = Person::factory()->for($this->tenant)->create();
        $this->erased->anonymize();
    }

    public function test_the_dry_run_counts_and_changes_nothing()
    {
        $before = $this->rows();

        $this->artisan('people:anonymize-trashed', ['--dry-run' => true])
            ->expectsOutput('1 deleted people still hold personal data. Dry run: nothing changed.')
            ->assertSuccessful();

        $this->assertSame($before, $this->rows());
        $this->assertModelExists($this->future);
    }

    public function test_it_anonymizes_only_the_deleted_rows_with_personal_data()
    {
        $deletedAt = Person::withTrashed()->findOrFail($this->legacy->id)->deleted_at;
        $untouched = $this->rows([$this->active->id, $this->erased->id]);

        $this->artisan('people:anonymize-trashed')
            ->expectsOutput('1 deleted people anonymized.')
            ->assertSuccessful();

        $legacy = Person::withTrashed()->findOrFail($this->legacy->id);
        $this->assertSame(
            ['name' => 'Utente rimosso', 'phone' => null, 'email' => null, 'password' => null],
            $legacy->only(['name', 'phone', 'email', 'password']),
        );
        // Still deleted, on the day it was.
        $this->assertEquals($deletedAt, $legacy->deleted_at);

        // The future seat and the role go, the past stays as history.
        $this->assertModelMissing($this->future);
        $this->assertModelExists($this->past);
        $this->assertSame(0, PersonRole::query()->where('person_id', $this->legacy->id)->count());
        $this->assertSame(0, $legacy->pushSubscriptions()->count());

        $this->assertSame($untouched, $this->rows([$this->active->id, $this->erased->id]));
    }

    public function test_a_second_run_finds_nothing()
    {
        $this->artisan('people:anonymize-trashed')->assertSuccessful();
        $after = $this->rows();

        $this->artisan('people:anonymize-trashed')
            ->expectsOutput('0 deleted people anonymized.')
            ->assertSuccessful();
        $this->artisan('people:anonymize-trashed', ['--dry-run' => true])
            ->expectsOutput('0 deleted people still hold personal data. Dry run: nothing changed.')
            ->assertSuccessful();

        $this->assertSame($after, $this->rows());
    }

    /**
     * Each column the erasure scrubs makes a deleted row count, on its own.
     */
    public function test_any_personal_field_left_counts()
    {
        $left = [
            'name' => 'Mario Rossi',
            'phone' => '+39 333 9998888',
            'email' => 'left@example.com',
            'password' => 'secret-pass',
            'email_verified_at' => now(),
            'link_requested_at' => now(),
            'remember_token' => 'token',
            'notification_preferences' => ['seat_freed' => false],
            'is_organizer' => true,
        ];

        foreach ($left as $column => $value) {
            $row = Person::factory()->for($this->tenant)->create();
            $row->anonymize();
            $row->forceFill([$column => $value])->save();

            $this->assertTrue(
                Person::onlyTrashed()->withPersonalData()->whereKey($row->id)->exists(),
                "A deleted row with {$column} counts",
            );
        }

        $this->assertFalse(Person::onlyTrashed()->withPersonalData()->whereKey($this->erased->id)->exists());
    }

    /**
     * @param  list<int>|null  $ids
     * @return list<array<string, mixed>>
     */
    private function rows(?array $ids = null): array
    {
        return Person::withTrashed()
            ->when($ids, fn ($query) => $query->whereKey($ids))
            ->orderBy('id')
            ->get()
            ->map(fn (Person $person) => $person->getAttributes())
            ->all();
    }
}
