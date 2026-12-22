<?php
/** Tidesight's web app where WordPress knows who is there, and what they may do. */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

use TsPy as P;

final class WebApp extends \Tidesight\wsgi\App
{
    /** @var string */
    public $who = '';
    /** @var bool may change settings, not only read */
    public $manages = false;

    public function is_admin($cfg, $user)
    {
        return $this->manages;
    }

    public function session_user($cfg, $environ)
    {
        return $this->who;
    }

    public function _authenticate($cfg, $environ, $start_response)
    {
        return new P\PyTuple([$this->who, 'none', null]);
    }
}
