<?php

declare(strict_types=1);

/**
 * The background run, root only (cron, see scripts/install.sh):
 *   scheduler.php                 every five minutes; waits a random moment first
 *   scheduler.php --now           no waiting            --only=USER   that customer alone
 *   scheduler.php --sites         also looks whether the websites of the certificates still exist (daily)
 */

use SslPlugin\Ispmanager\Plugin;
use SslPlugin\Ispmanager\Scheduler;

require_once dirname(__DIR__) . '/core/src/Ispmanager/posix_functions.php';
if (PHP_SAPI !== 'cli' || posix_geteuid() !== 0) {
    fwrite(STDERR, "Run as root from the command line.\n");
    exit(1);
}
umask(077);
require dirname(__DIR__) . '/core/src/Autoload.php';
Plugin::boot();
$only = '';
foreach ($argv as $argument) {
    $only = str_starts_with($argument, '--only=') ? substr($argument, 7) : $only;
}
if ($only !== '' && !Plugin::validUser($only)) {
    fwrite(STDERR, "Unknown account.\n");
    exit(1);
}
if (!in_array('--now', $argv, true) && $only === '') {
    sleep(random_int(0, 30));
}
exit((new Scheduler())->run(in_array('--sites', $argv, true), $only) ? 0 : 1);
