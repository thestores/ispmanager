<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

/**
 * Root side: calls ISPmanager's web API AS one customer, so the panel itself decides what the customer may do.
 *
 * Root asks the panel for a session of that customer (a one-time key, exchanged at once) and keeps it here. It is
 * never the visitor's own session and never reaches the customer's process: when an administrator is signed in "as"
 * a customer, the visitor's session can lead back to the administrator, and other programs of the customer could
 * read it from the process. Values go in the body of the request, never on a command line.
 */
final class PanelApi
{
    /** the panel hands it to its event (scripts/event.sh), which then knows the change was the plugin's own; it drops unknown fields */
    public const AGENT = 'AutoInstallSSL-plugin';
    public const NOT_DONE = 'not done';
    private const KEEP = 1800; // the panel ends an idle session after an hour by default

    private readonly string $folder;

    public function __construct(private readonly string $user, string $run = Plugin::RUN)
    {
        if (!Plugin::validUser($user)) {
            throw new ApiException('Unknown account.');
        }
        $this->folder = $run . '/api';
    }

    /**
     * @param array<string,string> $params
     * @return array{ok:bool,data?:array<mixed>,error?:string}
     */
    public function call(string $function, array $params, bool $write): array
    {
        for ($try = 0; $try < 2; $try++) {
            $session = $this->session($try > 0);
            if ($session === '') {
                return ['ok' => false, 'error' => 'no session'];
            }
            $answer = $this->post(['auth' => $session, 'func' => $function, 'out' => $write ? 'json' : 'JSONdata', 'lang' => 'en'] + $params);
            if ($answer === null) {
                return ['ok' => false, 'error' => 'no answer'];
            }
            $error = $write ? ($answer['doc']['error'] ?? null) : ($answer['error'] ?? null);
            if ($error === null) {
                return $write && !self::done($function, $answer) ? ['ok' => false, 'error' => self::NOT_DONE] : ['ok' => true, 'data' => $write ? [] : $answer];
            }
            // a session the panel ended (restart, settings changed) is refused before anything is done
            $code   = (string)(is_array($error) ? ($error['$type'] ?? $error['code'] ?? '') : '');
            $object = (string)(is_array($error) ? ($error['$object'] ?? $error['obj'] ?? '') : '');
            if ($try === 0 && (($code === 'access' && $object === 'function') || $code === 'auth')) {
                continue;
            }
            $text = is_array($error) && is_array($error['msg'] ?? null) ? (string)($error['msg']['$'] ?? '') : '';

            return ['ok' => false, 'error' => $text !== '' ? mb_substr(trim((string)preg_replace('/\s+/', ' ', strip_tags($text))), 0, 300) : 'refused'];
        }

        return ['ok' => false, 'error' => 'refused'];
    }

    private function session(bool $fresh): string
    {
        $file = $this->folder . '/' . $this->user . '.json';
        $json = new JsonFile($file);
        if (!$fresh) {
            $known = $json->read();
            if (Mgr::validSession((string)($known['id'] ?? '')) && time() - (int)($known['used'] ?? 0) < self::KEEP) {
                if (time() - (int)$known['used'] > 60) {
                    $json->write(['id' => $known['id'], 'used' => time()]);
                }

                return (string)$known['id'];
            }
        }
        $key = bin2hex(random_bytes(24));
        // never as an argument: another user of the server could read it there and use it before the next line does
        if (Mgr::call('session.newkey', ['username' => $this->user], 20, ['key' => $key]) === null) {
            return '';
        }
        $answer = $this->post(['func' => 'auth', 'username' => $this->user, 'key' => $key, 'out' => 'json']);
        $id     = (string)($answer['doc']['auth']['$id'] ?? $answer['doc']['auth']['$'] ?? '');
        if (!Mgr::validSession($id) || (Mgr::session($id)['user'] ?? '') !== $this->user) {
            return '';
        }
        if (!is_dir($this->folder)) {
            @mkdir($this->folder, 0700, true);
        }
        $json->write(['id' => $id, 'used' => time()]);

        return $id;
    }

    /** @param array<string,string> $fields @return array<mixed>|null */
    /**
     * Whether the panel really did what was asked. Its answer names the function it ran. A panel without an active
     * licence answers 200 with an empty document, or names its licence page, and changes nothing.
     *
     * @param array<mixed> $answer
     */
    public static function done(string $function, array $answer): bool
    {
        return is_array($answer['doc'] ?? null) && ($answer['doc']['$func'] ?? '') === $function;
    }

    private function post(array $fields): ?array
    {
        $address = self::address();
        if ($address === '') {
            return null;
        }
        $curl = curl_init('https://' . $address . '/ispmgr');
        curl_setopt_array($curl, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($fields, '', '&'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 90,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_PROXY          => '',
            CURLOPT_USERAGENT      => self::AGENT,
            CURLOPT_FOLLOWLOCATION => false,
            // this server's own address (the panel does not listen on 127.0.0.1); its certificate is often self-signed
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $body = curl_exec($curl);
        $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if (!is_string($body) || $code !== 200) {
            return null;
        }
        $data = json_decode($body, true);

        return is_array($data) ? $data : (trim($body) === '' ? [] : null);
    }

    /** "ip:port" the panel listens on, noted by the installer and by each page the panel opens; only an address of this server */
    public static function address(): string
    {
        $address = trim((string)@file_get_contents(Plugin::DATA . '/panel-address'));

        return self::validAddress($address) ? $address : '';
    }

    public static function validAddress(string $address): bool
    {
        return preg_match('/^(\[[0-9a-fA-F:]{2,39}\]|\d{1,3}(?:\.\d{1,3}){3}):(\d{2,5})$/D', $address, $m) === 1
            && filter_var(trim($m[1], '[]'), FILTER_VALIDATE_IP) !== false && (int)$m[2] <= 65535;
    }
}
