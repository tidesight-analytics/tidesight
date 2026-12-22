<?php
/** updates.py where something else installs new versions (WordPress updates its plugins itself). */
namespace Tidesight\updates;

use TsPy as P;

class UpdateError extends P\Exception_ {}

final class _G
{
    public static $RECHECK_MIN_MS = 30000;
    /** Who installs new versions, for the dashboard. */
    public static $managed_by = 'WordPress';
}

function state($cfg)
{
    P\need('tidesight');
    return P\d(['current' => \Tidesight\init\_G::$__version__, 'repository' => \Tidesight\init\_G::$__repository__, 'latest' => null, 'available' => false,
        'release_url' => null, 'checked_at' => null, 'error' => null, 'request' => null, 'last_update' => null, 'git' => false, 'managed_by' => _G::$managed_by]);
}

function check($cfg, $head = null)
{
    return state($cfg);
}

function due($cfg): bool
{
    return false;
}

function settle($cfg): bool
{
    return false;
}

function request($cfg, $version, $user)
{
    throw new UpdateError('Tidesight is updated by ' . _G::$managed_by . ' here');
}

function cancel($cfg): void
{
}

function start_requested($cfg): bool
{
    return false;
}

function run_requested($cfg, $web_dirs = null, $download = null)
{
    return null;
}

function install_now($cfg, $version, $web_dirs = null, $download = null)
{
    return request($cfg, $version, null);
}

function rollback($cfg)
{
    return request($cfg, '', null);
}
