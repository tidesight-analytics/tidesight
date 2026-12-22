<?php
/** rs256.py on PHP's OpenSSL: the RS256 signature Google's service accounts ask for. */
namespace Tidesight\rs256;

use TsPy as P;

P\std('json');

class KeyFormatError extends P\ValueError_ {}

final class RsaKey
{
    public $pem;

    public function __construct(string $pem)
    {
        $this->pem = $pem;
    }
}

function load_private_key($pem)
{
    if (!\is_string($pem)) {
        throw new KeyFormatError('the private key is not a text');
    }
    if (!\function_exists('openssl_sign')) {
        throw new KeyFormatError("PHP's OpenSSL extension is missing on this host");
    }
    $pem = \str_replace('\\n', "\n", $pem);
    if (!\preg_match('/-----BEGIN (RSA )?PRIVATE KEY-----.+-----END (RSA )?PRIVATE KEY-----/s', $pem, $m)) {
        throw new KeyFormatError('no PEM private key found');
    }
    $key = @\openssl_pkey_get_private($m[0]);
    if ($key === false) {
        throw new KeyFormatError('not a PKCS#8 private key');
    }
    $d = \openssl_pkey_get_details($key);
    if (($d['type'] ?? -1) !== \OPENSSL_KEYTYPE_RSA) {
        throw new KeyFormatError('not an RSA key');
    }
    if ($d['bits'] < 1024) {
        throw new KeyFormatError('the RSA key is inconsistent or too short');
    }
    return new RsaKey($m[0]);
}

function sign($key, $message)
{
    $s = '';
    if (!@\openssl_sign($message->b, $s, \openssl_pkey_get_private($key->pem), \OPENSSL_ALGO_SHA256)) {
        throw new KeyFormatError("the RSA key's numbers do not match each other");
    }
    return new P\PyBytes($s);
}

function b64url($data): string
{
    return \rtrim(\strtr(\base64_encode($data->b), '+/', '-_'), '=');
}

function jwt($key, $claims, $header): string
{
    $head = P\dict_($header, ['alg' => 'RS256', 'typ' => 'JWT']);
    $compact = new P\PyTuple([',', ':']);
    $text = b64url(P\str_encode(\TsPy\json\dumps($head, false, true, true, true, null, null, $compact))) . '.'
        . b64url(P\str_encode(\TsPy\json\dumps($claims, false, true, true, true, null, null, $compact)));
    return $text . '.' . b64url(sign($key, P\str_encode($text, 'ascii')));
}
