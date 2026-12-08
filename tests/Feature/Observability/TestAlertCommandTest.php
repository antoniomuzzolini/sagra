<?php

namespace Tests\Feature\Observability;

use App\Exceptions\TestAlert;
use App\Mail\ExceptionAlert;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

/**
 * `fieste:test-alert` mails a made-up error, to check that alerts arrive.
 * It isn't throttled: a second try after fixing the mail settings goes too.
 *
 * @see docs/review/03-roadmap.md step 3.1
 */
class TestAlertCommandTest extends TestCase
{
    public function test_it_mails_a_test_alert_every_time()
    {
        config(['fieste.alerts.email' => 'tech@fieste.example', 'mail.default' => 'smtp']);
        Mail::fake();

        $this->artisan('fieste:test-alert')
            ->expectsOutput('Test alert sent to tech@fieste.example.')
            ->doesntExpectOutputToContain('MAIL_MAILER')
            ->assertSuccessful();
        $this->artisan('fieste:test-alert')->assertSuccessful();

        Mail::assertSent(ExceptionAlert::class, 2);
        Mail::assertSent(ExceptionAlert::class, fn (ExceptionAlert $mail) => $mail->hasTo('tech@fieste.example')
            && $mail->exception instanceof TestAlert
            && str_contains($mail->render(), 'Where: artisan '));
    }

    public function test_it_warns_when_mail_goes_to_the_log()
    {
        config(['fieste.alerts.email' => 'tech@fieste.example', 'mail.default' => 'log']);
        Mail::fake();

        $this->artisan('fieste:test-alert')
            ->expectsOutputToContain('MAIL_MAILER is log: the alert goes to the log, not to an inbox.')
            ->assertSuccessful();
    }

    public function test_without_an_address_it_fails()
    {
        config(['fieste.alerts.email' => null]);
        Mail::fake();

        $this->artisan('fieste:test-alert')
            ->expectsOutputToContain('ALERT_EMAIL is not set')
            ->assertFailed();

        Mail::assertNothingSent();
    }

    public function test_a_mail_that_fails_says_why()
    {
        config(['fieste.alerts.email' => 'tech@fieste.example']);
        Mail::shouldReceive('to')->andThrow(new RuntimeException('Connection refused'));

        $this->artisan('fieste:test-alert')
            ->expectsOutputToContain('The alert could not be sent to tech@fieste.example: Connection refused')
            ->assertFailed();
    }
}
