<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

/**
 * Root starts one of the plugin's scripts as another account (runuser, clean environment) and answers its questions:
 *
 *   standard input    the request (JSON), then closed        descriptor 3   the script's questions, one JSON a line
 *   standard output   the script's result                    descriptor 4   root's answers, one JSON a line
 *
 * What may be asked is decided by the $answer closure (Rights). The script and everything it starts run in a process
 * group of their own that is stopped at the deadline.
 */
final class Worker
{
    public const MAX_OUT  = 8388608;
    public const MAX_ASK  = 1048576;
    public const MAX_ERR  = 16384;
    /** questions one run may ask (a customer with many websites asks a few per website) */
    public const MAX_ASKS = 20000;

    /**
     * @param string[] $command
     * @param array<string,string> $env
     * @param \Closure(array<string,mixed>):array<string,mixed>|null $answer null = no questions
     * @return array{status:string,out:string,err:string,code:int} status: done, timeout, too_big, not_started
     */
    public static function run(string $user, array $command, array $env, string $input, float $deadline, ?\Closure $answer): array
    {
        $runAs   = is_executable('/usr/sbin/runuser') ? '/usr/sbin/runuser' : '/sbin/runuser';
        $account = Plugin::validUser($user) ? posix_getpwnam($user) : false;
        if ($account === false || $account['uid'] === 0 || !is_executable($runAs) || !is_executable('/usr/bin/setsid')) {
            return ['status' => 'not_started', 'out' => '', 'err' => 'the account cannot run the plugin', 'code' => -1];
        }
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        if ($answer !== null) {
            $spec += [3 => ['pipe', 'w'], 4 => ['pipe', 'r']];
        }
        $env    += ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'HOME' => $account['dir'], 'USER' => $user, 'LOGNAME' => $user, 'LANG' => 'C'];
        $process = proc_open(array_merge(['/usr/bin/setsid', $runAs, '-u', $user, '--'], $command), $spec, $pipes, '/', $env);
        if (!is_resource($process)) {
            return ['status' => 'not_started', 'out' => '', 'err' => 'the script could not be started', 'code' => -1];
        }
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $out    = '';
        $err    = '';
        $ask    = '';
        $asked  = 0;
        $send   = [0 => $input, 4 => ''];
        $status = 'done';
        $open   = array_filter([1 => $pipes[1], 2 => $pipes[2], 3 => $pipes[3] ?? null]);
        while ($open !== []) {
            $read  = $open;
            $write = [];
            foreach ($send as $n => $text) {
                if ($text !== '' && isset($pipes[$n]) && is_resource($pipes[$n])) {
                    $write[$n] = $pipes[$n];
                }
            }
            if ($send[0] === '' && is_resource($pipes[0])) {
                fclose($pipes[0]);
            }
            $none = null;
            if (@stream_select($read, $write, $none, 0, 500000) === false) {
                usleep(50000);
                $read = $write = [];
            }
            foreach ($write as $n => $pipe) {
                $n    = (int)array_search($pipe, $pipes, true);
                $sent = @fwrite($pipe, substr($send[$n], 0, 65536));
                if ($sent === false) {
                    $send[$n] = ''; // it stopped listening; its result is read below
                } else {
                    $send[$n] = substr($send[$n], $sent);
                }
            }
            foreach ($read as $pipe) {
                $n     = (int)array_search($pipe, $pipes, true);
                $chunk = (string)fread($pipe, 65536);
                if ($chunk === '' && feof($pipe)) {
                    unset($open[$n]);
                    continue;
                }
                if ($n === 1) {
                    $out .= $chunk;
                } elseif ($n === 2) {
                    $err = strlen($err) >= self::MAX_ERR ? $err : $err . $chunk;
                } else {
                    $ask .= $chunk;
                }
            }
            while ($answer !== null && ($end = strpos($ask, "\n")) !== false) {
                $line     = json_decode(substr($ask, 0, $end), true);
                $ask      = substr($ask, $end + 1);
                $reply    = is_array($line) && ++$asked <= self::MAX_ASKS ? $answer($line) : ['ok' => false, 'error' => 'not allowed'];
                $send[4] .= json_encode($reply, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            }
            if (strlen($out) > self::MAX_OUT || strlen($ask) > self::MAX_ASK) {
                $status = 'too_big';
                break;
            }
            if (microtime(true) >= $deadline) {
                $status = 'timeout';
                break;
            }
            if (!isset($open[1]) && !proc_get_status($process)['running']) {
                break; // something it left behind holds a pipe: its result is complete
            }
        }
        $state = proc_get_status($process);
        if ($status !== 'done') {
            if ($state['pid'] > 1) {
                @posix_kill(-$state['pid'], 9);
            }
            proc_terminate($process, 9);
        }
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $code = proc_close($process);

        return ['status' => $status, 'out' => $status === 'done' ? $out : '', 'err' => substr($err, 0, self::MAX_ERR), 'code' => $state['running'] ? $code : (int)$state['exitcode']];
    }
}
