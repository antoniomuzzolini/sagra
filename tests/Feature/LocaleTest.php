<?php

namespace Tests\Feature;

use App\Models\Person;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The framework speaks Italian (ADR-013): APP_LOCALE=it and lang/it hold
 * the messages that Laravel writes for the app, the ones a person reads on a
 * form, in a reset mail or on an error page. The texts the app writes itself
 * are in Italian in its own code.
 *
 * @see docs/review/03-roadmap.md step 13
 */
class LocaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_app_speaks_italian()
    {
        $this->assertSame('it', app()->getLocale());
        $this->get('/login')->assertSee('<html lang="it">', false);
    }

    public function test_a_validation_error_is_in_italian()
    {
        $this->post('/login', ['email' => '', 'password' => ''])
            ->assertSessionHasErrors([
                'email' => 'Il campo email è obbligatorio.',
                'password' => 'Il campo password è obbligatorio.',
            ]);
    }

    /**
     * The field is named as the form names it: "nome", not "name".
     */
    public function test_a_field_has_its_italian_name()
    {
        $this->actingAs(Person::factory()->organizer()->create())
            ->patch('/settings/profile', ['name' => '', 'email' => 'not-an-email'])
            ->assertSessionHasErrors([
                'name' => 'Il campo nome è obbligatorio.',
                'email' => 'Il campo email deve essere un indirizzo email valido.',
            ]);
    }

    public function test_wrong_credentials_are_in_italian()
    {
        $person = Person::factory()->organizer()->create();

        $this->post('/login', ['email' => $person->email, 'password' => 'wrong-password'])
            ->assertSessionHasErrors(['email' => 'Email o password non corrette.']);
    }

    public function test_the_reset_link_answer_is_in_italian()
    {
        $this->post('/forgot-password', ['email' => 'nobody@example.com'])
            ->assertSessionHas('status', "Se l'account esiste, ti arriva un'email con il link per cambiare la password.");
    }

    /**
     * The reset mail is the framework's own notification: subject, lines,
     * button, the help under it and the footer all come from lang/it.json.
     */
    public function test_the_password_reset_mail_is_in_italian()
    {
        Notification::fake();
        $person = Person::factory()->organizer()->create();

        $this->post('/forgot-password', ['email' => $person->email]);

        Notification::assertSentTo($person, ResetPassword::class, function (ResetPassword $notification) use ($person) {
            $mail = $notification->toMail($person);
            $html = html_entity_decode((string) $mail->render(), ENT_QUOTES);

            $this->assertSame('Cambio della password', $mail->subject);

            foreach ([
                'Ciao!',
                'Ricevi questa email perché è stato chiesto di cambiare la password del tuo account.',
                'Cambia la password',
                'Il link scade tra 60 minuti.',
                "Se non l'hai chiesto tu, ignora questa email: la password resta quella di prima.",
                'A presto,',
                'Se il pulsante "Cambia la password" non funziona, copia e incolla questo indirizzo nel browser:',
                'Tutti i diritti riservati.',
            ] as $text) {
                $this->assertStringContainsString($text, $html);
            }

            $this->assertDoesNotMatchRegularExpression('/Hello|Regards|Reset Password|trouble clicking|rights reserved/', $html);

            return true;
        });
    }

    /**
     * @return array<string, array{string}>
     */
    public static function frameworkFiles(): array
    {
        return array_combine(
            ['auth', 'pagination', 'passwords', 'validation'],
            [['auth'], ['pagination'], ['passwords'], ['validation']],
        );
    }

    /**
     * Every message that Laravel has in English has an Italian one: a key
     * added by a framework update fails here instead of reaching a person in
     * English.
     */
    #[DataProvider('frameworkFiles')]
    public function test_every_framework_message_has_an_italian_one(string $file)
    {
        $english = require base_path("vendor/laravel/framework/src/Illuminate/Translation/lang/en/{$file}.php");
        $italian = require lang_path("it/{$file}.php");

        // An empty group in English (`attributes`) is filled in Italian.
        $keys = fn (array $messages) => array_keys(array_filter(Arr::dot($messages), fn ($message) => $message !== []));

        $this->assertSame([], array_values(array_diff($keys($english), $keys($italian))));
        $this->assertSame([], array_values(array_diff(
            ['auth', 'pagination', 'passwords', 'validation'],
            array_map(fn ($path) => basename($path, '.php'), glob(lang_path('it/*.php'))),
        )));
    }

    /**
     * The framework's strings without a key (mails, error pages): each one
     * the app can show has its Italian in lang/it.json.
     */
    public function test_the_framework_strings_a_person_can_read_are_in_italian()
    {
        $strings = [
            // Mail layout.
            'Hello!', 'Whoops!', 'Regards,', 'All rights reserved.',
            "If you're having trouble clicking the \":actionText\" button, copy and paste the URL below\ninto your web browser:",
            // Reset password and verify email notifications.
            'Reset Password Notification', 'Reset Password',
            'You are receiving this email because we received a password reset request for your account.',
            'This password reset link will expire in :count minutes.',
            'If you did not request a password reset, no further action is required.',
            'Verify Email Address', 'Please click the button below to verify your email address.',
            'If you did not create an account, no further action is required.',
            // Error pages.
            'Unauthorized', 'Forbidden', 'Not Found', 'Page Expired', 'Payment Required',
            'Too Many Requests', 'Server Error', 'Service Unavailable',
            // The app's own key, kept in English for the reset controller.
            'A reset link will be sent if the account exists.',
        ];

        $translations = json_decode(file_get_contents(lang_path('it.json')), true);

        $this->assertSame([], array_values(array_diff($strings, array_keys($translations))));
    }
}
