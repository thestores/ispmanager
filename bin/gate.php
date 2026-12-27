<?php

declare(strict_types=1);

/**
 * /mancgi/autoinstallssl. ISPmanager starts this as ROOT for anybody who asks and checks no sign-in, so nothing
 * happens here before Gate has named the visitor. A customer's page is then made by bin/user.php running as that
 * customer; the overview of a reseller or a further administrator by bin/overview.php running as nobody. Root itself only checks, answers the short
 * list of questions in Rights, and puts the frame around the result. Only root's own pages (settings,
 * log, updates: AdminApp) are made by root, from the plugin's own files.
 */

use SslPlugin\I18n\Lang;
use SslPlugin\Ispmanager\Accounts;
use SslPlugin\Ispmanager\AdminApp;
use SslPlugin\Ispmanager\Gate;
use SslPlugin\Ispmanager\Page;
use SslPlugin\Ispmanager\Plugin;
use SslPlugin\Ispmanager\Rights;
use SslPlugin\Ispmanager\Worker;
use SslPlugin\View\View;
use SslPlugin\Web\AfterPost;
use SslPlugin\Web\FormGuard;

const MAX_POST = 262144;

require_once dirname(__DIR__) . '/core/src/Ispmanager/posix_functions.php';
if (PHP_SAPI !== 'cli' || posix_geteuid() !== 0) {
    exit(1);
}
umask(077);
require dirname(__DIR__) . '/core/src/Autoload.php';
Plugin::boot();
$env    = static fn (string $name): string => (string)getenv($name);
$host   = $env('HTTP_HOST');
$closed = static fn (): string => Page::notice('Please open AutoInstall SSL again', 'Your sign-in could not be confirmed, or it has ended. Reload this page in your browser, or sign in to ISPmanager and open AutoInstall SSL from the menu.', $host);

try {
    parse_str($env('QUERY_STRING'), $query);
    $gate = new Gate();
    if (isset($query['t'])) {
        $cookie = $env('REQUEST_METHOD') === 'GET' ? $gate->enter(is_string($query['t']) ? $query['t'] : '', $env('REMOTE_ADDR')) : '';
        echo $cookie === '' ? $closed() : Page::goTo(Plugin::PAGE, $host, $cookie);
        exit(0);
    }
    $visitor = $gate->visitor(Gate::cookie($env('HTTP_COOKIE')));
    if ($visitor === null) {
        echo $closed();
        exit(0);
    }
    Plugin::boot($visitor['language']);
    $method = $env('REQUEST_METHOD') === 'POST' ? 'POST' : 'GET';
    $post   = [];
    if ($method === 'POST') {
        // our own forms only: the browser says where a form comes from (and each form carries its own mark, FormGuard)
        $site   = $env('HTTP_SEC_FETCH_SITE');
        $origin = $env('HTTP_ORIGIN');
        $length = $env('CONTENT_LENGTH');
        if (($site !== '' && $site !== 'same-origin') || ($origin !== '' && $origin !== 'https://' . $host) || !ctype_digit($length) || (int)$length > MAX_POST
            || !str_starts_with(strtolower($env('CONTENT_TYPE')), 'application/x-www-form-urlencoded')) {
            echo Page::notice('Nothing was changed', 'This form cannot be accepted. Go back and repeat the step.', $host, true);
            exit(0);
        }
        $raw = '';
        while (strlen($raw) < (int)$length && !feof(STDIN)) {
            $raw .= (string)fread(STDIN, (int)$length - strlen($raw));
        }
        parse_str($raw, $post);
    }

    if ($visitor['level'] >= Plugin::LEVEL_ROOT) {
        Plugin::boot(); // these pages are in English
        $guard = new FormGuard($visitor['secret'], $visitor['user']);
        $app   = new AdminApp($guard, new View(dirname(__DIR__) . '/core/templates', ['self' => Plugin::PAGE, 'guard' => $guard]), $visitor['user']);
        $after = new AfterPost(Plugin::DATA, $visitor['secret'] . '|' . $visitor['user']);
        $file  = $app->diagnostics($method, $query);
        if ($file !== null) {
            echo Page::file($file['name'], $file['type'], $file['body']);
            exit(0);
        }
        // the page a form produced is kept for one view, so a reload never sends the form again
        $html = $method === 'GET' ? $after->take($query[AfterPost::PARAM] ?? null) : null;
        unset($query[AfterPost::PARAM]);
        $html ??= $app->handle($method, $query, $post);
        $id     = $method === 'POST' ? $after->keep($html) : '';
        echo $id !== '' ? Page::goTo(AfterPost::url(Plugin::PAGE, $query, $id), $host)
            : Page::html($html, $host, true, ($query['page'] ?? '') === 'settings' ? (string)file_get_contents(dirname(__DIR__) . '/core/templates/ispmanager/logo.js') : '');
        exit(0);
    }

    $request = ['method' => $method, 'query' => $query, 'post' => $post, 'secret' => $visitor['secret'], 'user' => $visitor['user'], 'language' => $visitor['language']];
    $wide    = $visitor['level'] > Plugin::LEVEL_USER;
    if (!$wide) {
        $run = Worker::run($visitor['user'], Plugin::php('user.php'), [], (string)json_encode($request, JSON_INVALID_UTF8_SUBSTITUTE), microtime(true) + 290, (new Rights($visitor['user']))->answer(...));
    } else {
        $request['all']      = $visitor['level'] >= Plugin::LEVEL_ADMIN;
        $request['overview'] = Accounts::overview($request['all'] ? '' : $visitor['user']);
        $run = Worker::run('nobody', Plugin::php('overview.php'), ['HOME' => '/'], (string)json_encode($request, JSON_INVALID_UTF8_SUBSTITUTE), microtime(true) + 60, null);
    }
    if (trim($run['err']) !== '') {
        Plugin::log('page of ' . $visitor['user'] . ': ' . trim($run['err']), 'error');
    }
    $result = json_decode($run['out'], true);
    $body   = is_array($result) && is_string($result['body'] ?? null) ? base64_decode($result['body'], true) : false;
    $type   = is_array($result) ? ($result['type'] ?? '') : '';
    if ($type === 'file' && is_string($body) && preg_match('/^[A-Za-z0-9*][A-Za-z0-9._*-]{0,150}$/D', (string)($result['name'] ?? '')) === 1
        && preg_match('#^[a-z]+/[a-z0-9.+-]{1,60}$#D', (string)($result['mime'] ?? '')) === 1) {
        echo Page::file($result['name'], $result['mime'], $body);
    } elseif ($type === 'shown' && $method === 'POST' && preg_match('/^[A-Za-z0-9=&%._~*-]{1,2000}$/D', (string)($result['query'] ?? '')) === 1) {
        echo Page::goTo(Plugin::PAGE . '?' . $result['query'], $host);
    } elseif ($type === 'html' && is_string($body)) {
        echo Page::html($body, $host, $wide);
    } else {
        if ($run['status'] !== 'done' || $run['err'] === '') {
            Plugin::log('page of ' . $visitor['user'] . ': no page (' . $run['status'] . ')', 'error');
        }
        echo Page::notice(Lang::t('Something went wrong'), Lang::t('The page could not be shown.'), $host, true);
    }
} catch (Throwable $e) {
    Plugin::log('page: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine(), 'error');
    echo "Content-Type: text/html; charset=utf-8\r\nCache-Control: no-store\r\n\r\nThe page could not be shown.";
}
