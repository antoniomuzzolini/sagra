<?php

namespace Tests\Feature\Identity;

use App\Models\Person;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phones are saved as typed (ADR-004). Uniqueness compares the strings;
 * recovery compares the last 9 digits. These tests pin both, for the scope
 * of step 10.3 (recovery runs with no tenant) and the normalization of
 * step 16.
 *
 * @see docs/review/03-roadmap.md step 0.4
 */
class PhoneFormatTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @see docs/review/03-roadmap.md step 16
     */
    public function test_bug_adr004_same_number_in_two_formats_is_accepted_twice()
    {
        $organizer = Person::factory()->organizer()->create();

        $this->actingAs($organizer)->post('/people', ['name' => 'Mario', 'phone' => '333 1234567'])->assertSessionHasNoErrors();
        $this->actingAs($organizer)->post('/people', ['name' => 'Mario di nuovo', 'phone' => '+393331234567'])->assertSessionHasNoErrors();

        $this->assertSame(2, Person::where('tenant_id', $organizer->tenant_id)->whereNotNull('phone')->count());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function formats(): array
    {
        return [
            'spaces, typed bare' => ['+39 333 1234567', '3331234567'],
            'bare, typed with prefix' => ['3331234567', '+39 333 1234567'],
            'groups of three' => ['333 123 4567', '3331234567'],
            '0039 prefix' => ['0039 333 1234567', '333 1234567'],
            'dashes and dots' => ['333-123.4567', '+393331234567'],
        ];
    }

    #[DataProvider('formats')]
    public function test_recovery_matches_common_italian_formats(string $stored, string $typed)
    {
        Notification::fake();
        $person = Person::factory()->create(['phone' => $stored, 'email' => null]);

        $this->post('/recover', ['contact' => $typed])->assertRedirect();

        $this->assertNotNull($person->fresh()->link_requested_at);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function shortContacts(): array
    {
        return [
            '8 digits of the tail' => ['31234567'],
            '7 digits' => ['1234567'],
            'letters around few digits' => ['abc 4567'],
        ];
    }

    #[DataProvider('shortContacts')]
    public function test_short_contacts_match_nobody(string $typed)
    {
        Notification::fake();
        $person = Person::factory()->create(['phone' => '+39 333 1234567', 'email' => null]);

        $this->post('/recover', ['contact' => $typed])->assertRedirect()->assertSessionHas('recoveryRequested', true);

        $this->assertNull($person->fresh()->link_requested_at);
    }
}
