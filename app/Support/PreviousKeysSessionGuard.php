<?php

namespace App\Support;

use Illuminate\Auth\Recaller;
use Illuminate\Auth\SessionGuard;

/**
 * Laravel's session guard, with the remember cookie honoring
 * APP_PREVIOUS_KEYS (DEPLOY.md, "Moving to a new server").
 *
 * The cookie's last part is an HMAC of the person's password hash, keyed
 * with APP_KEY. Since Laravel 12.6x it must match before the cookie signs
 * anyone in, and only the current key counts. Cookie decryption already
 * tries the previous keys: without this, a new APP_KEY would sign every
 * volunteer out even with the old one in APP_PREVIOUS_KEYS. Worse, for a
 * volunteer, who has no password, Laravel's fallback comparison gets a null
 * and throws: a 500 on every page instead of the login.
 *
 * A new password still closes the cookie, whichever key sealed it: that is
 * what Laravel's check is for.
 */
class PreviousKeysSessionGuard extends SessionGuard
{
    /** @var list<string> */
    private array $previousHashKeys = [];

    /**
     * @param  list<string>  $keys  APP_PREVIOUS_KEYS, as written in config
     *                              (the HMAC is keyed with the raw string)
     */
    public function setPreviousHashKeys(array $keys): void
    {
        $this->previousHashKeys = array_values(array_filter($keys));
    }

    /**
     * Laravel 12.77's, but for the previous keys and a missing password.
     *
     * @param  Recaller  $recaller
     * @return mixed
     */
    protected function userFromRecaller($recaller)
    {
        if (! $recaller->valid() || $this->recallAttempted) {
            return null;
        }

        $this->recallAttempted = true;

        $this->viaRemember = ! is_null($user = $this->provider->retrieveByToken(
            $recaller->id(), $recaller->token()
        ));

        if (! $this->viaRemember) {
            return null;
        }

        $password = (string) $user->getAuthPassword();
        $hash = $recaller->hash();

        if (hash_equals($this->hashPasswordForCookie($password), $hash)) {
            return $user;
        }

        foreach ($this->previousHashKeys as $key) {
            if (hash_equals(hash_hmac('sha256', $password, $key), $hash)) {
                return $user;
            }
        }

        // Laravel also takes the bare password hash, as cookies carried it
        // before the HMAC; a person without a password has none to match.
        return $password !== '' && hash_equals($password, $hash) ? $user : null;
    }
}
