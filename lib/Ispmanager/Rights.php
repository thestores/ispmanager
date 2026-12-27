<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

/**
 * Root side: what a customer's process may ask for, and nothing else. The panel checks the customer's rights on top
 * (PanelApi calls it as that customer); this list keeps the plugin's process to the plugin's own work: reading
 * websites, certificates and DNS records, putting a certificate on a website, and validation records.
 */
final class Rights
{
    /** certificates the plugin added to the panel's list carry this prefix; only those may be deleted */
    public const PREFIX = 'ais-';

    private const SITE = '/^(?!-)[\p{L}\p{N}](?:[\p{L}\p{N}.-]{0,251}[\p{L}\p{N}])?$/uD';
    private const CERT = '/^[A-Za-z0-9_][A-Za-z0-9_.*-]{0,190}$/D';
    private const OWN  = '/^ais-[a-z0-9.-]{1,100}$/D';
    private const PEM  = '/^(?:-----BEGIN [A-Z ]{4,40}-----[A-Za-z0-9+\/=\s]+-----END [A-Z ]{4,40}-----\s*)+$/D';
    private const HOST = '/^[a-z0-9_*](?:[a-z0-9_.*-]{0,251}[a-z0-9_])?\.?$/D';
    private const TEXT = '/^[\x20-\x21\x23-\x5b\x5d-\x7e]{1,255}$/D'; // no quotes, no backslash

    // ais_own: the panel ignores it and hands it to its event, which then knows the change was our own (bin/event.sh)
    /** name => [panel function, changes something, field => pattern or fixed value] */
    private const CALLS = [
        'sites'         => ['webdomain', false, []],
        'site'          => ['webdomain.edit', false, ['elid' => self::SITE]],
        'use'           => ['webdomain.edit', true, ['elid' => self::SITE, 'ssl_cert' => self::CERT, 'secure' => '=on', 'ais_own' => '=1', 'sok' => '=ok']],
        'certificates'  => ['sslcert', false, []],
        'certificate'   => ['sslcert.edit', false, ['elid' => self::CERT]],
        'add'           => ['sslcert.setcrt', true, ['crtname' => self::OWN, 'crt' => self::PEM, 'key' => self::PEM, 'cacrt' => self::PEM . '?', 'sok' => '=ok']],
        'delete'        => ['sslcert.delete', true, ['elid' => self::OWN, 'sok' => '=ok']],
        'zones'         => ['domain', false, []],
        'records'       => ['domain.record', false, ['elid' => self::SITE]],
        'record_txt'    => ['domain.record.edit', true, ['plid' => self::SITE, 'name' => self::HOST, 'value' => self::TEXT, 'rtype' => '=txt', 'ttl' => '=300', 'sok' => '=ok']],
        'record_cname'  => ['domain.record.edit', true, ['plid' => self::SITE, 'name' => '/^_[a-z0-9_.-]{1,250}$/D', 'domain' => self::HOST, 'rtype' => '=cname', 'ttl' => '=300', 'sok' => '=ok']],
        'record_delete' => ['domain.record.delete', true, ['plid' => self::SITE, 'elid' => '/^[a-z0-9_*][a-z0-9_.*-]{0,251}\. (?:TXT|CNAME)  [\x20-\x2b\x2d-\x7e]{1,255}$/D', 'sok' => '=ok']],
    ];

    /** @param \Closure(string,array<string,string>,bool):array<string,mixed>|null $panel tests */
    public function __construct(private readonly string $user, private readonly ?\Closure $panel = null)
    {
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    public function answer(array $request): array
    {
        $call = $request['call'] ?? '';
        if ($call === 'relay') {
            return is_string($request['payload'] ?? null) ? ['ok' => true, 'data' => Plugin::relay()->handle($this->user, $request['payload'])] : self::refused();
        }
        if (!is_string($call) || !isset(self::CALLS[$call])) {
            return self::refused();
        }
        [$function, $write, $fields] = self::CALLS[$call];
        $given  = is_array($request['params'] ?? null) ? $request['params'] : [];
        $params = [];
        foreach ($fields as $name => $rule) {
            if (str_starts_with($rule, '=')) {
                $params[$name] = substr($rule, 1);
                continue;
            }
            $optional = str_ends_with($rule, '?');
            $value    = $given[$name] ?? '';
            if ($optional && $value === '') {
                continue;
            }
            if (!is_string($value) || strlen($value) > 65536 || preg_match($optional ? substr($rule, 0, -1) : $rule, $value) !== 1) {
                return self::refused();
            }
            $params[$name] = $value;
        }
        if (array_diff_key($given, $fields) !== []) {
            return self::refused();
        }

        return $this->panel !== null ? ($this->panel)($function, $params, $write) : (new PanelApi($this->user))->call($function, $params, $write);
    }

    /** @return array{ok:false,error:string} */
    private static function refused(): array
    {
        return ['ok' => false, 'error' => 'not allowed'];
    }
}
