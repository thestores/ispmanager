<?php

declare(strict_types=1);

// Loaded first by every program in bin/: the posix functions the plugin uses, where PHP has no posix extension.

if (!function_exists('posix_geteuid')) {
    require_once __DIR__ . '/Posix.php';

    function posix_geteuid(): int
    {
        return \SslPlugin\Ispmanager\Posix::geteuid();
    }

    function posix_getpwnam(string $username): array|false
    {
        return \SslPlugin\Ispmanager\Posix::getpwnam($username);
    }

    function posix_getpwuid(int $user_id): array|false
    {
        return \SslPlugin\Ispmanager\Posix::getpwuid($user_id);
    }

    function posix_kill(int $process_id, int $signal): bool
    {
        return \SslPlugin\Ispmanager\Posix::kill($process_id, $signal);
    }
}
