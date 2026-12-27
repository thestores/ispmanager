<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

use SslPlugin\Order\CertBundle;

/**
 * The certificate a website uses. ISPmanager keeps a list of certificates per customer; a website names the one it
 * uses. Installing is two steps: add the certificate to the list, then make the website use it. The one used before
 * stays in the list, so going back is a single step; the plugin's own unused ones are removed by tidy().
 */
final class Sites implements \SslPlugin\Panel\Sites
{
    /** an unused certificate of the plugin stays this long after it was issued, so a problem can be undone */
    private const KEEP_UNUSED = 604800;

    /** @var array<string,array{certificate:string,key:string,chain:string}> read this run, by list name */
    private array $read = [];

    public function __construct(private readonly Calls $panel, private readonly Domains $domains)
    {
    }

    /**
     * @return array{fingerprint:string,certificate:string,key:string,chain:string,entry:string}|null
     */
    public function current(string $domain): ?array
    {
        $entry = $this->entryOf($domain);
        if ($entry === '') {
            return null;
        }
        $files = $this->files($entry);
        if ($files === null || self::selfSigned($files['certificate'])) {
            return null;
        }

        return ['fingerprint' => CertBundle::fingerprintOf($files['certificate']), 'entry' => $entry] + $files;
    }

    public function fingerprint(string $domain): string
    {
        return $this->current($domain)['fingerprint'] ?? '';
    }

    public function install(string $domain, string $certificate, string $key, string $chain): void
    {
        $this->useOn($domain, $this->add($certificate, $key, $chain, $domain));
    }

    /** @param array<string,mixed> $previous */
    public function restore(string $domain, array $previous): bool
    {
        try {
            $entry = (string)($previous['entry'] ?? '');
            if ($entry === '' || !in_array($entry, array_column($this->list(), 'name'), true)) {
                if (($previous['certificate'] ?? '') === '' || ($previous['key'] ?? '') === '') {
                    return false;
                }
                $entry = $this->add((string)$previous['certificate'], (string)$previous['key'], (string)($previous['chain'] ?? ''), $domain);
            }
            $this->useOn($domain, $entry);
        } catch (ApiException) {
            return false;
        }

        return true;
    }

    /** The owner can pick another certificate in the panel; a valid one is left where they put it (Installer). */
    public function leavesOtherCertificates(): bool
    {
        return true;
    }

    /**
     * Certificates in the customer's list, for looking up a key.
     *
     * @return array<int,array{name:string,used:bool}>
     */
    public function list(): array
    {
        $out = [];
        foreach ($this->panel->call('certificates') as $row) {
            $name = is_array($row) ? (string)($row['name'] ?? '') : '';
            if ($name !== '') {
                $out[] = ['name' => $name, 'used' => ($row['active'] ?? '') === 'on' || trim((string)($row['webdomains'] ?? '')) !== ''];
            }
        }

        return $out;
    }

    /** @return array{certificate:string,key:string,chain:string}|null */
    public function files(string $entry): ?array
    {
        if (!isset($this->read[$entry])) {
            try {
                $data = $this->panel->call('certificate', ['elid' => $entry]);
            } catch (ApiException) {
                return null;
            }
            $pems = self::split((string)($data['crt'] ?? ''));
            if ($pems === []) {
                return null;
            }
            $chain              = array_merge(array_slice($pems, 1), self::split((string)($data['cacrt'] ?? $data['crtca'] ?? $data['ca'] ?? '')));
            $this->read[$entry] = ['certificate' => $pems[0], 'key' => trim((string)($data['crtkey'] ?? '')), 'chain' => implode("\n", $chain)];
        }

        return $this->read[$entry];
    }

    /** Removes certificates the plugin added that no website uses any more. @return int how many */
    public function tidy(): int
    {
        $removed = 0;
        foreach ($this->list() as $row) {
            if ($row['used'] || !str_starts_with($row['name'], Rights::PREFIX)) {
                continue;
            }
            $files = $this->files($row['name']);
            $from  = $files === null ? 0 : (int)((@openssl_x509_parse($files['certificate']) ?: [])['validFrom_time_t'] ?? 0);
            if ($from === 0 || time() - $from < self::KEEP_UNUSED) {
                continue;
            }
            try {
                $this->panel->call('delete', ['elid' => $row['name']]);
                $removed++;
            } catch (ApiException) {
                // an unused certificate harms nothing; the next run tries again
            }
        }

        return $removed;
    }

    /** Adds the certificate to the list unless it is there already. @return string its name in the list */
    private function add(string $certificate, string $key, string $chain, string $domain): string
    {
        $name = Rights::PREFIX . substr(trim((string)preg_replace('/[^a-z0-9.-]+/', '-', strtolower($domain)), '-.'), 0, 60) . '-' . substr(CertBundle::fingerprintOf($certificate), 0, 12);
        $name = strtolower($name);
        if (!in_array($name, array_column($this->list(), 'name'), true)) {
            $this->panel->call('add', ['crtname' => $name, 'crt' => trim($certificate) . "\n", 'key' => trim($key) . "\n"] + (trim($chain) === '' ? [] : ['cacrt' => trim($chain) . "\n"]));
        }

        return $name;
    }

    private function useOn(string $domain, string $entry): void
    {
        $row = $this->domains->site($domain);
        if ($row === null) {
            throw new ApiException(\SslPlugin\I18n\Lang::t('{domain} is not one of your websites in ISPmanager.', ['domain' => $domain]));
        }
        $this->panel->call('use', ['elid' => $row['site'], 'ssl_cert' => $entry]);
    }

    private function entryOf(string $domain): string
    {
        $row = $this->domains->site($domain);
        if ($row === null) {
            return '';
        }
        try {
            $data = $this->panel->call('site', ['elid' => $row['site']]);
        } catch (ApiException) {
            return '';
        }

        return ($data['secure'] ?? '') === 'on' ? (string)($data['ssl_cert'] ?? '') : '';
    }

    private static function selfSigned(string $pem): bool
    {
        $data = @openssl_x509_parse($pem);

        return is_array($data) && ($data['subject'] ?? 1) === ($data['issuer'] ?? 2);
    }

    /** @return string[] */
    private static function split(string $text): array
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $text, $match);

        return array_map('trim', $match[0]);
    }
}
