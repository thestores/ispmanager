<?php

declare(strict_types=1);

/**
 * Something changed in the panel (scripts/event.sh, started by ISPmanager after its own work, in the background):
 *
 *   event.php site OWNER WEBSITE    a website was saved or removed
 *   event.php run  USER             an account was switched on again, or removed
 *
 * The event goes into the queue; then this process works through the queue, unless another one does already.
 */

use SslPlugin\Ispmanager\Domains;
use SslPlugin\Ispmanager\Plugin;
use SslPlugin\Ispmanager\Scheduler;

require_once dirname(__DIR__) . '/core/src/Ispmanager/posix_functions.php';
if (PHP_SAPI !== 'cli' || posix_geteuid() !== 0) {
    exit(1);
}
umask(077);
require dirname(__DIR__) . '/core/src/Autoload.php';
Plugin::boot();

[, $kind, $user, $site] = array_pad($argv, 4, '');
if (!Plugin::validUser($user) || !in_array($kind, ['site', 'run'], true)) {
    exit(2);
}
$account = posix_getpwnam($user);
if ($account !== false && !is_dir($account['dir'] . '/.sslplugin')) {
    exit(0); // does not use the plugin
}
$scheduler = new Scheduler();
$scheduler->queue()->add($user, $kind === 'site' ? ['sites' => true, 'look' => [Domains::ascii($site)]] : [], $kind === 'site' ? 10 : 0);
$scheduler->drain();
