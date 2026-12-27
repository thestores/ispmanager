<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

use SslPlugin\Gateway\Credentials;
use SslPlugin\Gateway\Environment;
use SslPlugin\Whm\Overview;

/**
 * One text file the hosting provider can send to support. Nothing secret goes in: no tokens, keys or credentials, and
 * of addresses and links only whether they are set.
 */
final class Diagnostics
{
    /** @return array<string,string> */
    public static function server(): array
    {
        $os = @parse_ini_string((string)@file_get_contents('/etc/os-release'), false, INI_SCANNER_RAW) ?: [];
        $process = proc_open(['/usr/bin/timeout', '10', '/usr/local/mgr5/bin/core', 'ispmgr', '-V'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/');
        $panel   = is_resource($process) ? trim((string)stream_get_contents($pipes[1], 200)) : '';
        if (is_resource($process)) {
            fclose($pipes[1]);
            proc_close($process);
        }

        return [
            'ISPmanager'       => $panel !== '' ? $panel : 'unknown',
            'PHP'              => PHP_VERSION . ' (' . PHP_BINARY . ')',
            'System'           => trim((string)($os['PRETTY_NAME'] ?? 'unknown'), '"'),
            'Panel address'    => PanelApi::address() !== '' ? 'known' : 'MISSING (open the plugin from the panel menu once)',
            'Scheduler entry'  => is_file('/etc/cron.d/' . Plugin::ID) ? 'in place' : 'MISSING (run the installer again)',
            'Panel events'     => is_executable('/usr/local/mgr5/addon/' . Plugin::ID . '_event') ? 'in place' : 'MISSING (run the installer again)',
            'Mail program'     => is_executable('/usr/sbin/sendmail') ? 'in place' : 'MISSING (alert e-mails cannot be sent)',
            'Signature checks' => \SslPlugin\Update\Signature::available() ? 'possible' : 'NOT POSSIBLE (updates by hand only)',
        ];
    }

    /**
     * @param array<string,string> $server
     * @param array<string,string> $settings
     * @param array<int,array{time:string,kind:string,text:string}> $problems newest first
     * @param array<string,mixed> $update Updater::state()
     */
    public static function text(array $server, array $settings, Credentials $credentials, Overview $overview, array $problems, array $update, ?int $now = null): string
    {
        $now ??= time();
        $when = static fn (int $t): string => $t > 0 ? gmdate('Y-m-d H:i', $t) . ' UTC' : 'never';
        $set  = static fn (string $key): string => ($settings[$key] ?? '') !== '' ? 'set' : 'not set';
        $line = static fn (string $name, string $value): string => str_pad($name . ':', 20) . $value;
        $out  = ['AutoInstall SSL for ISPmanager: diagnostics', $line('Created', $when($now)), $line('Plugin version', Plugin::version()), '', '== Server'];
        foreach ($server as $name => $value) {
            $out[] = $line($name, $value);
        }
        $late  = $overview->writtenAt > 0 && $now - $overview->writtenAt > 3600;
        $out[] = $line('Last run ended', $when($overview->writtenAt) . ($late ? ' (LATE: check cron)' : ''));
        $out[] = $line('Last update check', $when((int)($update['checked_at'] ?? 0)) . (($update['check_error'] ?? '') !== '' ? ': ' . $update['check_error'] : ''));
        $out[] = $line('Last update', is_array($update['last'] ?? null) ? $when((int)($update['last']['at'] ?? 0)) . ': ' . ($update['last']['message'] ?? '') : 'none');
        array_push($out, '', '== Settings', $line('Test mode', ($settings['environment'] ?? '') === 'sandbox' ? 'ON' : 'off'),
            $line('API credentials', 'live ' . ($credentials->pair(Environment::PRODUCTION) !== null ? 'saved' : 'not saved') . ', test ' . ($credentials->pair(Environment::SANDBOX) !== null ? 'saved' : 'not saved')),
            $line('E-mail alerts', ($settings['alerts'] ?? 'on') . ', copy address ' . $set('alert_copy')),
            $line('DNS to e-mail', 'after ' . ($settings['dns_email_hours'] ?? '') . ' h, wildcard after ' . ($settings['wildcard_dns_email_minutes'] ?? '') . ' min (0 = never)'),
            $line('Branding', 'name ' . $set('brand_name') . ', logo ' . $set('logo') . ', colour ' . $set('accent_colour')),
            $line('Links', 'support ' . $set('support_url') . ', renewal ' . $set('renewal_url')),
            $line('Updates', ($settings['updates'] ?? '') === 'auto' ? 'automatic' : 'by hand'));
        $c = $overview->counts;
        array_push($out, '', '== Certificates (' . $c['certificates'] . ' of ' . $c['accounts'] . ' customers: ' . $c['active'] . ' active, ' . $c['progress'] . ' in progress, ' . $c['problems'] . ' need attention)');
        foreach ($overview->rows as $row) {
            $out[] = implode("\t", [(string)$row['account'], (string)$row['name'], (string)$row['label'], 'ends ' . $when((int)$row['not_after']), 'read ' . $when((int)$row['checked_at']), (string)$row['problem']]);
        }
        array_push($out, '', '== Recent problems (newest first)');
        foreach ($problems as $problem) {
            $out[] = $problem['time'] . '  ' . $problem['text'];
        }

        return implode("\n", $problems === [] ? [...$out, 'none'] : $out) . "\n";
    }
}
