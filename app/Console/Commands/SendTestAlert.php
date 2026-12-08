<?php

namespace App\Console\Commands;

use App\Exceptions\TestAlert;
use App\Support\ExceptionAlerts;
use Illuminate\Console\Command;
use Throwable;

/**
 * Mails a test alert to ALERT_EMAIL, unthrottled, to check that error
 * alerts arrive: no debug route needed.
 */
class SendTestAlert extends Command
{
    protected $signature = 'fieste:test-alert';

    protected $description = 'Mail a test error alert to ALERT_EMAIL';

    public function handle(ExceptionAlerts $alerts): int
    {
        $address = config('fieste.alerts.email');

        if (blank($address)) {
            $this->error('ALERT_EMAIL is not set: errors are only logged.');

            return self::FAILURE;
        }

        $mailer = config('mail.default');
        if (in_array($mailer, ['log', 'array'], true)) {
            $this->warn("MAIL_MAILER is {$mailer}: the alert goes to the log, not to an inbox.");
        }

        try {
            $alerts->send(new TestAlert('A test alert from fieste:test-alert: if you read this, error alerts reach you.'));
        } catch (Throwable $e) {
            $this->error("The alert could not be sent to {$address}: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Test alert sent to {$address}.");

        return self::SUCCESS;
    }
}
