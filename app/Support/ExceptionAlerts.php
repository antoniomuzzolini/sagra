<?php

namespace App\Support;

use App\Mail\ExceptionAlert;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Mails the errors Laravel reports to the technical address
 * (`ALERT_EMAIL`), at most once an hour for the same error: an incident
 * that fails every request sends one mail, not thousands. Unset, errors are
 * only logged, as before.
 *
 * @see docs/review/03-roadmap.md step 3.1
 */
final class ExceptionAlerts
{
    /**
     * Throttled, and never failing: called by the exception handler, it
     * must not break the response nor report its own failure in a loop.
     * The log keeps both errors.
     */
    public function report(Throwable $e): void
    {
        if (blank(config('fieste.alerts.email'))) {
            return;
        }

        try {
            $first = Cache::store(config('fieste.alerts.throttle_store'))->add(
                'fieste:alert:'.self::fingerprint($e),
                true,
                now()->addMinutes(config('fieste.alerts.throttle_minutes')),
            );

            if ($first) {
                $this->send($e);
            }
        } catch (Throwable $failure) {
            Log::warning('The error alert could not be sent: '.$failure->getMessage());
        }
    }

    /**
     * Mail the alert now, unthrottled. Throws if the mail can't be sent.
     */
    public function send(Throwable $e): void
    {
        Mail::to(config('fieste.alerts.email'))->send(new ExceptionAlert($e, self::where()));
    }

    /**
     * The same error: the same class thrown from the same line. The message
     * stays out, as it often carries ids.
     */
    public static function fingerprint(Throwable $e): string
    {
        return sha1($e::class.'|'.$e->getFile().'|'.$e->getLine());
    }

    /**
     * Where it happened: the route's pattern, never the URL, as magic links,
     * invites and password resets carry their token in it.
     */
    private static function where(): string
    {
        $request = request();

        if ($route = $request->route()) {
            return $request->method().' /'.ltrim($route->uri(), '/')
                .(auth()->hasUser() ? ' · person #'.auth()->id() : '');
        }

        return app()->runningInConsole()
            ? 'artisan '.($_SERVER['argv'][1] ?? '')
            : $request->method().' (no route)';
    }
}
