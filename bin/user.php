<?php

declare(strict_types=1);

/**
 * A customer's page, running as that customer (never as root), started by bin/gate.php. The request comes as JSON on
 * standard input, the result goes to standard output as JSON: a page, a file, or "shown" (a form was handled and its
 * page is kept for one view, so a reload never sends the form again). What happens is decided by the shared core.
 */

use SslPlugin\Config;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\I18n\Lang;
use SslPlugin\Ispmanager\Channel;
use SslPlugin\Ispmanager\Panel;
use SslPlugin\Ispmanager\Plugin;
use SslPlugin\Panel\WebLook;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;
use SslPlugin\Support\ActivityLog;
use SslPlugin\View\View;
use SslPlugin\Web\AfterPost;
use SslPlugin\Web\App;
use SslPlugin\Web\FormGuard;

require_once dirname(__DIR__) . '/core/src/Ispmanager/posix_functions.php';
if (PHP_SAPI !== 'cli' || posix_geteuid() === 0) {
    exit(1);
}
require dirname(__DIR__) . '/core/src/Autoload.php';
$request = json_decode((string)stream_get_contents(STDIN), true);
$account = posix_getpwuid(posix_geteuid());
if (!is_array($request) || !is_array($account) || $account['name'] !== ($request['user'] ?? null)) {
    exit(1);
}
$answer = static function (array $result): never {
    echo json_encode($result, JSON_UNESCAPED_SLASHES);
    exit(0);
};
Plugin::boot((string)$request['language']);
$query  = (array)$request['query'];
$post   = (array)$request['post'];
$method = (string)$request['method'];
$core   = dirname(__DIR__) . '/core';
$guard  = new FormGuard((string)$request['secret'], $account['name']);
$view   = new View($core . '/templates', ['self' => Plugin::PAGE, 'guard' => $guard]);

try {
    $config  = Config::load(Plugin::CONFIG);
    $store   = new AccountStore($account['dir'], ServerId::current());
    $after   = new AfterPost($store->directory(), $request['secret'] . '|' . $account['name']);
    $kept    = $method === 'GET' ? $after->take($query[AfterPost::PARAM] ?? null) : null;
    if ($kept !== null) {
        $answer(['type' => 'html', 'body' => base64_encode($kept)]);
    }
    unset($query[AfterPost::PARAM]);
    $channel = new Channel();
    $app     = new App($store, new Client(new CurlTransport(), $config->environment(), (new ActivityLog($store->directory()))->gateway(...), $channel), $config, $guard, $view, new Panel($channel, $account['dir'], $store->directory()), WebLook::fetch(...));
    $app->offersDownloads = true;
    $file    = $app->download($method, $query, $post);
    if ($file !== null) {
        $answer(['type' => 'file', 'name' => $file['name'], 'mime' => strtok($file['type'], ';'), 'body' => base64_encode($file['body'])]);
    }
    $html = $app->handle($method, $query, $post);
    if ($method === 'POST') {
        try {
            $store->prepare(); // the folder the page is kept in; the first form may have to make it
            $id = $after->keep($html);
        } catch (Throwable) {
            $id = '';
        }
        if ($id !== '') {
            $answer(['type' => 'shown', 'query' => substr(AfterPost::url('', $query, $id), 1)]);
        }
    }
    $answer(['type' => 'html', 'body' => base64_encode($html)]);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
    $answer(['type' => 'html', 'body' => base64_encode($view->render('cpanel/problem', ['title' => Lang::t('Something went wrong'), 'text' => Lang::t('The page could not be shown.'), 'code' => 'PAGE']))]);
}
