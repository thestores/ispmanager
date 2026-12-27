<?php

declare(strict_types=1);

/**
 * The background run for ONE customer, started by bin/scheduler.php as that customer (never as root). It follows the
 * customer's orders (validation, issue, install, renewal, replacement) exactly as the pages do and prints the report
 * the scheduler keeps for the overview.
 *
 *   job.php run [--sites] [--look=WEBSITE]    job.php version (also as root: the updater's check that it starts)
 */

use SslPlugin\Alert\Alerts;
use SslPlugin\Alert\SendmailMailer;
use SslPlugin\Config;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Ispmanager\Channel;
use SslPlugin\Ispmanager\Panel;
use SslPlugin\Ispmanager\Plugin;
use SslPlugin\Ispmanager\Queue;
use SslPlugin\Order\Enroller;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Prover;
use SslPlugin\Order\Reissuer;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;
use SslPlugin\Store\StoreData;
use SslPlugin\Support\ActivityLog;
use SslPlugin\Worker\AccountJob;

if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === 'version') {
    require dirname(__DIR__) . '/core/src/Autoload.php';
    Plugin::boot();
    class_exists(AccountJob::class);
    echo Plugin::version(), ' (core ', \SslPlugin\Version::current(), ', PHP ', PHP_VERSION, ")\n";
    exit(0);
}
require_once dirname(__DIR__) . '/core/src/Ispmanager/posix_functions.php';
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
        new Prover($client, $files, $domains, $panel->proofFiles(), $panel->proofZones(), null, $config, Prover::systemLookup()),
        new Installer($client, $files, $keys, $domains, $panel->sites()),
        $keys,
        new Reissuer($client, $files, $keys),
        new Alerts($files, new SendmailMailer($config->brandName(), '/usr/sbin/sendmail', ''), static fn (): string => $domains->contactEmail(), $config),
        $domains,
        log: $activity,
    );
    // the website was saved in the panel: the plugin's certificates there are compared with what it serves in this run
    foreach ($argv as $argument) {
        $site = str_starts_with($argument, '--look=') ? substr($argument, 7) : '';
        if ($site !== '' && Queue::validSlot($site)) {
            $files->update(static function (StoreData $data) use ($site): void {
                foreach ($data->all() as $record) {
                    if ($record->unseenSince === 0 && in_array($site, array_map('strval', (array)($record->installed['sites'] ?? [])), true)) {
                        $record->unseenSince = time();
                        $data->put($record);
                    }
                }
            });
        }
    }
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
