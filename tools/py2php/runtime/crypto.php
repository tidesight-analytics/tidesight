<?php
/** hashlib, hmac, secrets, base64 and random. */
namespace TsPy\hashlib;

use TsPy as P;

final class Hash
{
    public $name;
    private $h;

    public function __construct(string $name, $data, $h = null)
    {
        $this->name = $name;
        $this->h = $h ?? \hash_init($name);
        if ($data !== null) {
            $this->update($data);
        }
    }

    public function update($data): void
    {
        if (!($data instanceof P\PyBytes)) {
            throw new P\TypeError_('Strings must be encoded before hashing');
        }
        \hash_update($this->h, $data->b);
    }

    public function digest()
    {
        return new P\PyBytes(\hash_final(\hash_copy($this->h), true));
    }

    public function hexdigest(): string
    {
        return \hash_final(\hash_copy($this->h));
    }

    public function copy()
    {
        return new Hash($this->name, null, \hash_copy($this->h));
    }
}

function sha256($data = null)
{
    return new Hash('sha256', $data);
}

function sha1($data = null)
{
    return new Hash('sha1', $data);
}

function md5($data = null)
{
    return new Hash('md5', $data);
}

function sha512($data = null)
{
    return new Hash('sha512', $data);
}

function pbkdf2_hmac($hash_name, $password, $salt, $iterations, $dklen = null)
{
    if ($iterations < 1) {
        throw new P\ValueError_('iteration value must be great than 0.');
    }
    return new P\PyBytes(\hash_pbkdf2($hash_name, $password->b, $salt->b, $iterations, $dklen ?? 0, true));
}

namespace TsPy\hmac;

use TsPy as P;

function new_($key, $msg = null, $digestmod = '')
{
    $name = \is_string($digestmod) ? \substr(\strrchr('\\' . $digestmod, '\\'), 1) : P\str_($digestmod);
    return new \TsPy\hashlib\Hash($name, $msg, \hash_init($name, \HASH_HMAC, $key->b));
}

function compare_digest($a, $b): bool
{
    if (\is_string($a) !== \is_string($b)) {
        throw new P\TypeError_('unsupported operand types(s) or combination of types');
    }
    return \hash_equals(P\plain($a), P\plain($b));
}

namespace TsPy\secrets;

use TsPy as P;

function token_bytes($nbytes = 32)
{
    return new P\PyBytes(\random_bytes($nbytes ?? 32));
}

function token_hex($nbytes = 32): string
{
    return \bin2hex(\random_bytes($nbytes ?? 32));
}

function token_urlsafe($nbytes = 32): string
{
    return \rtrim(\strtr(\base64_encode(\random_bytes($nbytes ?? 32)), '+/', '-_'), '=');
}

function choice($seq)
{
    return P\idx($seq, \random_int(0, P\len_($seq) - 1));
}

function randbelow($n): int
{
    return \random_int(0, $n - 1);
}

function compare_digest($a, $b): bool
{
    return \TsPy\hmac\compare_digest($a, $b);
}

namespace TsPy\base64;

use TsPy as P;

class Error extends P\ValueError_ {}

function b64encode($s)
{
    return new P\PyBytes(\base64_encode($s->b));
}

function b64decode($s, $altchars = null, $validate = false)
{
    $x = P\plain($s);
    if ($validate && !\preg_match('~^[A-Za-z0-9+/]*={0,2}\z~', $x)) {
        throw new Error('Non-base64 digit found');
    }
    // As Python: other characters are skipped, and what follows complete padding is ignored.
    $x = \preg_replace('~[^A-Za-z0-9+/=]~', '', $x);
    if (\preg_match('~^((?:[A-Za-z0-9+/]{4})*)([A-Za-z0-9+/]{2}==|[A-Za-z0-9+/]{3}=)~', $x, $m)) {
        $x = $m[0];
    }
    $data = \rtrim($x, '=');
    if (\strlen($data) % 4 === 1) {
        throw new Error('Invalid base64-encoded string: number of data characters cannot be 1 more than a multiple of 4');
    }
    if (\strlen($data) % 4 !== 0 && \strlen($x) % 4 !== 0) {
        throw new Error('Incorrect padding');
    }
    return new P\PyBytes((string)\base64_decode($data));
}

function urlsafe_b64encode($s)
{
    return new P\PyBytes(\strtr(\base64_encode($s->b), '+/', '-_'));
}

function urlsafe_b64decode($s)
{
    return b64decode(\strtr(P\plain($s), '-_', '+/'));
}

namespace TsPy\random;

use TsPy as P;

function random(): float
{
    return \random_int(0, 9007199254740991) / 9007199254740992;
}

function randint($a, $b): int
{
    return \random_int($a, $b);
}

function uniform($a, $b): float
{
    return $a + ($b - $a) * random();
}

function choice($seq)
{
    return \TsPy\secrets\choice($seq);
}

/** Repeatable, not Python's own sequence. */
final class Random
{
    public function __construct($seed = null)
    {
        \mt_srand($seed ?? \random_int(0, \PHP_INT_MAX >> 1));
    }

    public function random(): float
    {
        return \mt_rand() / (\mt_getrandmax() + 1);
    }

    public function randint($a, $b): int
    {
        return \mt_rand($a, $b);
    }

    public function randrange($a, $b = null): int
    {
        return $b === null ? \mt_rand(0, $a - 1) : \mt_rand($a, $b - 1);
    }

    public function choice($seq)
    {
        return P\idx($seq, \mt_rand(0, P\len_($seq) - 1));
    }

    public function getrandbits($k)
    {
        $b = '';
        for ($i = 0; $i < 16; $i++) {
            $b .= \chr(\mt_rand(0, 255));
        }
        P\std('ipaddress');
        return P\shr(new \TsPy\ipaddress\BigBits($b), 128 - $k);
    }
}
