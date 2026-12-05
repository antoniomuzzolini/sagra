<?php

namespace Tests\Feature\Notifications;

use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\Shift;
use App\Models\Tenant;
use App\Notifications\AssignmentConfirmed;
use App\Notifications\AvailabilityReceived;
use App\Notifications\MagicLinkRecovery;
use App\Notifications\NewShiftsAvailable;
use App\Notifications\SeatFreed;
use App\Notifications\ShiftCancelled;
use App\Notifications\ShiftReminder;
use App\Notifications\SignInWithPassword;
use App\Notifications\SubstitutionRequested;
use App\Notifications\TestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Which channels each notification picks (ADR-009): every notification ×
 * push subscription × email × the person's opt-outs.
 *
 * - Push first, then mail, each only if the person has it (D10).
 * - The two broadcasts ("nuovi turni", "posto liberato") honour their
 *   opt-out; the others ignore the preferences.
 * - The recovery link always goes by mail.
 *
 * @see docs/review/03-roadmap.md step 0.7
 */
class ChannelsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> notification => how it picks its channels */
    private const KINDS = [
        'AssignmentConfirmed' => 'personal',
        'AvailabilityReceived' => 'personal',
        'MagicLinkRecovery' => 'mail only',
        'NewShiftsAvailable' => 'broadcast',
        'SeatFreed' => 'broadcast',
        'ShiftCancelled' => 'personal',
        'ShiftReminder' => 'personal',
        'SignInWithPassword' => 'mail only',
        'SubstitutionRequested' => 'personal',
        'TestNotification' => 'personal',
    ];

    /**
     * @return array<string, array{string, bool, bool, bool}>
     */
    public static function matrix(): array
    {
        $rows = [];

        foreach (array_keys(self::KINDS) as $notification) {
            foreach ([true, false] as $push) {
                foreach ([true, false] as $email) {
                    foreach ([false, true] as $muted) {
                        $label = $notification
                            .($push ? ', push' : ', no push')
                            .($email ? ', email' : ', no email')
                            .($muted ? ', muted' : '');
                        $rows[$label] = [$notification, $push, $email, $muted];
                    }
                }
            }
        }

        return $rows;
    }

    #[DataProvider('matrix')]
    public function test_each_notification_picks_its_channels(string $notification, bool $push, bool $email, bool $muted)
    {
        $tenant = Tenant::factory()->create();
        $person = Person::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => $email ? 'maria@example.com' : null,
            // Muted: every broadcast switched off.
            'notification_preferences' => $muted ? ['new_shifts' => false, 'seat_freed' => false] : null,
        ]);

        if ($push) {
            $person->updatePushSubscription('https://push.test/endpoint', 'key', 'auth');
        }

        $expected = match (self::KINDS[$notification]) {
            'mail only' => ['mail'],
            'broadcast' => $muted ? [] : $this->channels($push, $email),
            'personal' => $this->channels($push, $email),
        };

        $this->assertSame($expected, $this->make($notification, $tenant)->via($person->fresh()));
    }

    public function test_the_matrix_covers_every_notification()
    {
        $classes = array_map(fn (string $file) => basename($file, '.php'), glob(app_path('Notifications/*.php')));
        sort($classes);

        $this->assertSame($classes, array_keys(self::KINDS));
    }

    /**
     * @return list<string>
     */
    private function channels(bool $push, bool $email): array
    {
        return array_values(array_filter([$push ? WebPushChannel::class : null, $email ? 'mail' : null]));
    }

    private function make(string $notification, Tenant $tenant): Notification
    {
        $area = Area::factory()->for(Event::factory()->for($tenant))->create(['tenant_id' => $tenant->id]);
        $shift = Shift::factory()->for($area)->create(['tenant_id' => $tenant->id]);
        $volunteer = Person::factory()->create(['tenant_id' => $tenant->id]);

        return match ($notification) {
            'AssignmentConfirmed' => new AssignmentConfirmed($shift),
            'AvailabilityReceived' => new AvailabilityReceived($volunteer, $shift),
            'MagicLinkRecovery' => new MagicLinkRecovery('https://example.test/m/abc', $tenant->name),
            'NewShiftsAvailable' => new NewShiftsAvailable($area),
            'SeatFreed' => new SeatFreed($shift),
            'ShiftCancelled' => ShiftCancelled::of($shift),
            'SignInWithPassword' => new SignInWithPassword($tenant->name),
            'ShiftReminder' => new ShiftReminder($shift),
            'SubstitutionRequested' => new SubstitutionRequested($volunteer, $shift),
            'TestNotification' => new TestNotification,
        };
    }
}
