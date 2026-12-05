<?php

namespace Tests\Feature\Identity;

use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Shift;
use App\Models\Tenant;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phone and email are unique per association (ADR-004): every entry that
 * saves one refuses a contact already in the same association, and the
 * entries that give no password accept one used in another association.
 * For an account's email across associations see CrossTenantTakeoverTest
 * and CrossTenantAccountTest (S.2b).
 *
 * @see docs/review/03-roadmap.md step 0.4
 */
class ContactUniquenessTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+39 333 7654321';

    private const EMAIL = 'contatto@example.com';

    private Tenant $tenant;

    /** @var array<string, mixed> */
    private array $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->tenant = Tenant::factory()->create();
        $event = Event::factory()->create(['tenant_id' => $this->tenant->id]);
        $area = Area::factory()->create(['event_id' => $event->id]);
        $manager = Person::factory()->withPassword()->create(['tenant_id' => $this->tenant->id]);
        PersonRole::factory()->create(['person_id' => $manager->id, 'area_id' => $area->id]);

        $this->fixture = [
            'organizer' => Person::factory()->organizer()->create(['tenant_id' => $this->tenant->id]),
            'manager' => $manager,
            'volunteer' => Person::factory()->create(['tenant_id' => $this->tenant->id, 'phone' => null, 'email' => null]),
            'area' => $area,
            'shift' => Shift::factory()->create(['area_id' => $area->id, 'starts_at' => now()->addWeek(), 'ends_at' => now()->addWeek()->addHours(4)]),
            'token' => $this->tenant->inviteToken(),
        ];
    }

    /**
     * Every entry that saves a contact: who calls it, the request, and
     * the field. `account` marks the entries that give a password login.
     *
     * @return array<string, array{string, string, Closure, string, bool}>
     */
    public static function entries(): array
    {
        $new = fn (string $field) => fn (array $f, string $contact) => ['name' => 'Persona nuova', $field => $contact];

        return [
            'store, phone' => ['organizer', 'post people', $new('phone'), 'phone', false],
            'store, email' => ['organizer', 'post people', $new('email'), 'email', false],
            'update, phone' => ['organizer', 'put people/{volunteer}', fn (array $f, string $contact) => ['name' => 'Volontario', 'phone' => $contact], 'phone', false],
            'update, email' => ['organizer', 'put people/{volunteer}', fn (array $f, string $contact) => ['name' => 'Volontario', 'email' => $contact], 'email', false],
            'join, phone' => ['guest', 'post join/{token}', $new('phone'), 'phone', false],
            'ManagerPeople, phone' => ['manager', 'post me/people', $new('phone'), 'phone', false],
            // A manager needs an email (D26), and gets an account invite.
            'AreaManager, phone' => ['organizer', 'post areas/{area}/managers', fn (array $f, string $contact) => ['name' => 'Persona nuova', 'phone' => $contact, 'email' => 'nuova.responsabile@example.com'], 'phone', true],
            'AreaManager, email' => ['organizer', 'post areas/{area}/managers', $new('email'), 'email', true],
            'assign, phone' => ['manager', 'post me/shifts/{shift}/assign', $new('phone'), 'phone', false],
            '/me/contact, phone' => ['volunteer', 'put me/contact', fn (array $f, string $contact) => ['phone' => $contact], 'phone', false],
            '/me/contact, email' => ['volunteer', 'put me/contact', fn (array $f, string $contact) => ['email' => $contact], 'email', false],
            'account invite, email' => ['organizer', 'post people/{volunteer}/account-invite', fn (array $f, string $contact) => ['email' => $contact], 'email', true],
            'settings/profile, email' => ['manager', 'patch settings/profile', fn (array $f, string $contact) => ['name' => 'Responsabile', 'email' => $contact], 'email', true],
        ];
    }

    /**
     * @return array<string, array{string, string, Closure, string, bool}>
     */
    public static function passwordlessEntries(): array
    {
        return array_filter(self::entries(), fn (array $entry) => ! $entry[4]);
    }

    #[DataProvider('entries')]
    public function test_a_contact_already_in_the_association_is_rejected(string $actor, string $route, Closure $body, string $field, bool $account)
    {
        $contact = $field === 'phone' ? self::PHONE : self::EMAIL;
        Person::factory()->create(['tenant_id' => $this->tenant->id, $field => $contact]);

        $this->submit($actor, $route, $body($this->fixture, $contact))->assertSessionHasErrors($field);

        $this->assertSame(1, Person::where($field, $contact)->count());
    }

    #[DataProvider('passwordlessEntries')]
    public function test_a_contact_of_another_association_is_accepted(string $actor, string $route, Closure $body, string $field, bool $account)
    {
        $contact = $field === 'phone' ? self::PHONE : self::EMAIL;
        Person::factory()->create([$field => $contact]); // another tenant

        $this->submit($actor, $route, $body($this->fixture, $contact))->assertSessionHasNoErrors();

        $this->assertTrue(Person::where('tenant_id', $this->tenant->id)->where($field, $contact)->exists());
    }

    /**
     * Was test_bug_adr004_readding_a_deleted_phone_is_a_500: the unique
     * index counted deleted rows, the validation did not, and the insert
     * failed. Deleting from /people now erases (D34), so the phone is free.
     *
     * @see docs/review/03-roadmap.md step 1.4
     */
    public function test_a_deleted_persons_phone_can_be_added_again()
    {
        $organizer = $this->fixture['organizer'];
        $person = Person::factory()->create(['tenant_id' => $this->tenant->id, 'phone' => self::PHONE]);
        $this->actingAs($organizer)->delete("/people/{$person->id}")->assertRedirect();
        $this->assertSoftDeleted($person);

        $this->actingAs($organizer)->post('/people', ['name' => 'Di nuovo', 'phone' => self::PHONE])->assertSessionHasNoErrors();

        $this->assertSame('Di nuovo', Person::query()->where('tenant_id', $this->tenant->id)->where('phone', self::PHONE)->sole()->name);
    }

    /**
     * Was test_bug_adr004_settings_profile_counts_deleted_people: the
     * settings counted deleted people (no withoutTrashed), so a deleted
     * person's email stayed taken there alone.
     *
     * @see docs/review/03-roadmap.md step 1.4
     */
    public function test_settings_profile_ignores_deleted_people()
    {
        $manager = $this->fixture['manager'];
        Person::factory()->create(['tenant_id' => $this->tenant->id, 'email' => self::EMAIL])->delete();

        $this->actingAs($manager)->patch('/settings/profile', ['name' => 'Responsabile', 'email' => self::EMAIL])
            ->assertSessionHasNoErrors();

        $this->assertSame(self::EMAIL, $manager->fresh()->email);
    }

    /**
     * A row deleted before step 1.4 keeps its contacts until
     * people:anonymize-trashed runs: the partial indexes let a new person
     * of the association use them meanwhile, at every entry.
     *
     * @see docs/review/03-roadmap.md step 1.4
     */
    #[DataProvider('entries')]
    public function test_a_contact_kept_by_a_deleted_row_is_accepted(string $actor, string $route, Closure $body, string $field, bool $account)
    {
        $contact = $field === 'phone' ? self::PHONE : self::EMAIL;
        Person::factory()->create(['tenant_id' => $this->tenant->id, $field => $contact])->delete();

        $this->submit($actor, $route, $body($this->fixture, $contact))->assertSessionHasNoErrors();

        $this->assertSame(1, Person::query()->where('tenant_id', $this->tenant->id)->where($field, $contact)->count());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function submit(string $actor, string $route, array $data): TestResponse
    {
        [$method, $uri] = explode(' ', $route);
        $url = '/'.preg_replace_callback('/\{(\w+)\}/', fn (array $m) => is_string($this->fixture[$m[1]]) ? $this->fixture[$m[1]] : $this->fixture[$m[1]]->getKey(), $uri);

        if ($actor !== 'guest') {
            $this->actingAs($this->fixture[$actor]);
        }

        return $this->call(strtoupper($method), $url, $data);
    }
}
