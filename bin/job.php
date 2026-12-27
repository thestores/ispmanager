<?php

declare(strict_types=1);

/**
 * The background run for ONE customer, started by bin/scheduler.php as that customer (never as root). It follows the
 * customer's orders (validation, issue, install, renewal, replacement) exactly as the pages do and prints the report
 * the scheduler keeps for the overview.
 */

use SslPlugin\Alert\Alerts;
use SslPlugin\Alert\SendmailMailer;
use SslPlugin\Config;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Ispmanager\Channel;
use SslPlugin\Ispmanager\Panel;
use SslPlugin\Ispmanager\Plugin;
use SslPlugin\Order\Enroller;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Prover;
use SslPlugin\Order\Reissuer;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;
use SslPlugin\Support\ActivityLog;
use SslPlugin\Worker\AccountJob;

if (PHP_SAPI !== 'cli' || posix_geteuid() === 0 || ($argv[1] ?? '') !== 'run') {
    fwrite(STDERR, "Started by the scheduler only.\n");
    exit(1);
}
require dirname(__DIR__) . '/core/src/Autoload.php';
Plugin::boot((string)(getenv('SSLPLUGIN_LANGUAGE') ?: 'en'));

try {
    $home     = (string)(posix_getpwuid(posix_geteuid())['dir'] ?? '');
    $config   = Config::load(Plugin::CONFIG);
    $files    = new AccountStore($home, ServerId::current());
    $activity = new ActivityLog($files->directory());
    $channel  = new Channel();
    $client   = new Client(new CurlTransport(), $config->environment(), $activity->gateway(...), $channel);
    $panel    = new Panel($channel, $home, $files->directory());
    $keys     = $panel->keys();
    $domains  = $panel->domains();
    $job      = new AccountJob(
        $files,
        $client,
        new Enroller($client, $files, $keys),
        new Prover($client, $files, $domains, $panel->proofFiles(), $panel->proofZones(), null, $config),
        new Installer($client, $files, $keys, $domains, $panel->sites()),
        $keys,
        new Reissuer($client, $files, $keys),
        new Alerts($files, new SendmailMailer($config->brandName(), '/usr/sbin/sendmail', ''), static fn (): string => $domains->contactEmail(), $config),
        $domains,
        log: $activity,
    );
    $sites  = in_array('--sites', $argv, true);
    $report = $job->run($sites);
    if ($sites && !$files->isFromAnotherServer($files->read())) {
        try {
            $panel->sites()->tidy();
        } catch (Throwable $e) {
            fwrite(STDERR, 'tidy: ' . $e->getMessage() . "\n");
        }
    }
    echo json_encode($report, JSON_UNESCAPED_SLASHES), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    exit(1);
}
