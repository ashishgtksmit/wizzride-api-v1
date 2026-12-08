<?php
// Self-check: the ES256 (APNs) and RS256 (Firebase) tokens verify with their public keys.  php calls-v1/tests/jwt_test.php
declare(strict_types=1);
require __DIR__ . '/../src/Calls.php';

function b64d(string $s): string { return base64_decode(strtr($s, '-_', '+/')); }
function der_int(string $b): string { $b = ltrim($b, "\0"); if (ord($b[0]) > 127) { $b = "\0$b"; } return "\x02" . chr(strlen($b)) . $b; }

foreach (range(1, 50) as $i) { // many keys: catches short r/s values
    $ec = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    openssl_pkey_export($ec, $pem);
    [$h, $c, $s] = explode('.', app_jwt(['alg' => 'ES256', 'kid' => 'K'], ['iss' => 'T', 'iat' => 1], $pem, 'ES256'));
    $raw = b64d($s);
    assert(strlen($raw) === 64) || exit("FAIL: ES256 signature length\n");
    $seq = der_int(substr($raw, 0, 32)) . der_int(substr($raw, 32));
    openssl_verify("$h.$c", "\x30" . chr(strlen($seq)) . $seq, openssl_pkey_get_details($ec)['key'], OPENSSL_ALGO_SHA256) === 1 || exit("FAIL: ES256 verify\n");
}
$rsa = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($rsa, $pem);
[$h, $c, $s] = explode('.', app_jwt(['alg' => 'RS256'], ['iss' => 'x'], $pem, 'RS256'));
openssl_verify("$h.$c", b64d($s), openssl_pkey_get_details($rsa)['key'], OPENSSL_ALGO_SHA256) === 1 || exit("FAIL: RS256 verify\n");
echo "jwt test: all checks passed\n";
