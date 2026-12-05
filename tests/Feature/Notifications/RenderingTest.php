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
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What each notification says, by mail and by push (ADR-009). The shift is
 * read back from the database, as the queue does when it runs the job, so
 * the dates go through the same round trip as in production (D36).
 *
 * @see docs/review/03-roadmap.md step 0.7
 */
class RenderingTest extends TestCase
{
    use RefreshDatabase;

    private const WHEN = 'sabato 10 luglio, ore 18:00–22:00';

    private const SALUTATION = "A presto,\nSagra della Polenta";

    private const RECOVERY_URL = 'https://example.test/m/abc';

    private const RESET_TOKEN = 'reset-token';

    /**
     * What Laravel's own template says around a notification, in English
     * until the template was published and worded in Italian.
     */
    private const TEMPLATE_ENGLISH = ['having trouble clicking', 'Regards,', 'All rights reserved', 'Hello!', 'Whoops!'];

    private Tenant $tenant;

    private Person $recipient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-07-01 10:00');

        $this->tenant = Tenant::factory()->create(['name' => 'Pro Loco']);
        $this->recipient = Person::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Maria', 'email' => 'maria@example.com']);
    }

    /**
     * Per notification: the push (title, body, path) and the mail (subject,
     * lines before and after the button, button and its path, salutation).
     * A null path is checked by the bug test below; a null push means the
     * notification has none.
     *
     * @return array<string, array{string, ?array{string, string, ?string}, array{string, list<string>, ?string, ?string, list<string>, ?string}}>
     */
    public static function notifications(): array
    {
        $when = self::WHEN;

        return [
            'AssignmentConfirmed' => ['AssignmentConfirmed',
                ['Sei confermato! ✅', "Cucina, {$when}", '/me'],
                ["Confermato: Cucina, {$when}", ["Sei confermato per il turno di Cucina di {$when}."], 'I tuoi turni', '/me', [], self::SALUTATION],
            ],
            'AvailabilityReceived' => ['AvailabilityReceived',
                ['Giulia si è offerto', "Cucina, {$when} — tocca per confermare", '/manage/shifts'],
                ['Nuova disponibilità per Cucina', ["Giulia si è offerto per il turno di Cucina di {$when}."], 'Vai a confermare', '/manage/shifts', [], self::SALUTATION],
            ],
            'MagicLinkRecovery' => ['MagicLinkRecovery',
                null,
                ["Il tuo nuovo link d'accesso ai turni", ['Ecco il tuo nuovo link personale: toccalo per tornare ai tuoi turni.'], 'Entra nei miei turni', self::RECOVERY_URL, ["Se non l'hai chiesto tu, puoi ignorare questa email."], "A presto,\nPro Loco"],
            ],
            'NewShiftsAvailable' => ['NewShiftsAvailable',
                ['Nuovi turni in Cucina!', "Dai un'occhiata e prenotati.", '/me'],
                ['Nuovi turni in Cucina', ['Sono usciti nuovi turni per Cucina (Sagra della Polenta).'], 'Prenotati', '/me', [], self::SALUTATION],
            ],
            // Laravel's own class, worded in AppServiceProvider. The link
            // carries the token only, never the email (S.2b).
            'ResetPassword' => ['ResetPassword',
                null,
                ['Scegli una nuova password', ['Hai chiesto di cambiare la password del tuo account: tocca il pulsante per sceglierne una nuova.'], 'Scegli la password', '/reset-password/'.self::RESET_TOKEN, ["Il link vale un'ora: se scade, chiedine uno nuovo dalla pagina di accesso.", "Se non l'hai chiesto tu, puoi ignorare questa email: la tua password non cambia."], "A presto,\nPro Loco"],
            ],
            'SeatFreed' => ['SeatFreed',
                ['Si è liberato un posto!', "Cucina, {$when} — Ci sei?", '/me'],
                ["Si è liberato un posto: Cucina, {$when}", ["Si è liberato un posto nel turno di Cucina di {$when}."], 'Ci sono!', '/me', [], self::SALUTATION],
            ],
            'ShiftCancelled' => ['ShiftCancelled',
                ['Turno annullato', "Cucina, {$when} — non ti aspettiamo più", '/me'],
                ["Turno annullato: Cucina, {$when}", ["Il turno di Cucina di {$when} è stato annullato, quindi non ti aspettiamo più."], 'I tuoi turni', '/me', [], self::SALUTATION],
            ],
            'ShiftReminder, with notes' => ['ShiftReminder',
                ['Domani tocca a te: Cucina', "{$when} — Portare il grembiule", '/me'],
                ['Promemoria turno: Cucina, sabato 10 luglio', ["Ti ricordiamo il tuo turno di domani in Cucina: {$when}.", 'Note: Portare il grembiule'], null, null, [], self::SALUTATION],
            ],
            'ShiftReminder, without notes' => ['ShiftReminder',
                ['Domani tocca a te: Cucina', $when, '/me'],
                ['Promemoria turno: Cucina, sabato 10 luglio', ["Ti ricordiamo il tuo turno di domani in Cucina: {$when}."], null, null, [], self::SALUTATION],
            ],
            'SignInWithPassword' => ['SignInWithPassword',
                null,
                ['Come rientrare: accedi con email e password', ['Hai chiesto un nuovo link per entrare. Tu hai un account, quindi non ti serve un link: entri con la tua email e la password.'], 'Accedi', '/login', ["Non ricordi la password? Nella pagina di accesso c'è il link per sceglierne una nuova.", "Se non l'hai chiesto tu, puoi ignorare questa email."], "A presto,\nPro Loco"],
            ],
            'SubstitutionRequested' => ['SubstitutionRequested',
                ['Giulia cerca un sostituto', "Cucina, {$when}", '/manage/shifts'],
                ['Richiesta di sostituzione in Cucina', ["Giulia non può più coprire il turno di Cucina di {$when} e cerca un sostituto."], 'Vai al turno', '/manage/shifts', [], self::SALUTATION],
            ],
            'TestNotification' => ['TestNotification',
                ['Le notifiche funzionano! 🎉', 'Questa è una notifica di prova.', '/dashboard'],
                ['Notifica di prova', ['Le notifiche email funzionano: questa è una prova.'], null, null, [], null],
            ],
        ];
    }

    /**
     * @param  ?array{string, string, ?string}  $push
     * @param  array{string, list<string>, ?string, ?string, list<string>, ?string}  $mail
     */
    #[DataProvider('notifications')]
    public function test_each_notification_says_what_it_should(string $class, ?array $push, array $mail)
    {
        $notification = $this->make($class, withNotes: ! str_contains($this->dataName(), 'without notes'));

        if ($push === null) {
            $this->assertFalse(method_exists($notification, 'toWebPush'));
        } else {
            [$title, $body, $path] = $push;
            $message = $notification->toWebPush($this->recipient->fresh())->toArray();

            $this->assertSame($title, $message['title']);
            $this->assertSame($body, $message['body']);

            if ($path !== null) {
                $this->assertSame(url($path), $message['data']['url']);
            }
        }

        [$subject, $intro, $action, $actionPath, $outro, $salutation] = $mail;
        $message = $notification->toMail($this->recipient->fresh());

        $this->assertSame($subject, $message->subject);
        $this->assertSame('Ciao Maria!', $message->greeting);
        $this->assertSame($intro, $message->introLines);
        $this->assertSame($action, $message->actionText);
        $this->assertSame($outro, $message->outroLines);
        $this->assertSame($salutation, $message->salutation);

        if ($actionPath !== null) {
            $this->assertSame(str_starts_with($actionPath, 'http') ? $actionPath : url($actionPath), $message->actionUrl);
        }

        // The template renders, with the greeting and the button's link.
        $html = (string) $message->render();
        $this->assertStringContainsString('Ciao Maria!', $html);

        if ($message->actionUrl !== null) {
            $this->assertStringContainsString($message->actionUrl, $html);
        }

        // The salutation keeps its line break: in Markdown a lone newline
        // is a space, which ran "A presto, Pro Loco" on one line.
        if ($salutation !== null) {
            $this->assertStringContainsString(str_replace("\n", "<br>\n", $salutation), $html);
        }

        $this->assertTemplateSpeaksItalian($message);
    }

    /**
     * The template's own words, with none of them set by the notification:
     * the greeting and salutation it falls back to, the line under the
     * button and the footer.
     */
    public function test_the_template_falls_back_to_italian()
    {
        $message = (new MailMessage)->line('Prova.')->action('Apri', 'https://example.test/prova');

        $this->assertStringContainsString('Ciao!', (string) $message->render());
        $this->assertStringContainsString('Ops!', (string) (clone $message)->error()->render());
        $this->assertStringContainsString('A presto,<br>', (string) $message->render());
        $this->assertTemplateSpeaksItalian($message);
        $this->assertTemplateSpeaksItalian((clone $message)->error());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function managementNotifications(): array
    {
        return [
            'AvailabilityReceived' => ['AvailabilityReceived'],
            'SubstitutionRequested' => ['SubstitutionRequested'],
        ];
    }

    /**
     * Was test_bug_adr009_management_notifications_link_to_me: the
     * notifications for whoever runs the area pointed at the volunteer's
     * page, while moderation lives in /manage/shifts.
     *
     * @see docs/review/03-roadmap.md step 1.6
     */
    #[DataProvider('managementNotifications')]
    public function test_management_notifications_link_to_gestione_turni(string $class)
    {
        $notification = $this->make($class);

        $this->assertSame(url('/manage/shifts'), $notification->toWebPush($this->recipient->fresh())->toArray()['data']['url']);
        $this->assertSame(url('/manage/shifts'), $notification->toMail($this->recipient->fresh())->actionUrl);
    }

    /**
     * Both parts of the email, as the mail channel builds them: the HTML and
     * the plain text that some clients show instead. Volunteers read them on
     * a phone, so the line under the button says to tap the link.
     */
    private function assertTemplateSpeaksItalian(MailMessage $message): void
    {
        $parts = [
            'html' => (string) $message->render(),
            'text' => (string) app(Markdown::class)->renderText($message->markdown, $message->data()),
        ];

        foreach ($parts as $part => $rendered) {
            if ($message->actionText !== null) {
                $this->assertStringContainsString(
                    "Se il pulsante «{$message->actionText}» non funziona, tocca questo link oppure copialo e incollalo nel browser:",
                    $rendered,
                    "The {$part} part has no Italian line under the button.",
                );
            }

            $this->assertStringContainsString('Tutti i diritti riservati.', $rendered, "The {$part} part has no Italian footer.");

            foreach (self::TEMPLATE_ENGLISH as $english) {
                $this->assertStringNotContainsString($english, $rendered, "The {$part} part still says «{$english}».");
            }
        }
    }

    private function make(string $class, bool $withNotes = true): Notification
    {
        $event = Event::factory()->for($this->tenant)->create(['name' => 'Sagra della Polenta']);
        $area = Area::factory()->for($event)->create(['tenant_id' => $this->tenant->id, 'name' => 'Cucina']);
        $created = Shift::factory()->for($area)->create([
            'tenant_id' => $this->tenant->id,
            'starts_at' => '2027-07-10 18:00',
            'ends_at' => '2027-07-10 22:00',
            'notes' => $withNotes ? 'Portare il grembiule' : null,
        ]);
        $volunteer = Person::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Giulia']);

        // Fresh copies, without loaded relations: what the queued job sees.
        $shift = Shift::query()->findOrFail($created->id);
        $area = Area::query()->findOrFail($area->id);

        return match ($class) {
            'AssignmentConfirmed' => new AssignmentConfirmed($shift),
            'AvailabilityReceived' => new AvailabilityReceived($volunteer->fresh(), $shift),
            'MagicLinkRecovery' => new MagicLinkRecovery(self::RECOVERY_URL, $this->tenant->name),
            'NewShiftsAvailable' => new NewShiftsAvailable($area),
            'ResetPassword' => new ResetPassword(self::RESET_TOKEN),
            'SeatFreed' => new SeatFreed($shift),
            'ShiftCancelled' => ShiftCancelled::of($shift),
            'SignInWithPassword' => new SignInWithPassword($this->tenant->name),
            'ShiftReminder' => new ShiftReminder($shift),
            'SubstitutionRequested' => new SubstitutionRequested($volunteer->fresh(), $shift),
            'TestNotification' => new TestNotification,
        };
    }
}
