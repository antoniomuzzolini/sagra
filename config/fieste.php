<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Public sign-up of new associations
    |--------------------------------------------------------------------------
    |
    | Off by default (D22): during the pilot, associations are let in by
    | invitation. A fresh install with no association yet stays open anyway,
    | so its first organizer can register (see App\Support\Registration).
    |
    */

    'registration_enabled' => (bool) env('REGISTRATION_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Error alerts
    |--------------------------------------------------------------------------
    |
    | Every error Laravel reports is also mailed to this address, at most once
    | an hour for the same error (same class, file and line). Unset: errors
    | are only logged. The throttle lives in its own cache store, the local
    | files by default, so it works while the database is down and never
    | writes inside a transaction. See App\Support\ExceptionAlerts.
    |
    */

    'alerts' => [
        'email' => env('ALERT_EMAIL'),
        'throttle_minutes' => 60,
        'throttle_store' => env('ALERT_THROTTLE_STORE', 'file'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Health endpoint
    |--------------------------------------------------------------------------
    |
    | /health answers only with this token (in the query string or as a
    | Bearer token), for an external monitor. Unset: /health answers 404.
    |
    */

    'health' => [
        'token' => env('HEALTH_TOKEN'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Fieste SaaS
    |--------------------------------------------------------------------------
    |
    | On: this instance is Fieste SaaS, and every association accepts its
    | terms and the data processing agreement (art. 28 GDPR) before using
    | it. Off, the default: a self-hosted instance, whose operator is the
    | controller and signs nothing with Fieste. See App\Support\Legal.
    |
    */

    'legal' => [
        'saas' => (bool) env('LEGAL_SAAS', false),
    ],

];
