<?php
/**
 * An update was put in place, and nobody has said yet that the website still answers (updates.php, _trial). The job that
 * installs asks, and goes back if it does not. This is for when the host stopped that job: the new version may be one
 * that cannot run a job at all, and nothing else would ever repair it. index.php reads this file before anything of the
 * new version, from the folder of the previous one, and any PHP that ran that one can read it.
 */
namespace Tidesight\App;

const TRIAL_SECONDS = 120; // the job has its answer long before

(static function (string $old): void {
    $home = dirname($old);
    $new = $home . '/tidesight';
    $back = static function () use ($home, $old, $new): void {
        $lock = @fopen($home . '/.tidesight.lock', 'c'); // several requests end at the same time: one of them goes back
        if ($lock) {
            @flock($lock, LOCK_EX); // a host without locks: better without than never
        }
        clearstatcache();
        if (is_dir($new) && !is_file($old . '/on-trial')) {
            return;
        }
        foreach (['index.php' => 'index.php', '.htaccess' => 'htaccess.txt', '.user.ini' => 'user.ini'] as $name => $source) {
            $made = @file_get_contents($old . '/site/' . $source); // what the update refreshed beside tidesight/
            if ($made !== false && is_file($new . '/site/' . $source) && @file_get_contents($home . '/' . $name) === @file_get_contents($new . '/site/' . $source)
                && @file_put_contents($home . '/' . $name . '.new', $made) === strlen($made)) {
                @rename($home . '/' . $name . '.new', $home . '/' . $name);
            }
        }
        $gone = $home . '/.tidesight.update-' . bin2hex(random_bytes(4)); // the next update deletes what has such a name
        if (is_dir($new) && !@rename($new, $gone)) {
            return;
        }
        if (!@rename($old, $new)) {
            @rename($gone, $new);
            return;
        }
        @rename($new . '/on-trial', $new . '/put-back'); // for the job that comes next (updates.py, _was_put_back)
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        error_log('Tidesight: the new version did not answer: the one before was put back');
    };
    if (!is_dir($new)) { // stopped between the two steps of the swap, unless it is just happening
        usleep(500000);
        clearstatcache();
        if (!is_dir($new)) {
            $back();
        }
        return;
    }
    if (time() - (int)@filemtime($old . '/on-trial') < TRIAL_SECONDS) {
        return;
    }
    register_shutdown_function(static function () use ($old, $back): void {
        $e = error_get_last();
        $fatal = $e !== null && ($e['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) !== 0;
        clearstatcache();
        if (($fatal || http_response_code() >= 500) && is_file($old . '/on-trial')) {
            $back();
        }
    });
})(__DIR__);
