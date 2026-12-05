{{--
    Laravel's notification template (vendor:publish --tag=laravel-notifications),
    with the words it adds around each notification written in Italian, like
    the notifications themselves, and the salutation's line breaks kept.
    Volunteers read these emails on a phone, so the line under the button
    says to tap the link. When upgrading Laravel,
    compare with Illuminate/Notifications/resources/views/email.blade.php.
--}}
<x-mail::message>
{{-- Greeting --}}
@if (! empty($greeting))
# {{ $greeting }}
@else
@if ($level === 'error')
# Ops!
@else
# Ciao!
@endif
@endif

{{-- Intro Lines --}}
@foreach ($introLines as $line)
{{ $line }}

@endforeach

{{-- Action Button --}}
@isset($actionText)
<?php
    $color = match ($level) {
        'success', 'error' => $level,
        default => 'primary',
    };
?>
<x-mail::button :url="$actionUrl" :color="$color">
{{ $actionText }}
</x-mail::button>
@endisset

{{-- Outro Lines --}}
@foreach ($outroLines as $line)
{{ $line }}

@endforeach

{{-- Salutation: each line on its own ("A presto,\n{association}"). In
     Markdown a lone newline is a space, so break it explicitly; the text
     part strips the tag and keeps the newline. --}}
@if (! empty($salutation))
{!! nl2br(e($salutation), false) !!}
@else
A presto,<br>
{{ config('app.name') }}
@endif

{{-- Subcopy --}}
@isset($actionText)
<x-slot:subcopy>
Se il pulsante «{{ $actionText }}» non funziona, tocca questo link oppure copialo e incollalo nel browser: <span class="break-all">[{{ $displayableActionUrl }}]({{ $actionUrl }})</span>
</x-slot:subcopy>
@endisset
</x-mail::message>
