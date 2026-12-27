<?php

declare(strict_types=1);

/**
 * Started by ISPmanager (as root) when a signed-in account opens AutoInstall SSL: reads the panel's page as XML on
 * standard input and adds the address of the plugin's page with a one-time ticket (see SslPlugin\Ispmanager\Gate).
 * Whatever goes wrong, the panel gets its page back unchanged.
 */

use SslPlugin\Ispmanager\Gate;
use SslPlugin\Ispmanager\PanelApi;
use SslPlugin\Ispmanager\Plugin;

$xml = (string)stream_get_contents(STDIN);
require_once dirname(__DIR__) . '/core/src/Ispmanager/posix_functions.php';
if (PHP_SAPI !== 'cli' || posix_geteuid() !== 0) {
    echo $xml;
    exit(0);
}
try {
    require dirname(__DIR__) . '/core/src/Autoload.php';
    $user = (string)getenv('AUTH_USER');
    $end  = strrpos($xml, '</doc>');
    if ((string)getenv('PARAM_func') === Plugin::ID && $end !== false && Plugin::validUser($user)) {
        $address = getenv('SERVER_ADDR') . ':' . getenv('SERVER_PORT');
        if (PanelApi::validAddress($address) && $address !== PanelApi::address()) {
            @file_put_contents(Plugin::DATA . '/panel-address', $address . "\n", LOCK_EX);
        }
        $ticket = (new Gate())->ticket(Gate::panelSession((string)getenv('HTTP_COOKIE')), $user, (string)getenv('REMOTE_ADDR'));
        // without a ticket the page opens and says that the sign-in could not be confirmed
        $xml = substr($xml, 0, $end) . '<page>' . Plugin::PAGE . '?t=' . ($ticket !== '' ? $ticket : 'none') . '</page>' . substr($xml, $end);
    }
} catch (Throwable $e) {
    error_log('autoinstallssl open: ' . get_class($e) . ': ' . $e->getMessage());
}
echo $xml;
