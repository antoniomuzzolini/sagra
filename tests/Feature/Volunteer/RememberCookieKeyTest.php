<?php

namespace Tests\Feature\Volunteer;

use App\Models\Person;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * DEPLOY.md, "Moving to a new server": a new APP_KEY signs every volunteer
 * out, unless the old one is in APP_PREVIOUS_KEYS. scripts/smoke/move.sh
 * checks the same on the image; these run with the suite.
 *
 * The cookie comes from a real magic link: its last part is an HMAC of the
 * password hash keyed with APP_KEY, which Laravel checks since 12.6x. A
 * cookie written by hand with the bare password hash would not see it.
 */
class RememberCookieKeyTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_remember_cookie_opens_the_page_with_the_same_key()
    {
        $cookie = $this->rememberCookie(Person::factory()->create());

        $this->signedOut();

        $this->withUnencryptedCookie($this->recallerName(), $cookie)
            ->get(route('volunteer.home'))
            ->assertOk();
    }

    /**
     * D17: links are single-use, the cookie keeps the volunteer in for a
     * year. The guard is built by the app (AppServiceProvider), so it has to
     * take the length from config/auth.php itself.
     */
    public function test_the_remember_cookie_lasts_a_year()
    {
        $this->freezeTime();
        $response = $this->get('/v/'.Person::factory()->create()->createMagicLink());

        $cookie = collect($response->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === $this->recallerName());
        $this->assertSame(now()->addMinutes(60 * 24 * 365)->getTimestamp(), $cookie->getExpiresTime());
    }

    public function test_a_new_app_key_signs_the_volunteer_out()
    {
        $cookie = $this->rememberCookie(Person::factory()->create());

        $this->rotateKey(keepTheOldOne: false);

        $this->withUnencryptedCookie($this->recallerName(), $cookie)
            ->get(route('volunteer.home'))
            ->assertRedirect(route('magic-link.invalid'));
        $this->assertGuest();
    }

    public function test_the_old_key_in_previous_keys_keeps_the_volunteer_in()
    {
        $person = Person::factory()->create();
        $cookie = $this->rememberCookie($person);

        $this->rotateKey(keepTheOldOne: true);

        $this->withUnencryptedCookie($this->recallerName(), $cookie)
            ->get(route('volunteer.home'))
            ->assertOk();
        $this->assertAuthenticatedAs($person);
    }

    public function test_an_account_with_a_password_stays_in_too()
    {
        $person = Person::factory()->withPassword()->create();
        $cookie = $this->rememberCookieFromTheLogin($person);

        $this->rotateKey(keepTheOldOne: true);

        $this->withUnencryptedCookie($this->recallerName(), $cookie)
            ->get(route('volunteer.home'))
            ->assertOk();
        $this->assertAuthenticatedAs($person);
    }

    /**
     * What Laravel's check is for: a new password closes the remember
     * cookies, whichever key sealed them.
     */
    public function test_a_new_password_closes_a_cookie_sealed_with_the_old_key()
    {
        $person = Person::factory()->withPassword()->create();
        $cookie = $this->rememberCookieFromTheLogin($person);

        $this->rotateKey(keepTheOldOne: true);
        $person->forceFill(['password' => 'un-altra-password'])->save();

        $this->withUnencryptedCookie($this->recallerName(), $cookie)
            ->get(route('volunteer.home'))
            ->assertRedirect(route('magic-link.invalid'));
        $this->assertGuest();
    }

    /**
     * Laravel still takes the bare password hash in place of the HMAC, as
     * older cookies carried it. A volunteer has no password: an empty last
     * part matches nothing (Laravel itself throws on it, a 500).
     */
    public function test_a_cookie_without_the_hmac_does_not_open_a_volunteers_page()
    {
        $person = Person::factory()->create();
        $person->createMagicLink();
        $person->refresh();

        $this->withCookie($this->recallerName(), "{$person->id}|{$person->remember_token}|")
            ->get(route('volunteer.home'))
            ->assertRedirect(route('magic-link.invalid'));
        $this->assertGuest();
    }

    /**
     * PreviousKeysSessionGuard copies these two from Laravel 12.77: the
     * check of the remember cookie and the construction of the guard. When
     * an update changes them, this turns red: compare the new code with the
     * copy (app/Support/PreviousKeysSessionGuard.php and sessionGuard() in
     * AppServiceProvider), carry the change over, then update the hash.
     */
    #[DataProvider('copiedFromLaravel')]
    public function test_the_laravel_code_the_guard_copies_has_not_changed(string $class, string $method, string $hash)
    {
        $reflection = new ReflectionMethod($class, $method);
        $source = implode('', array_slice(
            file($reflection->getFileName()),
            $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1,
        ));

        $this->assertSame($hash, hash('sha256', $source), "Laravel changed {$class}::{$method}");
    }

    public static function copiedFromLaravel(): array
    {
        return [
            'the check of the cookie' => [SessionGuard::class, 'userFromRecaller', 'a34687429aef12e18f8799aa319f99628f565fadb3cc9d05422eef31ae1cc80b'],
            'the construction of the guard' => [AuthManager::class, 'createSessionDriver', '206f510509b6ffc8fa2fb24c708dc4a239b0f5ace9be21ac141445a513ce2928'],
        ];
    }

    /**
     * The remember cookie the magic link leaves, as the browser keeps it:
     * encrypted with the current key.
     */
    private function rememberCookie(Person $person): string
    {
        return $this->recallerFrom($this->get('/v/'.$person->createMagicLink()));
    }

    /** An account's, from the login with «Ricordami». */
    private function rememberCookieFromTheLogin(Person $person): string
    {
        return $this->recallerFrom($this->post('/login', [
            'email' => $person->email,
            'password' => 'password',
            'remember' => true,
        ])->assertSessionHasNoErrors());
    }

    private function recallerFrom(TestResponse $response): string
    {
        $cookie = collect($response->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === $this->recallerName());
        $this->assertNotNull($cookie, 'the response leaves a remember cookie');

        return $cookie->getValue();
    }

    private function rotateKey(bool $keepTheOldOne): void
    {
        $old = config('app.key');
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'app.previous_keys' => $keepTheOldOne ? [$old] : [],
        ]);
        $this->app->forgetInstance('encrypter');
        $this->signedOut();
    }

    /** A new request from the same phone: no session, only the cookie. */
    private function signedOut(): void
    {
        Auth::forgetGuards();
        $this->app['session']->driver()->flush();
    }

    private function recallerName(): string
    {
        return Auth::guard()->getRecallerName();
    }
}
