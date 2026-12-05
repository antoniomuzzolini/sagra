<?php

namespace App\Providers;

use App\Models\Person;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The email behind «Password dimenticata?», in Italian like the rest
        // of the app: organizers and area managers always sign in with a
        // password (D26). The set-password token alone identifies the person
        // (see NewPasswordController): keep the email out of the link.
        ResetPassword::toMailUsing(fn (Person $person, string $token) => (new MailMessage)
            ->subject('Scegli una nuova password')
            ->greeting("Ciao {$person->name}!")
            ->line('Hai chiesto di cambiare la password del tuo account: tocca il pulsante per sceglierne una nuova.')
            ->action('Scegli la password', route('password.reset', ['token' => $token]))
            // One hour: the default of Person::createPasswordToken().
            ->line('Il link vale un\'ora: se scade, chiedine uno nuovo dalla pagina di accesso.')
            ->line('Se non l\'hai chiesto tu, puoi ignorare questa email: la tua password non cambia.')
            ->salutation("A presto,\n{$person->tenant->name}"));
    }
}
