<?php

namespace Tests\Feature\Notifications;

use App\Notifications\Base\FiesteNotification;
use App\Notifications\MagicLinkRecovery;
use App\Notifications\SignInWithPassword;
use ReflectionMethod;
use Tests\TestCase;

/**
 * What the notifications share stays in one place (ADR-009 B): each
 * extends FiesteNotification, picks its channels there, and leaves the
 * dates to it. ChannelsTest and RenderingTest check that they say and do
 * what they did before.
 *
 * @see docs/review/03-roadmap.md step 12
 */
class BaseNotificationTest extends TestCase
{
    /**
     * The answers to a recovery request go by mail, the address the
     * request came with, whatever the person's channels.
     */
    private const OWN_CHANNELS = [MagicLinkRecovery::class, SignInWithPassword::class];

    public function test_every_notification_extends_the_base()
    {
        foreach ($this->notifications() as $class) {
            $this->assertTrue(is_subclass_of($class, FiesteNotification::class), "{$class} does not extend FiesteNotification.");
        }
    }

    public function test_the_channels_are_picked_in_the_base_but_by_the_answers_to_a_recovery()
    {
        $own = array_values(array_filter(
            $this->notifications(),
            fn (string $class) => (new ReflectionMethod($class, 'via'))->getDeclaringClass()->getName() !== FiesteNotification::class,
        ));

        $this->assertSame(self::OWN_CHANNELS, $own);
    }

    public function test_no_notification_formats_a_date_of_its_own()
    {
        foreach (glob(app_path('Notifications/*.php')) as $file) {
            $this->assertDoesNotMatchRegularExpression('/isoFormat|->format\(/', file_get_contents($file), basename($file));
        }
    }

    /**
     * @return list<class-string>
     */
    private function notifications(): array
    {
        return array_map(fn (string $file) => 'App\\Notifications\\'.basename($file, '.php'), glob(app_path('Notifications/*.php')));
    }
}
