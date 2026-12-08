<?php

namespace Tests\Feature\Observability;

use App\Exceptions\DomainRuleException;
use App\Mail\ExceptionAlert;
use App\Models\Person;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/**
 * Every error Laravel reports is mailed to ALERT_EMAIL, at most once an hour
 * for the same error (same class, file and line).
 *
 * @see docs/review/03-roadmap.md step 3.1
 */
class ExceptionReportingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['fieste.alerts.email' => 'tech@fieste.example']);
        Mail::fake();

        Route::get('/_test/boom/{token}', fn () => throw new RuntimeException('Boom: something broke.'));
        Route::get('/_test/other', fn () => throw new LogicException('Another bug.'));
        Route::get('/_test/elsewhere', fn () => throw new RuntimeException('Boom: something broke.'));
        Route::get('/_test/order/{id}', fn (string $id) => throw new RuntimeException("Order {$id} broke."));
        Route::get('/_test/domain', fn () => throw new DomainRuleException('Il turno è pieno.'));
        Route::get('/_test/invalid', fn () => throw ValidationException::withMessages(['name' => 'Manca il nome.']));
    }

    public function test_an_error_is_mailed_to_the_technical_address()
    {
        $person = Person::factory()->for(Tenant::factory())->create();

        $this->actingAs($person)->get('/_test/boom/secret-magic-token?invite=another-secret')->assertServerError();

        Mail::assertSent(ExceptionAlert::class, function (ExceptionAlert $mail) use ($person) {
            $text = $mail->render();

            return $mail->hasTo('tech@fieste.example')
                && str_contains($mail->envelope()->subject, 'RuntimeException: Boom: something broke.')
                && str_contains($text, 'RuntimeException: Boom: something broke.')
                && str_contains($text, "Where: GET /_test/boom/{token} · person #{$person->id}")
                && str_contains($text, 'ExceptionReportingTest.php:')
                && ! str_contains($text, 'secret');
        });
    }

    /**
     * The same class from the same line, whatever the message says: messages
     * often carry ids.
     */
    public function test_the_same_error_is_mailed_once_an_hour()
    {
        $this->get('/_test/order/1')->assertServerError();
        $this->get('/_test/order/2')->assertServerError();

        Mail::assertSentCount(1);

        $this->travel(61)->minutes();
        $this->get('/_test/order/3')->assertServerError();

        Mail::assertSentCount(2);
    }

    public function test_different_errors_are_mailed_each()
    {
        $this->get('/_test/boom/a')->assertServerError();
        $this->get('/_test/other')->assertServerError();
        $this->get('/_test/elsewhere')->assertServerError(); // same class, another line

        Mail::assertSentCount(3);
    }

    public function test_what_laravel_doesnt_report_isnt_mailed()
    {
        $this->get('/_test/missing')->assertNotFound();
        $this->get('/_test/domain')->assertRedirect();
        $this->get('/_test/invalid')->assertRedirect();

        Mail::assertNothingSent();
    }

    public function test_without_an_address_errors_are_only_logged()
    {
        config(['fieste.alerts.email' => null]);

        $this->get('/_test/boom/a')->assertServerError();

        Mail::assertNothingSent();
    }

    /**
     * Reporting never fails the request nor loops: a mail that can't go is
     * a warning in the log, next to the error.
     */
    public function test_a_mail_that_fails_leaves_the_error_page_and_a_warning()
    {
        Mail::shouldReceive('to')->andThrow(new RuntimeException('SMTP is down'));
        Log::spy();

        $this->get('/_test/boom/a')->assertServerError();

        Log::shouldHaveReceived('warning')->once()->with('The error alert could not be sent: SMTP is down');
        Log::shouldHaveReceived('error')->once();
    }
}
