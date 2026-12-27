<?php

declare(strict_types=1);

/**
 * The overview of a reseller, or of an administrator other than root, running as nobody: bin/gate.php (root) chose the rows this visitor
 * may see and hands them over; this script only turns them into a page. Read only.
 */

use SslPlugin\Ispmanager\Plugin;
use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;
use SslPlugin\Whm\Overview;

require_once dirname(__DIR__) . '/core/src/Ispmanager/posix_functions.php';
if (PHP_SAPI !== 'cli' || posix_geteuid() === 0) {
    exit(1);
}
require dirname(__DIR__) . '/core/src/Autoload.php';
$request = json_decode((string)stream_get_contents(STDIN), true);
if (!is_array($request)) {
    exit(1);
}
Plugin::boot((string)$request['language']);
$temp = tempnam(sys_get_temp_dir(), 'ais');
file_put_contents($temp, (string)json_encode($request['overview']));
$overview = Overview::load($temp);
unlink($temp);
$view = new View(dirname(__DIR__) . '/core/templates', ['self' => Plugin::PAGE, 'guard' => new FormGuard((string)$request['secret'], (string)$request['user'])]);
echo json_encode(['type' => 'html', 'body' => base64_encode($view->render('ispmanager/overview', [
    'admin'     => false,
    'all'       => (bool)$request['all'],
    'sandbox'   => false,
    'rows'      => $overview->rows,
    'counts'    => $overview->counts,
    'writtenAt' => $overview->writtenAt,
    'version'   => Plugin::version(),
]))]);
