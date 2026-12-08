{!! $class !!}: {!! $messageText !!}

Where: {!! $where !!}
At: {!! $at !!}
App: {!! $url !!} ({!! app()->environment() !!})
Thrown at: {!! $location !!}

{!! $trace !!}

The same error is mailed at most once every {!! $throttleMinutes !!} minutes; the log has every occurrence.
