<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

/**
 * Root's own questions to ISPmanager through its command line tool. Other users of the server can read the arguments of
 * a running command, so a secret value goes in $secret (handed over in the environment, which only root can read);
 * private keys and customers' calls go through PanelApi.
 */
final class Mgr
{
    /**
     * @param array<string,string> $params
     * @param array<string,string> $secret params that must not be seen on the command line
     * @return array<mixed>|null the panel's answer, null when it refused or did not answer
     */
    public static function call(string $function, array $params = [], int $timeout = 20, array $secret = []): ?array
    {
        $start = self::command($function, $params, $timeout, $secret);
        if ($start === null) {
            return null;
        }
        [$command, $env] = $start;
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/', $env);
        if (!is_resource($process)) {
            return null;
        }
        $out = (string)stream_get_contents($pipes[1], 16777216);
        fclose($pipes[1]);
        if (proc_close($process) !== 0) {
            return null;
        }
        if (trim($out) === '') {
            return [];
        }
        $data = json_decode($out, true);

        return is_array($data) && !isset($data['error']) ? $data : null;
    }

    /**
     * @param array<string,string> $params
     * @param array<string,string> $secret
     * @return array{0:string[],1:array<string,string>}|null the command and its environment, null for a value that cannot be handed over
     */
    public static function command(string $function, array $params, int $timeout, array $secret): ?array
    {
        $command = ['/usr/bin/timeout', (string)$timeout, Plugin::MGRCTL, '-m', 'ispmgr', '-o', 'JSONdata'];
        $env     = ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C'];
        foreach ($params + $secret as $name => $value) {
            if (preg_match('/[\x00-\x1f]/', $name . $value) === 1) {
                return null;
            }
        }
        foreach (array_keys($secret) as $n => $name) {
            $env['AIS_VALUE_' . $n] = $secret[$name];
            array_push($command, '-e', $name . '=$AIS_VALUE_' . $n);
        }
        $command[] = $function;
        foreach ($params as $name => $value) {
            $command[] = $name . '=' . $value;
        }

        return [$command, $env];
    }

    /**
     * The panel's active sign-ins. Asked as root and not with the visitor's own session, because a visitor may have
     * tied the session to their IP address: the panel would then refuse it from here although it is valid.
     *
     * @return array{user:string,level:int}|null null when nobody is signed in with this session (any more)
     */
    public static function session(string $id): ?array
    {
        if (!self::validSession($id)) {
            return null;
        }
        foreach (self::call('session') ?? [] as $row) {
            if (is_array($row) && hash_equals($id, (string)($row['id'] ?? ''))) {
                $user  = (string)($row['name'] ?? '');
                $level = (int)($row['level'] ?? 0);

                return Plugin::validUser($user) && $level >= Plugin::LEVEL_USER ? ['user' => $user, 'level' => $level] : null;
            }
        }

        return null;
    }

    public static function validSession(string $id): bool
    {
        return preg_match('/^[0-9a-f]{16,64}$/D', $id) === 1;
    }

    /**
     * The hosting accounts: name => reseller who owns it ('' for the administrators) and whether it is active.
     *
     * @return array<string,array{owner:string,active:bool}>|null null when the panel did not answer
     */
    public static function users(): ?array
    {
        $rows = self::call('user');
        if ($rows === null) {
            return null;
        }
        $out = [];
        foreach ($rows as $row) {
            $name = is_array($row) ? (string)($row['name'] ?? '') : '';
            if (!Plugin::validUser($name)) {
                continue;
            }
            $owner      = (string)($row['owner'] ?? '');
            $out[$name] = ['owner' => Plugin::validUser($owner) ? $owner : '', 'active' => ($row['active'] ?? '') === 'on'];
        }

        return $out;
    }

    /** The account's language in the panel. */
    public static function language(string $user): string
    {
        $lang = (string)((self::call('usrparam', ['su' => $user]) ?? [])['lang'] ?? 'en');

        return preg_match('/^[A-Za-z]{2}(_[A-Za-z]{2})?$/D', $lang) === 1 ? $lang : 'en';
    }
}
