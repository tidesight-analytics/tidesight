<?php
/**
 * updates.py in WordPress, which installs new versions itself: there is nothing to look for, to download or to replace here.
 * tools/build_wordpress.py puts this file in the place of the translated one. It says what the rest of Tidesight asks.
 */
namespace Tidesight\updates;

use TsPy as P;

P\need('tidesight');

final class _G
{
    public static $MANAGED_BY = 'WordPress';
    public static $ASKS_GITHUB = false;
    public static $RECHECK_MIN_MS = 30000;
}

class UpdateError extends P\Exception_
{
}

function state($cfg)
{
    return P\d(['current' => \Tidesight\init\_G::$__version__, 'repository' => \Tidesight\init\_G::$__repository__, 'latest' => null, 'available' => false, 'release_url' => null,
        'checked_at' => null, 'error' => null, 'request' => null, 'last_update' => null, 'git' => false, 'managed_by' => _G::$MANAGED_BY, 'rollback' => '', 'automatic' => plan($cfg), 'state' => phase($cfg)]);
}

function plan($cfg)
{
    return P\d(['on' => false, 'fixed' => true, 'at' => null, 'why' => null]);
}

function set_automatic($cfg, $on)
{
    return request($cfg, '', null);
}

function phase($cfg)
{
    return 'idle';
}

function check($cfg, $head = null)
{
    return state($cfg);
}

function due($cfg)
{
    return false;
}

function settle($cfg, $code_dir = null)
{
    return false;
}

function cancel($cfg)
{
}

function start_requested($cfg)
{
    return false;
}

function run_requested($cfg, $web_dirs = null, $download = null, $code_dir = null)
{
    return null;
}

function request($cfg, $version, $user)
{
    throw new UpdateError('Tidesight is updated by ' . _G::$MANAGED_BY . ' here');
}

function install_now($cfg, $version, $web_dirs = null, $download = null, $code_dir = null)
{
    return request($cfg, $version, null);
}

function rollback($cfg, $code_dir = null, $web_dirs = null)
{
    return request($cfg, '', null);
}
