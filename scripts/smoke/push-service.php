<?php

/*
 * A stand-in for a browser's push service (FCM, APNs, Mozilla), for
 * scripts/smoke/move.sh, run with `php -S`. Like the real ones, it accepts
 * a push only if it is signed with the VAPID key the subscription was made
 * with (EXPECTED_VAPID_KEY): a server with a regenerated pair is refused
 * with 403, and every phone subscribed before has to subscribe again.
 *
 * It logs one line per push on stderr, "push: accepted" or
 * "push: rejected (why)". The payload is encrypted for the browser and is
 * not read.
 */

function base64url_decode(string $value): string
{
    return (string) base64_decode(strtr($value, '-_', '+/'));
}

function answer(int $status, string $line): never
{
    file_put_contents('php://stderr', "push: {$line}\n");
    http_response_code($status);
    exit;
}

// An ECDSA signature as JWT carries it (r and s, 32 bytes each) in the DER
// form OpenSSL verifies.
function der_signature(string $raw): string
{
    $integer = function (string $bytes): string {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || ord($bytes[0]) > 0x7F) {
            $bytes = "\0".$bytes;
        }

        return "\x02".chr(strlen($bytes)).$bytes;
    };
    $sequence = $integer(substr($raw, 0, 32)).$integer(substr($raw, 32, 32));

    return "\x30".chr(strlen($sequence)).$sequence;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    exit('push service stand-in');
}

// aes128gcm, the encoding the app subscribes with: "vapid t=<JWT>, k=<key>".
$header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (! preg_match('/^vapid t=([\w-]+\.[\w-]+\.[\w-]+), k=([\w-]+)$/', $header, $match)) {
    answer(401, 'rejected (no VAPID authorization)');
}
[, $jwt, $key] = $match;

if (base64url_decode($key) !== base64url_decode((string) getenv('EXPECTED_VAPID_KEY'))) {
    answer(403, 'rejected (signed with another VAPID key than the subscription)');
}

[$head, $claims, $signature] = explode('.', $jwt);
$pem = "-----BEGIN PUBLIC KEY-----\n"
    .chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').base64url_decode($key)), 64, "\n")
    ."-----END PUBLIC KEY-----\n";
if (openssl_verify("{$head}.{$claims}", der_signature(base64url_decode($signature)), $pem, OPENSSL_ALGO_SHA256) !== 1) {
    answer(403, 'rejected (the signature does not verify with the key)');
}

// The audience is the endpoint's origin, without the port: the real
// services listen on 443.
$payload = json_decode(base64url_decode($claims), true);
if (($payload['aud'] ?? null) !== 'http://'.parse_url('http://'.$_SERVER['HTTP_HOST'], PHP_URL_HOST)) {
    answer(403, 'rejected (the audience is not this service)');
}
if (($payload['exp'] ?? 0) < time()) {
    answer(403, 'rejected (expired)');
}

answer(201, 'accepted');
