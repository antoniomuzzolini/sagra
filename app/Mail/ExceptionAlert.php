<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;
use Throwable;

/**
 * An error, for the technical address. Sent at once, not queued: the queue
 * may be what broke.
 */
class ExceptionAlert extends Mailable
{
    public function __construct(
        public readonly Throwable $exception,
        public readonly string $where,
    ) {}

    public function envelope(): Envelope
    {
        $message = Str::limit(Str::squish($this->exception->getMessage()), 100);

        return new Envelope(
            subject: '['.config('app.name').' '.app()->environment().'] '.class_basename($this->exception).($message !== '' ? ": {$message}" : ''),
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'mail.exception-alert',
            with: [
                'class' => $this->exception::class,
                'messageText' => Str::limit($this->exception->getMessage(), 2000),
                'location' => $this->exception->getFile().':'.$this->exception->getLine(),
                'trace' => collect(explode("\n", $this->exception->getTraceAsString()))->take(20)->implode("\n"),
                'at' => now()->toIso8601String(),
                'url' => config('app.url'),
                'throttleMinutes' => config('fieste.alerts.throttle_minutes'),
            ],
        );
    }
}
