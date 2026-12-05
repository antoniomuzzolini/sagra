{{--
    The plain-text twin of html/message.blade.php, with the footer in Italian.
    When upgrading Laravel, compare with
    Illuminate/Mail/resources/views/text/message.blade.php.
--}}
<x-mail::layout>
    {{-- Header --}}
    <x-slot:header>
        <x-mail::header :url="config('app.url')">
            {{ config('app.name') }}
        </x-mail::header>
    </x-slot:header>

    {{-- Body --}}
    {{ $slot }}

    {{-- Subcopy --}}
    @isset($subcopy)
        <x-slot:subcopy>
            <x-mail::subcopy>
                {{ $subcopy }}
            </x-mail::subcopy>
        </x-slot:subcopy>
    @endisset

    {{-- Footer --}}
    <x-slot:footer>
        <x-mail::footer>
            © {{ date('Y') }} {{ config('app.name') }}. Tutti i diritti riservati.
        </x-mail::footer>
    </x-slot:footer>
</x-mail::layout>
