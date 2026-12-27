<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

/**
 * What the plugin needs of PHP's posix extension, for a PHP that comes without it (ISPmanager's own PHP on AlmaLinux).
 * posix.php offers these under the usual names. "Who am I" decides between root's work and a customer's, so an answer
 * that cannot be read stops the program.
 */
final class Posix
{
    /** The effective user, from the kernel's own record of this process. */
    public static function geteuid(string $status = '/proc/self/status'): int
    {
        $text = @file_get_contents($status);
        if (!is_string($text) || preg_match('/^Uid:\t\d+\t(\d+)\t/m', $text, $m) !== 1) {
            throw new \RuntimeException('AutoInstall SSL could not read which user it runs as.');
        }

        return (int)$m[1];
    }

    /** @return array{name:string,passwd:string,uid:int,gid:int,gecos:string,dir:string,shell:string}|false */
    public static function getpwnam(string $name): array|false
    {
        $row = self::account($name);

        return $row !== false && $row['name'] === $name ? $row : false;
    }

    /** @return array{name:string,passwd:string,uid:int,gid:int,gecos:string,dir:string,shell:string}|false */
    public static function getpwuid(int $uid): array|false
    {
        $row = self::account((string)$uid);

        return $row !== false && $row['uid'] === $uid ? $row : false;
    }

    public static function kill(int $pid, int $signal): bool
    {
        // 0, 1 and -1 would reach far more than one job
        return abs($pid) > 1 && $signal > 0 && self::run(['/usr/bin/kill', '-s', (string)$signal, '--', (string)$pid]) !== null;
    }

    /** @return array{name:string,passwd:string,uid:int,gid:int,gecos:string,dir:string,shell:string}|false */
    private static function account(string $key): array|false
    {
        if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}$/D', $key) !== 1) {
            return false;
        }
        $part = explode(':', rtrim((string)self::run(['/usr/bin/getent', 'passwd', $key]), "\n"));
        if (count($part) !== 7 || !ctype_digit($part[2]) || !ctype_digit($part[3])) {
            return false;
        }

        return ['name' => $part[0], 'passwd' => $part[1], 'uid' => (int)$part[2], 'gid' => (int)$part[3], 'gecos' => $part[4], 'dir' => $part[5], 'shell' => $part[6]];
    }

    /** @param string[] $command */
    private static function run(array $command): ?string
    {
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/', ['PATH' => '/usr/bin:/bin', 'LANG' => 'C']);
        if (!is_resource($process)) {
            return null;
        }
        $out = (string)stream_get_contents($pipes[1], 65536);
        fclose($pipes[1]);

        return proc_close($process) === 0 ? $out : null;
    }
}
