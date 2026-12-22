<?php
/** Python's ipaddress. Addresses are kept as bytes; the integer of an IPv6 address is a BigBits. */
namespace TsPy\ipaddress;

use TsPy as P;

class AddressValueError extends P\ValueError_ {}
class NetmaskValueError extends P\ValueError_ {}

/** An unsigned integer of 128 bits: what the bit operations on IPv6 addresses need, no more. */
final class BigBits implements \Countable
{
    public $b;

    public function __construct(string $b)
    {
        $this->b = $b;
    }

    public static function of($x): self
    {
        if ($x instanceof BigBits) {
            return $x;
        }
        if ($x < 0) {
            throw new P\ValueError_('negative value');
        }
        return new self(\str_repeat("\0", 8) . \pack('J', $x));
    }

    /** 1 << $n */
    public static function bit(int $n): self
    {
        $b = \str_repeat("\0", 16);
        $b[15 - ($n >> 3)] = \chr(1 << ($n & 7));
        return new self($b);
    }

    public function count(): int
    {
        return $this->b === \str_repeat("\0", 16) ? 0 : 1;
    }

    /** An int when it fits. */
    private static function small(string $b)
    {
        if (\substr($b, 0, 8) === "\0\0\0\0\0\0\0\0" && \ord($b[8]) < 128) {
            return \unpack('J', \substr($b, 8))[1];
        }
        return new self($b);
    }

    public function _shr(int $n)
    {
        $b = \str_repeat("\0", $n >> 3) . \substr($this->b, 0, 16 - ($n >> 3));
        $n &= 7;
        if ($n) {
            list(, $hi, $lo) = \unpack('J2', $b);
            $mask = \PHP_INT_MAX >> ($n - 1);
            $b = \pack('J2', ($hi >> $n) & $mask, (($lo >> $n) & $mask) | ($hi << (64 - $n)));
        }
        return self::small($b);
    }

    public function _and($o)
    {
        return self::small($this->b & self::of($o)->b);
    }

    public function _or($o)
    {
        return self::small($this->b | self::of($o)->b);
    }

    public function _eq($o): bool
    {
        return ($o instanceof BigBits || \is_int($o)) && self::of($o)->b === $this->b;
    }

    public function _cmp($o)
    {
        return \strcmp($this->b, self::of($o)->b) <=> 0;
    }

    public function _hash(): string
    {
        return 'bits' . $this->b;
    }
}

abstract class Address
{
    public $version;
    public $raw;

    public function __toInt()
    {
        return $this->version === 4 ? \unpack('N', $this->raw)[1] : new BigBits($this->raw);
    }

    /** Is it inside one of these networks ("10.0.0.0/8")? */
    protected function among(array $cidrs): bool
    {
        foreach ($cidrs as $c) {
            list($a, $n) = \explode('/', $c);
            if (masked($this->raw, (int)$n) === \inet_pton($a)) {
                return true;
            }
        }
        return false;
    }

    public function __str__(): string
    {
        return $this->text();
    }

    public function __get($name)
    {
        switch ($name) {
            case 'packed': return new P\PyBytes($this->raw);
            case 'compressed': return $this->text();
            case 'max_prefixlen': return \strlen($this->raw) * 8;
            case 'scope_id': case 'ipv4_mapped': case 'sixtofour': case 'teredo':
                if ($this->version === 6) {
                    return null;
                }
        }
        return P\missing_attr($this, $name);
    }

    public function _eq($o): bool
    {
        return $o instanceof Address && $o->raw === $this->raw;
    }

    public function _cmp($o)
    {
        return $o instanceof Address && $o->version === $this->version ? \strcmp($this->raw, $o->raw) <=> 0 : null;
    }

    public function _hash(): string
    {
        return 'ip' . $this->raw;
    }
}

function masked(string $raw, int $bits): string
{
    $n = \strlen($raw);
    $full = $bits >> 3;
    $mask = \str_repeat("\xff", $full) . ($bits & 7 ? \chr(0xff << (8 - ($bits & 7)) & 0xff) : '');
    return $raw & \str_pad($mask, $n, "\0");
}

final class IPv4Address extends Address
{
    public $version = 4;

    public function __construct($address)
    {
        if (\is_int($address)) {
            if ($address < 0 || $address > 0xffffffff) {
                throw new AddressValueError($address . ' (>= 2**32) is not permitted as an IPv4 address');
            }
            $this->raw = \pack('N', $address);
            return;
        }
        if ($address instanceof P\PyBytes) {
            $this->raw = $address->b;
            return;
        }
        $s = P\str_($address);
        if (!\preg_match('/^(?:0|[1-9]\d{0,2})(?:\.(?:0|[1-9]\d{0,2})){3}\z/', $s) || \max(\array_map('intval', \explode('.', $s))) > 255) {
            throw new AddressValueError('Expected 4 octets in ' . P\repr_($s));
        }
        $this->raw = \pack('C4', ...\array_map('intval', \explode('.', $s)));
    }

    public function text(): string
    {
        return \implode('.', \unpack('C4', $this->raw));
    }

    public function __get($name)
    {
        switch ($name) {
            case 'exploded': return $this->text();
            case 'is_loopback': return $this->raw[0] === "\x7f";
            case 'is_link_local': return \strncmp($this->raw, "\xa9\xfe", 2) === 0;
            case 'is_unspecified': return $this->raw === "\0\0\0\0";
            case 'is_multicast': return $this->among(['224.0.0.0/4']);
            case 'is_reserved': return $this->among(['240.0.0.0/4']);
            case 'is_private':
                return !$this->among(['192.0.0.9/32', '192.0.0.10/32']) && $this->among(['0.0.0.0/8', '10.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16',
                    '172.16.0.0/12', '192.0.0.0/24', '192.0.0.170/31', '192.0.2.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
                    '203.0.113.0/24', '240.0.0.0/4', '255.255.255.255/32']);
            case 'is_global':
                return !$this->among(['100.64.0.0/10']) && !$this->__get('is_private');
        }
        return parent::__get($name);
    }

    public function _repr(): string
    {
        return "IPv4Address('" . $this->text() . "')";
    }
}

final class IPv6Address extends Address
{
    public $version = 6;
    public $scope_id = null;

    public function __construct($address)
    {
        if ($address instanceof BigBits || \is_int($address)) {
            $this->raw = BigBits::of($address)->b;
            return;
        }
        if ($address instanceof P\PyBytes) {
            $this->raw = $address->b;
            return;
        }
        $s = P\str_($address);
        list($a, $scope) = \array_pad(\explode('%', $s, 2), 2, null);
        if ($scope === '' || ($scope !== null && \strpos($scope, '%') !== false)) {
            throw new AddressValueError('Invalid IPv6 address: ' . P\repr_($s));
        }
        $raw = \strpos($a, ':') === false || !\preg_match('/^[0-9a-fA-F:.]+\z/', $a) ? false : @\inet_pton($a);
        if ($raw === false || \strlen($raw) !== 16) {
            throw new AddressValueError('At least 3 parts expected in ' . P\repr_($s));
        }
        $this->raw = $raw;
        $this->scope_id = $scope;
    }

    /** Python's own way of writing it: no dotted IPv4 ending, unlike PHP's. */
    public function text(): string
    {
        $h = \array_map('dechex', \array_values(\unpack('n8', $this->raw)));
        $best = [0, 0];
        for ($i = 0; $i < 8; $i++) {
            for ($j = $i; $j < 8 && $h[$j] === '0'; $j++) {
                continue;
            }
            if ($j - $i > $best[1]) {
                $best = [$i, $j - $i];
            }
        }
        $s = $best[1] > 1 ? \implode(':', \array_slice($h, 0, $best[0])) . '::' . \implode(':', \array_slice($h, $best[0] + $best[1])) : \implode(':', $h);
        return $s . ($this->scope_id === null ? '' : '%' . $this->scope_id);
    }

    public function __get($name)
    {
        switch ($name) {
            case 'ipv4_mapped':
                return \substr($this->raw, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff" ? new IPv4Address(new P\PyBytes(\substr($this->raw, 12))) : null;
            case 'sixtofour':
                return \substr($this->raw, 0, 2) === "\x20\x02" ? new IPv4Address(new P\PyBytes(\substr($this->raw, 2, 4))) : null;
            case 'exploded': return \implode(':', \str_split(\bin2hex($this->raw), 4));
            case 'is_loopback': return $this->raw === \inet_pton('::1');
            case 'is_unspecified': return $this->raw === \str_repeat("\0", 16);
            case 'is_link_local': return $this->among(['fe80::/10']);
            case 'is_multicast': return $this->raw[0] === "\xff";
            case 'is_private':
                $v4 = $this->__get('ipv4_mapped');
                if ($v4 !== null) {
                    return $v4->is_private;
                }
                return !$this->among(['2001:1::1/128', '2001:1::2/128', '2001:3::/32', '2001:4:112::/48', '2001:20::/28', '2001:30::/28'])
                    && $this->among(['::1/128', '::/128', '::ffff:0:0/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32', '2002::/16',
                        '3fff::/20', 'fc00::/7', 'fe80::/10']);
            case 'is_global': return !$this->__get('is_private');
        }
        return parent::__get($name);
    }

    public function _repr(): string
    {
        return "IPv6Address('" . $this->text() . "')";
    }
}

abstract class Network
{
    public $version;
    public $network_address;
    public $prefixlen;

    public function __construct($address, $strict = true)
    {
        $class = $this->version === 4 ? IPv4Address::class : IPv6Address::class;
        $max = $this->version === 4 ? 32 : 128;
        if ($address instanceof P\PyTuple) {
            list($a, $n) = P\unpack($address, 2);
        } else {
            list($a, $n) = \array_pad(\explode('/', P\str_($address), 2), 2, $max);
        }
        $ip = new $class($a);
        if (!\is_int($n)) {
            if (\ctype_digit($n) && \strlen($n) < 4) {
                $n = (int)$n;
            } else {                                            // 255.255.0.0, or a wildcard mask
                $m = $this->version === 4 ? @\ip2long($n) : false;
                $bits = $m === false ? '' : \str_pad(\decbin($m), 32, '0', \STR_PAD_LEFT);
                if (\preg_match('/^1*0*\z/', $bits) && $bits !== '') {
                    $n = \substr_count($bits, '1');
                } elseif ($bits !== '' && \preg_match('/^0*1*\z/', $bits)) {
                    $n = \substr_count($bits, '0');
                } else {
                    throw new NetmaskValueError(P\repr_($n) . ' is not a valid netmask');
                }
            }
        }
        if ($n < 0 || $n > $max) {
            throw new NetmaskValueError($n . ' is not a valid netmask');
        }
        $raw = masked($ip->raw, $n);
        if ($strict && $raw !== $ip->raw) {
            throw new P\ValueError_(P\str_($address) . ' has host bits set');
        }
        $this->network_address = new $class(new P\PyBytes($raw));
        $this->prefixlen = $n;
    }

    public function __contains__($ip): bool
    {
        return $ip->version === $this->version && masked($ip->raw, $this->prefixlen) === $this->network_address->raw;
    }

    public function __get($name)
    {
        $class = \get_class($this->network_address);
        $size = \strlen($this->network_address->raw);
        switch ($name) {
            case 'netmask': return new $class(new P\PyBytes(masked(\str_repeat("\xff", $size), $this->prefixlen)));
            case 'broadcast_address':
                return new $class(new P\PyBytes($this->network_address->raw | ~masked(\str_repeat("\xff", $size), $this->prefixlen)));
        }
        return P\missing_attr($this, $name);
    }

    public function __str__(): string
    {
        return $this->network_address->text() . '/' . $this->prefixlen;
    }

    public function _repr(): string
    {
        return 'IPv' . $this->version . "Network('" . $this->__str__() . "')";
    }

    public function _eq($o): bool
    {
        return $o instanceof Network && $o->__str__() === $this->__str__();
    }

    public function _hash(): string
    {
        return 'net' . $this->__str__();
    }
}

final class IPv4Network extends Network
{
    public $version = 4;
}

final class IPv6Network extends Network
{
    public $version = 6;
}

abstract class _BaseAddress {}

function ip_address($address)
{
    if (\is_int($address) && $address <= 0xffffffff) {
        return new IPv4Address($address);
    }
    foreach ([IPv4Address::class, IPv6Address::class] as $c) {
        try {
            return new $c($address);
        } catch (AddressValueError $e) {
            continue;
        }
    }
    throw new P\ValueError_(P\repr_($address) . ' does not appear to be an IPv4 or IPv6 address');
}

function ip_network($address, $strict = true)
{
    foreach ([IPv4Network::class, IPv6Network::class] as $c) {
        try {
            return new $c($address, $strict);
        } catch (AddressValueError $e) {
            continue;
        } catch (NetmaskValueError $e) {
            continue;
        }
    }
    throw new P\ValueError_(P\repr_($address) . ' does not appear to be an IPv4 or IPv6 network');
}
