<?php
/** Python's argparse, for the options jobs.py declares; and getpass. */
namespace TsPy\argparse;

use TsPy as P;

#[\AllowDynamicProperties]
final class Namespace_
{
    public function __construct($_kw = null)
    {
        foreach ($_kw === null ? [] : P\kv($_kw) as $k => $v) {
            $this->$k = $v;
        }
    }
}

final class ArgumentParser
{
    public $description;
    public $prog;
    private $args = [];
    private $defaults = [];
    private $subs = null;

    public function __construct($prog = null, $usage = null, $description = null, $epilog = null, $formatter_class = null)
    {
        $this->prog = $prog ?? 'jobs.py';
        $this->description = $description;
    }

    public function add_argument($a = null, $b = null, $action = 'store', $nargs = null, $const = null, $default = null, $type = null, $choices = null,
                                 $required = false, $help = null, $metavar = null, $dest = null)
    {
        $flags = \array_values(\array_filter([$a, $b]));
        $positional = $flags[0][0] !== '-';
        $long = $positional ? $flags[0] : (\array_values(\array_filter($flags, function ($f) {
            return \strncmp($f, '--', 2) === 0;
        }))[0] ?? $flags[0]);
        $this->args[] = ['flags' => $positional ? [] : $flags, 'name' => $flags[0], 'dest' => $dest ?? \str_replace('-', '_', \ltrim($long, '-')), 'action' => $action,
            'nargs' => $nargs, 'const' => $const, 'default' => $action === 'store_true' ? false : $default, 'type' => $type,
            'choices' => $choices === null ? null : P\arr($choices), 'required' => $required, 'help' => $help];
    }

    public function set_defaults(...$x): void
    {
        throw new P\TypeError_('set_defaults() takes keywords');
    }

    public function _defaults(array $kw): void
    {
        $this->defaults = $kw + $this->defaults;
    }

    public function add_subparsers($dest = null, $required = false, $title = null, $help = null, $metavar = null)
    {
        return $this->subs = new Subparsers($this->prog, $dest, $required);
    }

    public function format_help(): string
    {
        $s = 'usage: ' . $this->prog . ' [options]' . ($this->subs ? ' COMMAND' : '');
        foreach ($this->args as $a) {
            $s .= $a['flags'] ? '' : ' ' . \strtoupper($a['dest']);
        }
        $s .= "\n" . ($this->description ? "\n" . \trim($this->description) . "\n" : '') . "\n";
        foreach ($this->args as $a) {
            $s .= '  ' . \str_pad($a['flags'] ? \implode(', ', $a['flags']) : $a['dest'] . ($a['choices'] ? ' {' . \implode(',', $a['choices']) . '}' : ''), 26)
                . ' ' . \str_replace('%%', '%', (string)$a['help']) . "\n";
        }
        foreach ($this->subs ? $this->subs->all : [] as $name => $p) {
            $s .= '  ' . \str_pad((string)$name, 26) . ' ' . $p->description . "\n";
        }
        return $s;
    }

    public function error($message)
    {
        P\std('sys');
        \TsPy\sys\_G::$stderr->write('usage: ' . $this->prog . " ...\n" . $this->prog . ': error: ' . $message . "\n");
        throw new P\SystemExit_(2);
    }

    public function parse_args($args = null)
    {
        P\std('sys');
        $list = $args === null ? \array_slice(\TsPy\sys\_G::$argv->a, 1) : P\arr($args);
        $ns = new Namespace_();
        $this->run($list, $ns);
        return $ns;
    }

    private function value(array $a, $v)
    {
        if ($a['type'] !== null) {
            try {
                $v = ($a['type'])($v);
            } catch (P\ValueError_ $e) {
                $this->error('argument ' . $a['name'] . ': invalid ' . P\name_of($a['type']) . ' value: ' . P\repr_($v));
            }
        }
        if ($a['choices'] !== null && !\in_array($v, $a['choices'], true)) {
            $this->error('argument ' . $a['name'] . ': invalid choice: ' . P\repr_($v) . ' (choose from ' . \implode(', ', \array_map('\\TsPy\\repr_', $a['choices'])) . ')');
        }
        return $v;
    }

    public function run(array $list, $ns): void
    {
        foreach ($this->args as $a) {
            $ns->{$a['dest']} = $a['default'];
        }
        foreach ($this->defaults as $k => $v) {
            $ns->$k = $v;
        }
        $seen = [];
        $plain = [];
        $only = false;
        while ($list) {
            $x = \array_shift($list);
            if ($only || $x === '-' || $x === '' || $x[0] !== '-' || \is_numeric($x)) {
                if ($this->subs !== null) {
                    if (!isset($this->subs->all[$x])) {
                        $this->error("argument command: invalid choice: " . P\repr_($x));
                    }
                    if ($this->subs->dest !== null) {
                        $ns->{$this->subs->dest} = $x;
                    }
                    $this->subs->all[$x]->run($list, $ns);
                    $list = [];
                    $seen['command'] = true;
                    break;
                }
                $plain[] = $x;
                continue;
            }
            if ($x === '--') {
                $only = true;
                continue;
            }
            if ($x === '-h' || $x === '--help') {
                P\print_([$this->format_help()], ['end' => '']);
                throw new P\SystemExit_(0);
            }
            list($flag, $given) = \strncmp($x, '--', 2) === 0 ? \array_pad(\explode('=', $x, 2), 2, null) : [$x, null];
            $a = $this->flag($flag);
            $seen[$a['dest']] = true;
            if ($a['action'] === 'store_true') {
                $ns->{$a['dest']} = true;
            } elseif ($given !== null) {
                $ns->{$a['dest']} = $this->value($a, $given);
            } elseif ($list && ($list[0] === '' || $list[0] === '-' || $list[0][0] !== '-' || \is_numeric($list[0]))) {
                $ns->{$a['dest']} = $this->value($a, \array_shift($list));
            } elseif ($a['nargs'] === '?') {
                $ns->{$a['dest']} = $a['const'];
            } else {
                $this->error('argument ' . \implode('/', $a['flags']) . ': expected one argument');
            }
        }
        foreach ($this->args as $a) {
            if ($a['flags']) {
                if ($a['required'] && !isset($seen[$a['dest']])) {
                    $this->error('the following arguments are required: ' . \implode('/', $a['flags']));
                }
                continue;
            }
            if ($a['nargs'] === '*') {
                $ns->{$a['dest']} = new P\PyList(\array_map(function ($v) use ($a) {
                    return $this->value($a, $v);
                }, $plain));
                $plain = [];
            } elseif ($plain) {
                $ns->{$a['dest']} = $this->value($a, \array_shift($plain));
            } elseif ($a['nargs'] !== '?') {
                $this->error('the following arguments are required: ' . $a['dest']);
            }
        }
        if ($plain) {
            $this->error('unrecognized arguments: ' . \implode(' ', $plain));
        }
        if ($this->subs !== null && $this->subs->required && !isset($seen['command'])) {
            $this->error('the following arguments are required: ' . ($this->subs->dest ?? 'command'));
        }
    }

    private function flag(string $x): array
    {
        $near = [];
        foreach ($this->args as $a) {
            if (\in_array($x, $a['flags'], true)) {
                return $a;
            }
            foreach ($a['flags'] as $f) {
                if (\strlen($x) > 2 && \strncmp($f, $x, \strlen($x)) === 0) {
                    $near[] = $a;
                }
            }
        }
        if (\count($near) !== 1) {
            $this->error('unrecognized arguments: ' . $x);
        }
        return $near[0];
    }
}

final class Subparsers
{
    public $all = [];
    public $dest;
    public $required;
    private $prog;

    public function __construct($prog, $dest, $required)
    {
        $this->prog = $prog;
        $this->dest = $dest;
        $this->required = $required;
    }

    public function add_parser($name, $help = null, $description = null)
    {
        return $this->all[$name] = new ArgumentParser($this->prog . ' ' . $name, null, $help ?? $description);
    }
}

final class RawDescriptionHelpFormatter {}

namespace TsPy\getpass;

use TsPy as P;

function getpass($prompt = 'Password: '): string
{
    P\std('sys');
    \TsPy\sys\_G::$stderr->write($prompt);
    return \rtrim(\TsPy\sys\_G::$stdin->readline(), "\r\n");
}

function getuser(): string
{
    return (string)\get_current_user();
}
