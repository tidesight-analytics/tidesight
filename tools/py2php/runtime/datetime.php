<?php
/** Python's datetime, zoneinfo, time and calendar, for the calls Tidesight makes. Proleptic Gregorian calendar, as Python's. */
namespace TsPy\datetime;

use TsPy as P;

/** Days since 1970-01-01, and back. */
function to_days(int $y, int $m, int $d): int
{
    $y -= $m <= 2 ? 1 : 0;
    $era = \intdiv($y >= 0 ? $y : $y - 399, 400);
    $yoe = $y - $era * 400;
    $doy = \intdiv(153 * ($m + ($m > 2 ? -3 : 9)) + 2, 5) + $d - 1;
    return $era * 146097 + $yoe * 365 + \intdiv($yoe, 4) - \intdiv($yoe, 100) + $doy - 719468;
}

function from_days(int $z): array
{
    $z += 719468;
    $era = \intdiv($z >= 0 ? $z : $z - 146096, 146097);
    $doe = $z - $era * 146097;
    $yoe = \intdiv($doe - \intdiv($doe, 1460) + \intdiv($doe, 36524) - \intdiv($doe, 146096), 365);
    $doy = $doe - (365 * $yoe + \intdiv($yoe, 4) - \intdiv($yoe, 100));
    $mp = \intdiv(5 * $doy + 2, 153);
    $m = $mp < 10 ? $mp + 3 : $mp - 9;
    return [$yoe + $era * 400 + ($m <= 2 ? 1 : 0), $m, $doy - \intdiv(153 * $mp + 2, 5) + 1];
}

function month_days(int $y, int $m): int
{
    return $m === 2 ? (($y % 4 === 0 && $y % 100 !== 0) || $y % 400 === 0 ? 29 : 28) : ($m === 4 || $m === 6 || $m === 9 || $m === 11 ? 30 : 31);
}

function check_date($y, $m, $d): void
{
    if ($y < 1 || $y > 9999) {
        throw new P\ValueError_('year ' . P\str_($y) . ' is out of range');
    }
    if ($m < 1 || $m > 12) {
        throw new P\ValueError_('month must be in 1..12');
    }
    if ($d < 1 || $d > month_days($y, $m)) {
        throw new P\ValueError_('day is out of range for month');
    }
}

final class timedelta
{
    public $us;       // microseconds

    public function __construct($days = 0, $seconds = 0, $microseconds = 0, $milliseconds = 0, $minutes = 0, $hours = 0, $weeks = 0)
    {
        $s = ($days + $weeks * 7) * 86400 + $hours * 3600 + $minutes * 60 + $seconds;
        $us = $milliseconds * 1000 + $microseconds;
        $whole = \is_int($s) ? $s : (int)\floor($s);
        $this->us = $whole * 1000000 + P\round_(($s - $whole) * 1000000 + $us);
        if (\abs($this->us) > 999999999 * 86400 * 1000000.0) {
            throw new P\OverflowError_('days out of range');
        }
    }

    public static function us(int $us): self
    {
        $t = new self();
        $t->us = $us;
        return $t;
    }

    public function __get($name)
    {
        $days = P\floordiv($this->us, 86400000000);
        $rest = $this->us - $days * 86400000000;
        switch ($name) {
            case 'days': return $days;
            case 'seconds': return \intdiv($rest, 1000000);
            case 'microseconds': return $rest % 1000000;
        }
        return P\missing_attr($this, $name);
    }

    public function total_seconds(): float
    {
        return $this->us / 1000000;
    }

    public function _add($o)
    {
        return $o instanceof timedelta ? self::us($this->us + $o->us) : $o->_add($this);
    }

    public function _sub($o)
    {
        return self::us($this->us - $o->us);
    }

    public function _mul($k)
    {
        return self::us((int)P\round_($this->us * $k));
    }

    public function _div($o)
    {
        return $o instanceof timedelta ? $this->us / $o->us : self::us((int)P\round_($this->us / $o));
    }

    public function _floordiv($o)
    {
        return $o instanceof timedelta ? P\floordiv($this->us, $o->us) : self::us(P\floordiv($this->us, $o));
    }

    public function _abs()
    {
        return self::us(\abs($this->us));
    }

    public function _eq($o): bool
    {
        return $o instanceof timedelta && $o->us === $this->us;
    }

    public function _cmp($o)
    {
        return $o instanceof timedelta ? $this->us <=> $o->us : null;
    }

    public function _hash(): string
    {
        return 'td' . $this->us;
    }
}

abstract class tzinfo
{
    /** Seconds east of UTC at a local time given in seconds since the epoch; $fold picks the second of two. */
    abstract public function _offset(int $local, int $fold = 0): int;

    /** Seconds east of UTC at a UTC time. */
    abstract public function _offset_utc(int $utc): int;

    abstract public function _name(int $local): string;

    public function utcoffset($dt)
    {
        return new timedelta(0, $this->_offset($dt === null ? 0 : $dt->_local(), $dt === null ? 0 : $dt->fold));
    }
}

final class timezone extends tzinfo
{
    public static $utc;
    private $s;
    private $name;

    public function __construct($offset, $name = null)
    {
        $this->s = \intdiv($offset->us, 1000000);
        if (\abs($this->s) >= 86400) {
            throw new P\ValueError_('offset must be a timedelta strictly between -timedelta(hours=24) and timedelta(hours=24).');
        }
        $this->name = $name;
    }

    public function _offset(int $local, int $fold = 0): int
    {
        return $this->s;
    }

    public function _offset_utc(int $utc): int
    {
        return $this->s;
    }

    public function _name(int $local): string
    {
        return $this->name ?? ($this->s === 0 ? 'UTC' : 'UTC' . offset_text($this->s, ':'));
    }

    public function _eq($o): bool
    {
        return $o instanceof timezone && $o->s === $this->s;
    }

    public function _repr(): string
    {
        return $this->s === 0 ? 'datetime.timezone.utc' : 'datetime.timezone(' . offset_text($this->s, ':') . ')';
    }

    public function __str__(): string
    {
        return $this->_name(0);
    }
}

function offset_text(int $s, string $sep): string
{
    $a = \abs($s);
    return ($s < 0 ? '-' : '+') . \sprintf('%02d%s%02d', \intdiv($a, 3600), $sep, \intdiv($a % 3600, 60)) . ($a % 60 ? \sprintf('%s%02d', $sep, $a % 60) : '');
}

class date
{
    public $year;
    public $month;
    public $day;

    public function __construct($year, $month, $day)
    {
        check_date($year, $month, $day);
        $this->year = $year;
        $this->month = $month;
        $this->day = $day;
    }

    public static function _of_days(int $n)
    {
        list($y, $m, $d) = from_days($n);
        if ($y < 1 || $y > 9999) {
            throw new P\OverflowError_('date value out of range');
        }
        return new date($y, $m, $d);
    }

    public static function fromisoformat($s)
    {
        if (!\is_string($s) || !\preg_match('/^(\d{4})-(\d\d)-(\d\d)\z/', $s, $m)) {
            throw new P\ValueError_('Invalid isoformat string: ' . P\repr_($s));
        }
        return new date((int)$m[1], (int)$m[2], (int)$m[3]);
    }

    public static function today()
    {
        return datetime::now()->date();
    }

    public static function fromtimestamp($ts)
    {
        return datetime::fromtimestamp($ts)->date();
    }

    public function _days(): int
    {
        return to_days($this->year, $this->month, $this->day);
    }

    public function toordinal(): int
    {
        return $this->_days() + 719163;
    }

    public function weekday(): int
    {
        return P\mod($this->_days() + 3, 7);
    }

    public function isoweekday(): int
    {
        return $this->weekday() + 1;
    }

    public function isoformat(): string
    {
        return \sprintf('%04d-%02d-%02d', $this->year, $this->month, $this->day);
    }

    public function __str__(): string
    {
        return $this->isoformat();
    }

    public function _repr(): string
    {
        return 'datetime.date(' . $this->year . ', ' . $this->month . ', ' . $this->day . ')';
    }

    public function strftime($format): string
    {
        return format_time($format, $this->_days() * 86400, null, 0);
    }

    public function __format__($spec): string
    {
        return $this->strftime($spec);
    }

    public function replace($year = null, $month = null, $day = null)
    {
        return new date($year ?? $this->year, $month ?? $this->month, $day ?? $this->day);
    }

    public function timetuple()
    {
        return \TsPy\time\tuple_of($this->_days() * 86400);
    }

    public function _add($o)
    {
        return self::_of_days($this->_days() + P\floordiv($o->us, 86400000000));
    }

    public function _sub($o)
    {
        return $o instanceof timedelta ? self::_of_days($this->_days() - P\floordiv($o->us, 86400000000)) : new timedelta($this->_days() - $o->_days());
    }

    public function _eq($o): bool
    {
        return $o instanceof date && !($o instanceof datetime) && $this->_days() === $o->_days();
    }

    public function _cmp($o)
    {
        return $o instanceof date && !($o instanceof datetime) ? $this->_days() <=> $o->_days() : null;
    }

    public function _hash(): string
    {
        return 'd' . $this->_days();
    }
}

final class time
{
    public $hour;
    public $minute;
    public $second;
    public $microsecond;
    public $tzinfo;

    public function __construct($hour = 0, $minute = 0, $second = 0, $microsecond = 0, $tzinfo = null)
    {
        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59 || $second < 0 || $second > 59) {
            throw new P\ValueError_('hour must be in 0..23');
        }
        $this->hour = $hour;
        $this->minute = $minute;
        $this->second = $second;
        $this->microsecond = $microsecond;
        $this->tzinfo = $tzinfo;
    }

    public function utcoffset()
    {
        return $this->tzinfo === null ? null : $this->tzinfo->utcoffset(null);
    }

    public function isoformat(): string
    {
        return \sprintf('%02d:%02d:%02d', $this->hour, $this->minute, $this->second) . ($this->microsecond ? \sprintf('.%06d', $this->microsecond) : '');
    }

    public function __str__(): string
    {
        return $this->isoformat();
    }

    public function _repr(): string
    {
        return 'datetime.time(' . $this->hour . ', ' . $this->minute . ($this->second || $this->microsecond ? ', ' . $this->second : '')
            . ($this->microsecond ? ', ' . $this->microsecond : '') . ')';
    }

    public function _eq($o): bool
    {
        return $o instanceof time && $o->isoformat() === $this->isoformat();
    }
}

final class datetime extends date
{
    public $hour;
    public $minute;
    public $second;
    public $microsecond;
    public $tzinfo;
    public $fold;

    public function __construct($year, $month, $day, $hour = 0, $minute = 0, $second = 0, $microsecond = 0, $tzinfo = null, $fold = 0)
    {
        parent::__construct($year, $month, $day);
        if ($hour < 0 || $hour > 23) {
            throw new P\ValueError_('hour must be in 0..23');
        }
        if ($minute < 0 || $minute > 59) {
            throw new P\ValueError_('minute must be in 0..59');
        }
        if ($second < 0 || $second > 59) {
            throw new P\ValueError_('second must be in 0..59');
        }
        $this->hour = $hour;
        $this->minute = $minute;
        $this->second = $second;
        $this->microsecond = $microsecond;
        $this->tzinfo = $tzinfo;
        $this->fold = $fold;
    }

    /** From a local time in seconds since the epoch. */
    public static function _at(int $local, int $us = 0, $tz = null, int $fold = 0)
    {
        $days = P\floordiv($local, 86400);
        $s = $local - $days * 86400;
        list($y, $m, $d) = from_days($days);
        if ($y < 1 || $y > 9999) {
            throw new P\OverflowError_('date value out of range');
        }
        return new datetime($y, $m, $d, \intdiv($s, 3600), \intdiv($s % 3600, 60), $s % 60, $us, $tz, $fold);
    }

    public static function fromtimestamp($timestamp, $tz = null)
    {
        $t = P\n($timestamp);
        if (!\is_finite($t)) {
            throw \is_nan($t) ? new P\ValueError_('cannot convert float NaN to integer') : new P\OverflowError_('cannot convert float infinity to integer');
        }
        $whole = (int)\floor($t);
        $us = \is_int($t) ? 0 : (int)P\round_(($t - $whole) * 1000000);
        if (\abs($t) > 253402300800 * 2) {
            throw new P\ValueError_('year is out of range');
        }
        if ($us >= 1000000) {
            $whole++;
            $us -= 1000000;
        }
        $off = $tz === null ? \TsPy\time\local_offset($whole) : $tz->_offset_utc($whole);
        try {
            $dt = self::_at($whole + $off, $us, $tz);
        } catch (P\OverflowError_ $e) {
            throw new P\ValueError_('year is out of range');
        }
        if ($tz !== null && $tz->_offset($whole + $off, 0) !== $off) {
            $dt->fold = 1;
        }
        return $dt;
    }

    public static function utcfromtimestamp($timestamp)
    {
        $dt = self::fromtimestamp($timestamp, timezone::$utc);
        $dt->tzinfo = null;
        return $dt;
    }

    public static function now($tz = null)
    {
        return self::fromtimestamp(\microtime(true), $tz);
    }

    public static function utcnow()
    {
        return self::utcfromtimestamp(\microtime(true));
    }

    public static function today()
    {
        return self::now();
    }

    public static function combine($date, $time, $tzinfo = null)
    {
        return new datetime($date->year, $date->month, $date->day, $time->hour, $time->minute, $time->second, $time->microsecond, $tzinfo ?? $time->tzinfo);
    }

    public static function strptime($date_string, $format)
    {
        list($local, $us, $off) = parse($date_string, $format);
        return self::_at($local, $us, $off === null ? null : ($off === 0 ? timezone::$utc : new timezone(new timedelta(0, $off))));
    }

    public static function fromisoformat($s)
    {
        if (!\is_string($s) || !\preg_match('/^(\d{4})-(\d\d)-(\d\d)(?:.(\d\d):(\d\d)(?::(\d\d)(?:\.(\d{3}|\d{6}))?)?(?:([+-])(\d\d):(\d\d))?)?\z/s', $s, $m)) {
            throw new P\ValueError_('Invalid isoformat string: ' . P\repr_($s));
        }
        $tz = null;
        if (($m[8] ?? '') !== '') {
            $off = (int)$m[9] * 3600 + (int)$m[10] * 60;
            $tz = $off === 0 ? timezone::$utc : new timezone(new timedelta(0, $m[8] === '-' ? -$off : $off));
        }
        return new datetime((int)$m[1], (int)$m[2], (int)$m[3], (int)($m[4] ?? 0), (int)($m[5] ?? 0), (int)($m[6] ?? 0),
            (int)\str_pad($m[7] ?? '0', 6, '0'), $tz);
    }

    public function _local(): int
    {
        return $this->_days() * 86400 + $this->hour * 3600 + $this->minute * 60 + $this->second;
    }

    public function _utc(): int
    {
        $l = $this->_local();
        return $l - ($this->tzinfo === null ? \TsPy\time\local_offset_of_local($l) : $this->tzinfo->_offset($l, $this->fold));
    }

    public function timestamp(): float
    {
        return $this->_utc() + $this->microsecond / 1000000;
    }

    public function date()
    {
        return new date($this->year, $this->month, $this->day);
    }

    public function time()
    {
        return new time($this->hour, $this->minute, $this->second, $this->microsecond);
    }

    public function utcoffset()
    {
        return $this->tzinfo === null ? null : $this->tzinfo->utcoffset($this);
    }

    public function astimezone($tz = null)
    {
        $u = $this->_utc();
        $dt = self::fromtimestamp($u, $tz ?? timezone::$utc);
        $dt->microsecond = $this->microsecond;
        return $dt;
    }

    public function replace($year = null, $month = null, $day = null, $hour = null, $minute = null, $second = null, $microsecond = null,
                            $tzinfo = P\DEF, $fold = null)
    {
        return new datetime($year ?? $this->year, $month ?? $this->month, $day ?? $this->day, $hour ?? $this->hour, $minute ?? $this->minute,
            $second ?? $this->second, $microsecond ?? $this->microsecond, $tzinfo === P\DEF ? $this->tzinfo : $tzinfo, $fold ?? $this->fold);
    }

    public function isoformat($sep = 'T', $timespec = 'auto'): string
    {
        $s = parent::isoformat() . $sep . \sprintf('%02d:%02d', $this->hour, $this->minute);
        if ($timespec !== 'minutes') {
            $s .= \sprintf(':%02d', $this->second);
        }
        if ($timespec === 'milliseconds') {
            $s .= \sprintf('.%03d', \intdiv($this->microsecond, 1000));
        } elseif ($timespec === 'microseconds' || ($timespec === 'auto' && $this->microsecond)) {
            $s .= \sprintf('.%06d', $this->microsecond);
        }
        return $s . ($this->tzinfo === null ? '' : offset_text($this->tzinfo->_offset($this->_local(), $this->fold), ':'));
    }

    public function __str__(): string
    {
        return $this->isoformat(' ');
    }

    public function _repr(): string
    {
        $p = [$this->year, $this->month, $this->day, $this->hour, $this->minute];
        if ($this->second || $this->microsecond) {
            $p[] = $this->second;
        }
        if ($this->microsecond) {
            $p[] = $this->microsecond;
        }
        return 'datetime.datetime(' . \implode(', ', $p) . ($this->tzinfo === null ? '' : ', tzinfo=' . P\repr_($this->tzinfo)) . ')';
    }

    public function strftime($format): string
    {
        return format_time($format, $this->_local(), $this->tzinfo, $this->microsecond);
    }

    public function timetuple()
    {
        return \TsPy\time\tuple_of($this->_local());
    }

    private function moved(int $us)
    {
        $t = $this->microsecond + $us;
        $s = P\floordiv($t, 1000000);
        return self::_at($this->_local() + $s, $t - $s * 1000000, $this->tzinfo);
    }

    public function _add($o)
    {
        return $this->moved($o->us);
    }

    private function point($o): array
    {
        $aware = $this->tzinfo !== null;
        if ($aware !== ($o->tzinfo !== null)) {
            throw new P\TypeError_("can't compare offset-naive and offset-aware datetimes");
        }
        return $aware ? [$this->_utc(), $o->_utc()] : [$this->_local(), $o->_local()];
    }

    public function _sub($o)
    {
        if ($o instanceof timedelta) {
            return $this->moved(-$o->us);
        }
        list($a, $b) = $this->tzinfo !== null && $this->tzinfo === $o->tzinfo ? [$this->_local(), $o->_local()] : $this->point($o);
        return timedelta::us(($a - $b) * 1000000 + $this->microsecond - $o->microsecond);
    }

    public function _eq($o): bool
    {
        if (!($o instanceof datetime) || ($this->tzinfo === null) !== ($o->tzinfo === null)) {
            return false;
        }
        list($a, $b) = $this->point($o);
        return $a === $b && $this->microsecond === $o->microsecond;
    }

    public function _cmp($o)
    {
        if (!($o instanceof datetime)) {
            return null;
        }
        list($a, $b) = $this->point($o);
        return [$a, $this->microsecond] <=> [$b, $o->microsecond];
    }

    public function _hash(): string
    {
        return 'dt' . $this->_utc() . '.' . $this->microsecond;
    }
}

const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

/** Python's strftime() of a local time in seconds since the epoch, in the C locale. PHP's own, of the same name, is not used. */
function format_time(string $format, int $local, $tz = null, int $us = 0): string
{
    if ($format === '%Y-%m-%d') {
        list($y, $m, $d) = from_days(P\floordiv($local, 86400));
        return \sprintf('%04d-%02d-%02d', $y, $m, $d);
    }
    $days = P\floordiv($local, 86400);
    $s = $local - $days * 86400;
    list($y, $m, $d) = from_days($days);
    $wd = P\mod($days + 3, 7);
    $yd = $days - to_days($y, 1, 1);
    return \preg_replace_callback('/%(.)/s', function ($x) use ($s, $y, $m, $d, $wd, $yd, $tz, $us, $local) {
        $h = \intdiv($s, 3600);
        switch ($x[1]) {
            case 'Y': return \sprintf('%04d', $y);
            case 'm': return \sprintf('%02d', $m);
            case 'd': return \sprintf('%02d', $d);
            case 'e': return \sprintf('%2d', $d);
            case 'H': return \sprintf('%02d', $h);
            case 'I': return \sprintf('%02d', ($h + 11) % 12 + 1);
            case 'M': return \sprintf('%02d', \intdiv($s % 3600, 60));
            case 'S': return \sprintf('%02d', $s % 60);
            case 'f': return \sprintf('%06d', $us);
            case 'y': return \sprintf('%02d', $y % 100);
            case 'j': return \sprintf('%03d', $yd + 1);
            case 'p': return $h < 12 ? 'AM' : 'PM';
            case 'a': return \substr(DAYS[$wd], 0, 3);
            case 'A': return DAYS[$wd];
            case 'b': return \substr(MONTHS[$m - 1], 0, 3);
            case 'B': return MONTHS[$m - 1];
            case 'w': return (string)(($wd + 1) % 7);
            case 'u': return (string)($wd + 1);
            case 'z': return $tz === null ? '' : offset_text($tz->_offset($local), '');
            case 'Z': return $tz === null ? '' : $tz->_name($local);
            case 'U': return \sprintf('%02d', \intdiv($yd + 7 - ($wd + 1) % 7, 7));
            case 'W': return \sprintf('%02d', \intdiv($yd + 7 - $wd, 7));
            case 'F': return \sprintf('%04d-%02d-%02d', $y, $m, $d);
            case 'T': return \sprintf('%02d:%02d:%02d', $h, \intdiv($s % 3600, 60), $s % 60);
            case '%': return '%';
        }
        return $x[0];
    }, $format);
}

/** strptime(): [local seconds, microseconds, offset or null]. */
function parse($text, $format): array
{
    if (!\is_string($text)) {
        throw new P\TypeError_('strptime() argument 1 must be str, not ' . P\type_($text)->__name__);
    }
    static $made = [];
    if (!isset($made[$format])) {
        $names = [];
        $re = \preg_replace_callback('/%(.)|\s+|[^%\s]+/s', function ($m) use (&$names) {
            if (!isset($m[1])) {
                return \trim($m[0]) === '' ? '\s+' : \preg_quote($m[0], '/');
            }
            $parts = ['Y' => '\d{4}', 'm' => '1[0-2]|0[1-9]|[1-9]', 'd' => '3[01]|[12]\d|0[1-9]|[1-9]| [1-9]', 'H' => '2[0-3]|[01]\d|\d',
                'I' => '1[0-2]|0[1-9]|[1-9]', 'M' => '[0-5]\d|\d', 'S' => '6[01]|[0-5]\d|\d', 'f' => '\d{1,6}', 'y' => '\d\d', 'p' => 'am|pm',
                'z' => '[+-]\d\d:?[0-5]\d(?::?[0-5]\d)?|Z', 'b' => 'jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec',
                'B' => 'january|february|march|april|may|june|july|august|september|october|november|december',
                'a' => 'mon|tue|wed|thu|fri|sat|sun', 'Z' => 'utc|gmt', 'j' => '36[0-6]|3[0-5]\d|[12]\d\d|0[1-9]\d|00[1-9]|[1-9]\d|0[1-9]|[1-9]'];
            if ($m[1] === '%') {
                return '%';
            }
            if (!isset($parts[$m[1]])) {
                throw new P\ValueError_("'" . $m[1] . "' is a bad directive in format");
            }
            $names[] = $m[1];
            return '(' . $parts[$m[1]] . ')';
        }, $format);
        $made[$format] = ['/^' . $re . '\z/i', $names];
    }
    list($re, $names) = $made[$format];
    if (!\preg_match($re, $text, $m)) {
        throw new P\ValueError_('time data ' . P\repr_($text) . ' does not match format ' . P\repr_($format));
    }
    $v = [];
    foreach ($names as $i => $n) {
        $v[$n] = $m[$i + 1];
    }
    $y = (int)($v['Y'] ?? 1900);
    if (isset($v['y'])) {
        $y = (int)$v['y'] + ((int)$v['y'] < 69 ? 2000 : 1900);
    }
    $mo = (int)($v['m'] ?? 1);
    foreach (['b', 'B'] as $k) {
        if (isset($v[$k])) {
            $mo = \intdiv(\strpos('janfebmaraprmayjunjulaugsepoctnovdec', \strtolower(\substr($v[$k], 0, 3))), 3) + 1;
        }
    }
    $h = (int)($v['H'] ?? 0);
    if (isset($v['I'])) {
        $h = (int)$v['I'] % 12 + (\strtolower($v['p'] ?? '') === 'pm' ? 12 : 0);
    }
    $d = (int)($v['d'] ?? 1);
    check_date($y, $mo, $d);
    $off = null;
    if (isset($v['z'])) {
        $z = \str_replace(':', '', $v['z']);
        $off = $z === 'Z' ? 0 : ((int)\substr($z, 1, 2) * 3600 + (int)\substr($z, 3, 2) * 60 + (int)\substr($z, 5, 2)) * ($z[0] === '-' ? -1 : 1);
    }
    $s = (int)($v['S'] ?? 0);
    $local = to_days($y, $mo, $d) * 86400 + $h * 3600 + (int)($v['M'] ?? 0) * 60 + $s;
    return [$local, (int)\str_pad($v['f'] ?? '0', 6, '0'), $off];
}

timezone::$utc = new timezone(new timedelta(0));

namespace TsPy\zoneinfo;

use TsPy as P;

class ZoneInfoNotFoundError extends P\KeyError_ {}

/** Time zones from PHP's own database. */
final class ZoneInfo extends \TsPy\datetime\tzinfo
{
    public $key;
    private $tz;
    private $at = null;        // [starts of each period in UTC, offsets, names]

    private static $all = [];

    public function __construct($key)
    {
        if (!\is_string($key) || !\preg_match('~^[A-Za-z][A-Za-z0-9_+/-]*\z~', $key)) {
            throw new P\ValueError_('ZoneInfo keys may not be absolute paths, got: ' . P\str_($key));
        }
        $this->key = $key;
        if (!isset(self::$all[$key])) {
            try {
                if (!\in_array(\strtolower($key), self::known(), true)) {
                    throw new \Exception();
                }
                $tz = new \DateTimeZone($key);
            } catch (\Throwable $e) {
                throw new ZoneInfoNotFoundError('No time zone found with key ' . $key);
            }
            $starts = $offs = $names = [];
            foreach ($tz->getTransitions(-2208988800, 2145916800) ?: [] as $t) {        // 1900 to 2037
                $starts[] = $t['ts'];
                $offs[] = $t['offset'];
                $names[] = $t['abbr'];
            }
            if (!$starts) {
                $starts = [\PHP_INT_MIN];
                $offs = [$tz->getOffset(new \DateTime('@0'))];
                $names = [$key];
            }
            self::$all[$key] = [$starts, $offs, $names, $tz];
        }
        list($a, $b, $c, $this->tz) = self::$all[$key];
        $this->at = [$a, $b, $c];
    }

    private static function known(): array
    {
        static $k = null;
        return $k ?? ($k = \array_map('strtolower', \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC)));
    }

    private function place(int $utc): int
    {
        list($s) = $this->at;
        $lo = 0;
        $hi = \count($s) - 1;
        while ($lo < $hi) {
            $mid = ($lo + $hi + 1) >> 1;
            if ($s[$mid] <= $utc) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        return $lo;
    }

    public function _offset_utc(int $utc): int
    {
        if ($utc >= 2145916800) {                 // after the table: the rules, from PHP
            return $this->tz->getOffset(new \DateTime('@' . $utc));
        }
        return $this->at[1][$this->place($utc)];
    }

    public function _offset(int $local, int $fold = 0): int
    {
        // The offsets in force a day before and a day after bracket any change at this local time.
        $a = $this->_offset_utc($local - 86400);
        $b = $this->_offset_utc($local + 86400);
        if ($a === $b) {
            return $a;
        }
        $ok_a = $this->_offset_utc($local - $a) === $a;
        $ok_b = $this->_offset_utc($local - $b) === $b;
        if ($ok_a && $ok_b) {
            return $fold ? $b : $a;               // the hour that happens twice
        }
        if ($ok_a || $ok_b) {
            return $ok_a ? $a : $b;
        }
        return $fold ? $b : $a;                   // the hour that does not exist: Python uses the offset from before
    }

    public function _name(int $local): string
    {
        return $this->at[2][$this->place($local - $this->_offset($local))];
    }

    public function __str__(): string
    {
        return $this->key;
    }

    public function _repr(): string
    {
        return "zoneinfo.ZoneInfo(key='" . $this->key . "')";
    }

    public function _eq($o): bool
    {
        return $o instanceof ZoneInfo && $o->key === $this->key;
    }
}

function available_timezones()
{
    return new P\PySet(\DateTimeZone::listIdentifiers());
}

namespace TsPy\time;

use TsPy as P;

final class struct_time extends P\PyTuple
{
    const F = ['tm_year' => 0, 'tm_mon' => 1, 'tm_mday' => 2, 'tm_hour' => 3, 'tm_min' => 4, 'tm_sec' => 5, 'tm_wday' => 6, 'tm_yday' => 7, 'tm_isdst' => 8];

    public function __get($name)
    {
        return isset(self::F[$name]) ? $this->a[self::F[$name]] : P\missing_attr($this, $name);
    }
}

function tuple_of(int $t)
{
    $days = P\floordiv($t, 86400);
    $s = $t - $days * 86400;
    list($y, $m, $d) = \TsPy\datetime\from_days($days);
    return new struct_time([$y, $m, $d, \intdiv($s, 3600), \intdiv($s % 3600, 60), $s % 60, P\mod($days + 3, 7),
        $days - \TsPy\datetime\to_days($y, 1, 1) + 1, 0]);
}

/** Now can be set by tests. */
final class _G
{
    public static $now = null;
    public static $timezone = 0;
}

function time_(): float
{
    return _G::$now === null ? \microtime(true) : (float)(_G::$now)();
}

function time_ns(): int
{
    return (int)(\microtime(true) * 1e9);
}

function monotonic(): float
{
    return \hrtime(true) / 1e9;
}

function perf_counter(): float
{
    return \hrtime(true) / 1e9;
}

function process_time(): float
{
    return \array_sum(\array_map('floatval', \explode(' ', \microtime()))) * 0 + \hrtime(true) / 1e9;
}

function sleep($secs): void
{
    \usleep((int)\max(0, $secs * 1000000));
}

function gmtime($secs = null)
{
    return tuple_of((int)\floor($secs ?? time_()));
}

function localtime($secs = null)
{
    $t = (int)\floor($secs ?? time_());
    return tuple_of($t + local_offset($t));
}

/** The server's own time zone, for logs. */
function local_offset(int $utc): int
{
    return (new \DateTimeZone(\date_default_timezone_get()))->getOffset(new \DateTime('@' . $utc));
}

function local_offset_of_local(int $local): int
{
    return local_offset($local - local_offset($local));
}

function strftime($format, $t = null): string
{
    $a = ($t ?? localtime())->a;
    return \TsPy\datetime\format_time($format, \TsPy\datetime\to_days($a[0], $a[1], $a[2]) * 86400 + $a[3] * 3600 + $a[4] * 60 + $a[5]);
}

function strptime($string, $format = '%a %b %d %H:%M:%S %Y')
{
    return tuple_of(\TsPy\datetime\parse($string, $format)[0]);
}

namespace TsPy\calendar;

use TsPy as P;

function timegm($t): int
{
    $a = $t->a;
    return \TsPy\datetime\to_days($a[0], $a[1], $a[2]) * 86400 + $a[3] * 3600 + $a[4] * 60 + $a[5];
}

function monthrange($year, $month)
{
    return new P\PyTuple([(new \TsPy\datetime\date($year, $month, 1))->weekday(), \TsPy\datetime\month_days($year, $month)]);
}
