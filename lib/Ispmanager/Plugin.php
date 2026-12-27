<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

use SslPlugin\I18n\Lang;
use SslPlugin\Panel\PanelName;

/**
 * Where the plugin lives and what it tells the shared core about the panel.
 *
 *   /usr/local/autoinstallssl/              root's, readable by everyone
 *     bin/                                  gate.php and open.php (root, started by the panel), user.php and
 *                                           overview.php (never root), scheduler.php (root, cron), job.php (as a user)
 *     core/                                 the shared core with this adapter (core/src/Ispmanager)
 *     data/                                 config.json (0644); index.json, job.log, credentials.json, relay/ (root only)
 *   /usr/local/mgr5/etc/xml/ispmgr_mod_autoinstallssl.xml    the menu entry and the page
 *   /usr/local/mgr5/addon/autoinstallssl                     starts bin/open.php
 *   /usr/local/mgr5/addon/autoinstallssl_event               the panel's events: starts bin/event.php in the background
 *   /usr/local/mgr5/cgi/autoinstallssl                       starts bin/gate.php
 *   /run/autoinstallssl/                    tickets, page sessions, the panel sessions of the customers' processes
 */
final class Plugin
{
    public const ID          = 'autoinstallssl';
    public const DIR         = '/usr/local/autoinstallssl';
    public const DATA        = self::DIR . '/data';
    public const CONFIG      = self::DATA . '/config.json';
    public const INDEX       = self::DATA . '/index.json';
    public const LOG         = self::DATA . '/job.log';
    public const CREDENTIALS = self::DATA . '/credentials.json';
    public const RELAY       = self::DATA . '/relay';
    public const RUN         = '/run/' . self::ID;
    public const PAGE        = '/mancgi/' . self::ID;
    public const MGRCTL      = '/usr/local/mgr5/sbin/mgrctl';

    /** ISPmanager's account levels */
    public const LEVEL_USER     = 16;
    public const LEVEL_RESELLER = 24;
    /** further administrators: they see every customer, but settings and updates are root's */
    public const LEVEL_ADMIN    = 29;
    public const LEVEL_ROOT     = 30;

    public static function boot(string $language = 'en'): void
    {
        Lang::use($language);
        PanelName::set('ISPmanager');
        PanelName::setKeyPlace(Lang::t('under SSL certificates, added together with its certificate (ISPmanager takes no key on its own)'));
    }

    public static function version(): string
    {
        $text = trim((string)@file_get_contents(self::DIR . '/VERSION'));

        return preg_match('/^[0-9A-Za-z.+-]{1,40}$/D', $text) === 1 ? $text : 'unknown';
    }

    /** The command that starts one of the plugin's scripts with the PHP the installer found. @return string[] */
    public static function php(string $script): array
    {
        return array_merge([PHP_BINARY], self::INI, [self::DIR . '/bin/' . $script]);
    }

    /** the server's php.ini may load code or restrict functions for websites; neither concerns the plugin */
    public const INI = ['-d', 'auto_prepend_file=', '-d', 'auto_append_file=', '-d', 'open_basedir=', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log='];

    /** A name ISPmanager gives an account; also safe as a file name and as a command argument. */
    public static function validUser(string $user): bool
    {
        return preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}$/D', $user) === 1 && !str_contains($user, '..');
    }

    /** The root side of Gateway calls for TheSSLStore tokens: only root reads the API credentials. */
    public static function relay(): \SslPlugin\Gateway\Relay
    {
        if (!is_dir(self::RELAY)) {
            @mkdir(self::RELAY, 0700, true);
        }

        return new \SslPlugin\Gateway\Relay(new \SslPlugin\Gateway\CurlTransport(), \SslPlugin\Config::load(self::CONFIG)->environment(), \SslPlugin\Gateway\Credentials::load(self::CREDENTIALS), self::RELAY);
    }

    /** One line in the plugin's log (root only); $kind is run or error. */
    public static function log(string $line, string $kind = 'run'): void
    {
        if (posix_geteuid() !== 0) {
            return;
        }
        $text = gmdate('Y-m-d H:i:s') . ' ' . ($kind === 'error' ? 'error' : 'run') . ' ' . substr((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $line), 0, 1000) . "\n";
        @file_put_contents(self::LOG, $text, FILE_APPEND | LOCK_EX);
        @chmod(self::LOG, 0600);
        if ((int)@filesize(self::LOG) > 2097152) {
            @rename(self::LOG, self::LOG . '.1');
        }
    }

    /**
     * The log's latest lines, newest first.
     *
     * @return array<int,array{time:string,kind:string,text:string}>
     */
    public static function tail(int $lines, bool $problems = false, string $log = self::LOG): array
    {
        $out = [];
        foreach (array_reverse(@file($log, FILE_IGNORE_NEW_LINES) ?: []) as $line) {
            if (preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d) (run|error) (.*)$/', $line, $m) === 1 && (!$problems || $m[2] === 'error')) {
                $out[] = ['time' => $m[1], 'kind' => $m[2], 'text' => $m[3]];
                if (count($out) >= $lines) {
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Starts one of the plugin's scripts as root, detached from the caller (an update replaces the caller's own files).
     *
     * @param string[] $args
     */
    public static function background(string $script, array $args): bool
    {
        if (posix_geteuid() !== 0) {
            return false;
        }
        exec('/usr/bin/setsid ' . implode(' ', array_map(escapeshellarg(...), array_merge(self::php($script), $args))) . ' </dev/null >/dev/null 2>&1 &', $out, $code);

        return $code === 0;
    }
}
